<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StaffRecallWarningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::CmcTeamLead])]
    public function test_cmc_review_warns_when_the_staff_has_an_approved_recall(UserRole $role): void
    {
        $viewer = $this->user($role);
        $agency = Contractor::factory()->create();
        $prior = $this->memo($agency, ['status' => MemoStatus::Closed, 'service_type' => SdmType::Ticketing]);
        $this->assessment($prior, $viewer);
        $current = $this->memo($agency, ['staff_name' => 'Updated staff name']);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertSee('Staff is already recalled')
            ->assertSee('A recall for this staff member has already been approved by Dy. HOD/CMC.');
    }

    #[TestWith(['proposed', 'recall'])]
    #[TestWith(['superseded', 'recall'])]
    #[TestWith(['approved', 'warning'])]
    #[TestWith(['approved', 'final_warning_3'])]
    public function test_unapproved_recalls_and_other_approved_actions_do_not_warn(string $status, string $action): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $agency = Contractor::factory()->create();
        $this->assessment($this->memo($agency), $viewer, ['status' => $status, 'staff_action' => $action]);
        $current = $this->memo($agency);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    public function test_another_agencys_staff_with_the_same_employee_number_does_not_warn(): void
    {
        $viewer = $this->user(UserRole::CmcTeamLead);
        $this->assessment($this->memo(Contractor::factory()->create()), $viewer);
        $current = $this->memo(Contractor::factory()->create());

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    public function test_another_employee_in_the_same_agency_does_not_warn(): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $agency = Contractor::factory()->create();
        $this->assessment($this->memo($agency, ['employee_number' => '00124']), $viewer);
        $current = $this->memo($agency);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    #[TestWith([MemoStatus::Draft])]
    #[TestWith([MemoStatus::Cancelled])]
    public function test_draft_or_cancelled_memos_do_not_establish_a_recall(MemoStatus $status): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $agency = Contractor::factory()->create();
        $this->assessment($this->memo($agency, ['status' => $status]), $viewer);
        $current = $this->memo($agency);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    public function test_deleted_memos_do_not_establish_a_recall(): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $agency = Contractor::factory()->create();
        $prior = $this->memo($agency);
        $this->assessment($prior, $viewer);
        $prior->delete();
        $current = $this->memo($agency);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    public function test_the_current_memos_own_recall_does_not_warn(): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $current = $this->memo(Contractor::factory()->create());
        $this->assessment($current, $viewer);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    #[TestWith([['contractor_id' => null]])]
    #[TestWith([['employee_number' => null]])]
    #[TestWith([['employee_number' => '']])]
    public function test_incomplete_staff_identity_does_not_warn(array $attributes): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $agency = Contractor::factory()->create();
        $this->assessment($this->memo($agency, $attributes), $viewer);
        $current = $this->memo($agency, $attributes);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    public function test_a_new_proposal_does_not_hide_a_still_approved_recall(): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $agency = Contractor::factory()->create();
        $prior = $this->memo($agency);
        $this->assessment($prior, $viewer);
        $this->assessment($prior, $viewer, ['version' => 2, 'status' => 'proposed', 'staff_action' => 'warning']);
        $current = $this->memo($agency);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertSee('Staff is already recalled');
    }

    public function test_a_superseded_recall_does_not_warn_after_a_revised_action_is_approved(): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $agency = Contractor::factory()->create();
        $prior = $this->memo($agency);
        $this->assessment($prior, $viewer, ['status' => 'superseded']);
        $this->assessment($prior, $viewer, ['version' => 2, 'staff_action' => 'warning']);
        $current = $this->memo($agency);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    public function test_other_roles_do_not_receive_the_cmc_review_warning(): void
    {
        $viewer = $this->user(UserRole::AssistantManager);
        $agency = Contractor::factory()->create();
        $this->assessment($this->memo($agency), $viewer);
        $current = $this->memo($agency);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $current))->assertOk()
            ->assertDontSee('Staff is already recalled');
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function memo(Contractor $agency, array $attributes = []): ServiceDeficiencyMemo
    {
        $line = Line::query()->firstOrCreate(['code' => 'RECALL'], ['name' => 'Recall Line', 'is_active' => true]);
        $station = Station::query()->firstOrCreate(['code' => 'RC-01'], ['name' => 'Recall Station', 'line_id' => $line->id, 'is_active' => true]);

        return ServiceDeficiencyMemo::query()->create([
            'station_id' => $station->id, 'station_name' => $station->name,
            'contractor_id' => $agency->id, 'contractor_name' => $agency->name,
            'staff_name' => 'Recalled Staff', 'employee_number' => '00123',
            'service_type' => SdmType::Cfs, 'workflow_version' => 2,
            'created_by' => User::query()->firstOrFail()->id,
            'status' => MemoStatus::CmcScrutiny, 'submitted_at' => '2026-12-01 08:00:00',
            ...$attributes,
        ]);
    }

    private function assessment(ServiceDeficiencyMemo $memo, User $proposer, array $attributes = []): void
    {
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $proposer->id, 'staff_action' => 'recall', 'status' => 'approved',
            'approved_at' => '2026-12-02 09:00:00', ...$attributes,
        ]);
    }
}
