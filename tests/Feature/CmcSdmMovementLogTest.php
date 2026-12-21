<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcSdmMovementLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 11)->setTime(12, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([UserRole::CmcStaff, WorkflowStepType::CmcAssessment])]
    #[TestWith([UserRole::CmcTeamLead, WorkflowStepType::CmcAssignment])]
    #[TestWith([UserRole::ManagerOperations, WorkflowStepType::AmCmcToScrutiny])]
    public function test_log_only_lists_memos_with_an_action_by_the_current_user(UserRole $role, WorkflowStepType $stage): void
    {
        $user = $this->user($role);
        $other = $this->user($role);
        foreach (['UNTOUCHED', 'ACTED-BY-OTHER', 'MY-FORWARD', 'MY-RETURN', 'MY-CANCELLATION'] as $serial) {
            $memo = $this->memo($serial);
            $this->step($memo, $other, WorkflowStepType::LineReview, 1, 'forwarded', '2026-12-01 09:00:00');
            $decision = match ($serial) {
                'UNTOUCHED' => 'pending',
                'MY-RETURN' => 'returned',
                'MY-CANCELLATION' => 'cancelled',
                default => 'forwarded',
            };
            $step = $this->step($memo, $user, $stage, 2, $decision, $serial === 'UNTOUCHED' ? null : '2026-12-02 09:00:00');
            if ($serial === 'ACTED-BY-OTHER') {
                $step->update(['acted_by' => $other->id]);
            }
        }

        $rows = $this->actingAs($user)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');

        $this->assertSame(['MY-CANCELLATION', 'MY-RETURN', 'MY-FORWARD'], $rows->pluck('serial_number')->all());
    }

    #[TestWith([UserRole::CmcStaff, WorkflowStepType::CmcAssessment])]
    #[TestWith([UserRole::CmcTeamLead, WorkflowStepType::CmcAssignment])]
    #[TestWith([UserRole::ManagerOperations, WorkflowStepType::AmCmcToScrutiny])]
    public function test_dashboard_shows_personal_receipts_and_actual_onward_handoffs(UserRole $role, WorkflowStepType $stage): void
    {
        $user = $this->user($role);
        $recipient = $this->user(UserRole::CmcTeamLead);
        $memo = $this->memo('MY-RECEIPT');
        $this->step($memo, $recipient, WorkflowStepType::LineReview, 1, 'forwarded', '2026-12-02 09:15:00');
        $this->step($memo, $user, $stage, 2, 'forwarded', '2026-12-03 14:30:00');
        $this->step($memo, $recipient, WorkflowStepType::CmcVerification, 3);
        $otherMemo = $this->memo('OTHER-USER');
        $this->step($otherMemo, $recipient, $stage, 1);

        $response = $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('My SDM movement log')->assertSee('MY-RECEIPT')
            ->assertSee('href="'.route('sdm-memos.show', $memo).'"', false)
            ->assertSee('02 Dec 2026 09:15')->assertSee('03 Dec 2026 14:30')
            ->assertDontSee('OTHER-USER');
        $rows = $response->viewData('cmcSdmMovementLog');
        $this->assertCount(1, $rows);
        $this->assertSame($recipient->name.' ('.$recipient->employee_number.')', $rows[0]['sent_to']);
    }

    public function test_date_filters_use_inclusive_receipt_dates_and_exclude_unreached_stages(): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $sender = $this->user(UserRole::CmcTeamLead);
        foreach (['START' => '2026-12-01 00:00:00', 'END' => '2026-12-10 23:59:59', 'OLD' => '2026-11-30 23:59:59', 'LATER' => '2026-12-11 00:00:00'] as $serial => $date) {
            $memo = $this->memo($serial);
            $this->step($memo, $sender, WorkflowStepType::CmcAssignment, 1, 'forwarded', $date);
            $this->step($memo, $user, WorkflowStepType::CmcAssessment, 2, 'forwarded', '2026-12-11 10:00:00');
        }
        $unreached = $this->memo('NOT-YET-RECEIVED');
        $this->step($unreached, $sender, WorkflowStepType::CmcAssignment, 1);
        $this->step($unreached, $user, WorkflowStepType::CmcAssessment, 2);

        $rows = $this->actingAs($user)->get(route('dashboard', ['date_from' => '2026-12-01', 'date_to' => '2026-12-10']))
            ->assertOk()->viewData('cmcSdmMovementLog');

        $this->assertSame(['END', 'START'], $rows->pluck('serial_number')->all());
        $this->assertNull($rows[0]['sent_at']);
        $this->assertNull($rows[0]['sent_to']);
    }

    public function test_returns_record_the_return_recipient_and_a_separate_receipt_on_each_visit(): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $sm = $this->user(UserRole::CmcTeamLead);
        $memo = $this->memo('REVIEW-ROUND');
        $this->step($memo, $sm, WorkflowStepType::CmcAssignment, 1, 'forwarded', '2026-12-01 09:00:00');
        $this->step($memo, $user, WorkflowStepType::CmcAssessment, 2, 'forwarded', '2026-12-02 09:00:00');
        $this->step($memo, $sm, WorkflowStepType::CmcVerification, 3, 'returned', '2026-12-03 09:00:00');
        $this->step($memo, $sm, WorkflowStepType::AmCmcToDgm, 4);
        $this->step($memo, $user, WorkflowStepType::CmcAssessment, 5, round: 2);

        $rows = $this->actingAs($user)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertCount(2, $rows);
        $this->assertSame('2026-12-03 09:00:00', $rows[0]['received_at']->toDateTimeString());
        $this->assertNull($rows[0]['sent_to']);

        $rows = $this->actingAs($sm)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertSame($user->name.' ('.$user->employee_number.')', $rows[0]['sent_to']);
        $this->assertSame('2026-12-03 09:00:00', $rows[0]['sent_at']->toDateTimeString());
    }

    #[TestWith(['serial_number', 'asc', ['A-SDM', 'Z-SDM']])]
    #[TestWith(['received_at', 'desc', ['A-SDM', 'Z-SDM']])]
    #[TestWith(['sent_to', 'asc', ['Z-SDM', 'A-SDM']])]
    #[TestWith(['sent_at', 'asc', ['Z-SDM', 'A-SDM']])]
    public function test_log_sorting_preserves_the_dashboard_filters(string $sort, string $direction, array $expected): void
    {
        $user = $this->user(UserRole::CmcStaff);
        foreach (['Z-SDM' => ['Alice', '2026-12-01', '2026-12-02'], 'A-SDM' => ['Zara', '2026-12-03', '2026-12-04']] as $serial => [$name, $received, $sent]) {
            $recipient = $this->user(UserRole::CmcTeamLead, $name);
            $memo = $this->memo($serial);
            $this->step($memo, $recipient, WorkflowStepType::CmcAssignment, 1, 'forwarded', $received);
            $this->step($memo, $user, WorkflowStepType::CmcAssessment, 2, 'forwarded', $sent);
            $this->step($memo, $recipient, WorkflowStepType::CmcVerification, 3);
        }

        $rows = $this->actingAs($user)->get(route('dashboard', ['log_sort' => $sort, 'log_direction' => $direction]))
            ->assertOk()->viewData('cmcSdmMovementLog');

        $this->assertSame($expected, $rows->pluck('serial_number')->all());
    }

    #[TestWith(['MATCH'])]
    #[TestWith(['ATC'])]
    public function test_log_respects_other_dashboard_filters_and_excludes_deleted_memos(string $term): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $sender = $this->user(UserRole::CmcTeamLead);
        foreach (['MATCH', 'OTHER', 'DELETED'] as $serial) {
            $memo = $this->memo($serial);
            $this->step($memo, $sender, WorkflowStepType::CmcAssignment, 1, 'forwarded', '2026-12-01 10:00:00');
            $this->step($memo, $user, WorkflowStepType::CmcAssessment, 2, 'forwarded', '2026-12-02 10:00:00');
            if ($serial === 'DELETED') {
                $memo->delete();
            }
        }

        $rows = $this->actingAs($user)->get(route('dashboard', ['serial_number' => $term, 'service_type' => SdmType::Ticketing->value, 'status' => MemoStatus::CmcScrutiny->value]))
            ->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertSame(['MATCH'], $rows->pluck('serial_number')->all());
        $this->get(route('dashboard', ['service_type' => SdmType::Cfs->value]))->assertOk()
            ->assertViewHas('cmcSdmMovementLog', fn ($rows): bool => $rows->isEmpty());
    }

    public function test_other_roles_do_not_receive_the_personal_cmc_log(): void
    {
        $this->actingAs($this->user(UserRole::DeputyGeneralManager))->get(route('dashboard'))
            ->assertOk()->assertDontSee('My SDM movement log')->assertViewHas('cmcSdmMovementLog', null);
    }

    #[TestWith([UserRole::CmcStaff, WorkflowStepType::CmcAssessment, UserRole::CmcTeamLead, WorkflowStepType::CmcAssignment, 'cmc_staff'])]
    #[TestWith([UserRole::CmcTeamLead, WorkflowStepType::CmcAssignment, UserRole::ManagerOperations, WorkflowStepType::AmCmcToScrutiny, 'cmc_team_lead'])]
    public function test_reassignment_keeps_receipt_dates_only_for_users_who_have_acted(UserRole $role, WorkflowStepType $stage, UserRole $senderRole, WorkflowStepType $senderStage, string $prefix): void
    {
        $sm = $this->user($senderRole);
        $oldStaff = $this->user($role);
        $newStaff = $this->user($role);
        $memo = $this->memo('REASSIGNED');
        $this->step($memo, $newStaff, WorkflowStepType::LineReview, 1, 'forwarded', '2026-12-01 08:00:00');
        $this->step($memo, $sm, $senderStage, 2, 'forwarded', '2026-12-01 09:00:00');
        $this->step($memo, $newStaff, $stage, 3);
        AuditLog::query()->make([
            'auditable_type' => $memo->getMorphClass(), 'auditable_id' => $memo->id,
            'actor_id' => $sm->id, 'event' => 'memo.'.$prefix.'.reassigned',
            'before_values' => [$prefix.'_id' => $oldStaff->id],
            'after_values' => [$prefix.'_id' => $newStaff->id],
        ])->forceFill(['created_at' => '2026-12-04 10:00:00'])->save();

        $rows = $this->actingAs($sm)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertCount(2, $rows);
        $this->assertSame($newStaff->name.' ('.$newStaff->employee_number.')', $rows->first()['sent_to']);
        $this->assertSame($oldStaff->name.' ('.$oldStaff->employee_number.')', $rows->last()['sent_to']);
        $rows = $this->actingAs($oldStaff)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertCount(0, $rows);
        $rows = $this->actingAs($newStaff)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertSame('2026-12-04 10:00:00', $rows[0]['received_at']->toDateTimeString());
    }

    public function test_cancelled_steps_and_actions_by_another_user_do_not_claim_a_personal_onward_send(): void
    {
        $user = $this->user(UserRole::ManagerOperations);
        $other = $this->user(UserRole::CmcTeamLead);
        foreach (['cancelled', 'forwarded'] as $decision) {
            $memo = $this->memo($decision);
            $this->step($memo, $other, WorkflowStepType::LineReview, 1, 'forwarded', '2026-12-01 09:00:00');
            $step = $this->step($memo, $user, WorkflowStepType::AmCmcToScrutiny, 2, $decision, '2026-12-02 09:00:00');
            $step->update(['acted_by' => $other->id]);
            $this->step($memo, $other, WorkflowStepType::CmcAssignment, 3);
        }

        $rows = $this->actingAs($user)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertCount(0, $rows);
    }

    public function test_log_escapes_serial_numbers_and_recipient_names(): void
    {
        $user = $this->user(UserRole::ManagerOperations);
        $other = $this->user(UserRole::CmcTeamLead, '<script>recipient()</script>');
        $memo = $this->memo('<script>serial()</script>');
        $this->step($memo, $other, WorkflowStepType::LineReview, 1, 'forwarded', '2026-12-01 09:00:00');
        $this->step($memo, $user, WorkflowStepType::AmCmcToScrutiny, 2, 'forwarded', '2026-12-02 09:00:00');
        $this->step($memo, $other, WorkflowStepType::CmcAssignment, 3);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('<script>serial()</script>')->assertSee('<script>recipient()</script>')
            ->assertDontSee('<script>serial()</script>', false)->assertDontSee('<script>recipient()</script>', false);
    }

    public function test_legacy_manager_approvals_use_the_previous_approval_date(): void
    {
        $manager = $this->user(UserRole::ManagerOperations);
        $sender = $this->user(UserRole::AssistantManager);
        $recipient = $this->user(UserRole::DeputyGeneralManager);
        $memo = $this->memo('LEGACY');
        $memo->update(['workflow_version' => 1]);
        foreach ([
            [WorkflowStage::LineManager, $sender, 'approved', '2026-12-01 09:00:00'],
            [WorkflowStage::OperationsManager, $manager, 'approved', '2026-12-02 10:00:00'],
            [WorkflowStage::DeputyGeneralManager, $recipient, 'pending', null],
        ] as [$stage, $assignee, $decision, $date]) {
            $memo->approvals()->create([
                'role' => $stage, 'sequence' => $stage->sequence(), 'assigned_to' => $assignee->id,
                'assigned_name' => $assignee->name, 'decision' => $decision,
                'acted_at' => $date, 'acted_by' => $date ? $assignee->id : null,
            ]);
        }
        $untouched = $this->memo('LEGACY-UNTOUCHED');
        $untouched->update(['workflow_version' => 1]);
        $untouched->approvals()->create([
            'role' => WorkflowStage::LineManager, 'sequence' => WorkflowStage::LineManager->sequence(),
            'assigned_to' => $sender->id, 'assigned_name' => $sender->name, 'decision' => 'approved',
            'acted_by' => $sender->id, 'acted_at' => '2026-12-01 09:00:00',
        ]);
        $untouched->approvals()->create([
            'role' => WorkflowStage::OperationsManager, 'sequence' => WorkflowStage::OperationsManager->sequence(),
            'assigned_to' => $manager->id, 'assigned_name' => $manager->name, 'decision' => 'pending',
        ]);

        $rows = $this->actingAs($manager)->get(route('dashboard'))->assertOk()->viewData('cmcSdmMovementLog');
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-01 09:00:00', $rows[0]['received_at']->toDateTimeString());
        $this->assertSame($recipient->name, $rows[0]['sent_to']);
        $this->assertSame('2026-12-02 10:00:00', $rows[0]['sent_at']->toDateTimeString());
    }

    #[TestWith([['log_sort' => 'invalid']])]
    #[TestWith([['log_direction' => 'invalid']])]
    public function test_invalid_sort_controls_are_rejected(array $parameters): void
    {
        $this->actingAs($this->user(UserRole::CmcStaff))->get(route('dashboard', $parameters))
            ->assertRedirect()->assertSessionHasErrors(array_keys($parameters));
    }

    private function user(UserRole $role, ?string $name = null): User
    {
        $user = User::factory()->create(['employee_number' => fake()->unique()->numerify('CMC#####'), ...($name ? ['name' => $name] : [])]);
        $user->assignRole($role->value);

        return $user;
    }

    private function memo(string $serial): ServiceDeficiencyMemo
    {
        return ServiceDeficiencyMemo::factory()->create([
            'serial_number' => $serial, 'submitted_at' => '2026-11-01 12:00:00',
            'status' => MemoStatus::CmcScrutiny,
        ]);
    }

    private function step(ServiceDeficiencyMemo $memo, User $assignee, WorkflowStepType $stage, int $sequence, string $decision = 'pending', ?string $actedAt = null, int $round = 1): MemoWorkflowStep
    {
        return $memo->workflowSteps()->create([
            'round' => $round, 'sequence' => $sequence, 'stage' => $stage, 'role' => $stage->role()->value,
            'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
            'assigned_employee_number' => $assignee->employee_number, 'decision' => $decision,
            'acted_by' => $actedAt ? $assignee->id : null, 'acted_at' => $actedAt,
        ]);
    }
}
