<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\SdmFormSnapshot;
use Tests\TestCase;

class BulkLineManagerHandoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_selection_scope_stays_the_same_across_table_pages_and_posts_off_page_ids(): void
    {
        $manager = $this->manager();
        foreach (range(1, 31) as $number) {
            $this->pendingMemo($manager);
        }
        $snapshots = [];
        foreach ([1, 2] as $page) {
            $html = $this->actingAs($manager)->get(route('sdm-memos.index', [
                'category' => 'pending', 'per_page' => 30, 'page' => $page,
            ]))->assertOk()->getContent();
            $snapshots[] = SdmFormSnapshot::capture($html, route('sdm-memos.bulk-line-manager-handover'));
            $this->assertStringContainsString('x-for="id in offPageSelected"', $html);
            $this->assertStringContainsString('Clear selection', $html);
        }
        $first = $snapshots[0]['selection']['data-selection-key'] ?? null;
        $this->assertNotEmpty($first);
        $this->assertSame($first, $snapshots[1]['selection']['data-selection-key']);
    }

    public function test_line_manager_can_handover_more_than_thirty_selected_sdms(): void
    {
        $manager = $this->manager();
        $replacement = $this->manager(['employee_number' => 'UNLIMITED-REPLACEMENT']);
        $memos = collect(range(1, 31))->map(fn () => $this->pendingMemo($manager));

        $this->actingAs($manager)->post(route('sdm-memos.bulk-line-manager-handover'), [
            'memo_ids' => $memos->pluck('id')->all(),
            'line_manager_employee_number' => $replacement->employee_number,
        ])->assertRedirect()->assertSessionHasNoErrors();

        foreach ($memos as $memo) {
            $this->assertSame($replacement->id, $memo->fresh()->currentWorkflowStep->assigned_to);
            $this->assertDatabaseHas('audit_logs', [
                'auditable_id' => $memo->id, 'event' => 'memo.line_manager.handed_over', 'actor_id' => $manager->id,
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_line_manager_can_handover_selected_legacy_and_current_sdms_together(): void
    {
        $manager = $this->manager();
        $recipient = $this->manager();
        $legacy = $this->pendingMemo($manager, 1);
        $current = $this->pendingMemo($manager);
        $unselected = $this->pendingMemo($manager);

        $this->actingAs($manager)->post('/sdm-memos/bulk-line-manager-handover', [
            'memo_ids' => [$legacy->id, $current->id],
            'line_manager_employee_number' => $recipient->employee_number,
        ])->assertRedirectToRoute('sdm-memos.index', ['category' => 'pending'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', '2 SDMs handed over successfully.');

        foreach ([$legacy, $current] as $memo) {
            $assignment = $memo->workflow_version >= 2 ? $memo->fresh()->currentWorkflowStep : $memo->fresh()->lineManagerApproval;
            $this->assertSame($recipient->id, $assignment->assigned_to);
            $this->assertSame($recipient->name, $assignment->assigned_name);
            $this->assertSame($recipient->employee_number, $assignment->assigned_employee_number);
            $this->assertSame('handover', $assignment->assignment_source);
            $this->assertSame('pending', $assignment->decision);
            $this->assertSame($memo->status, $memo->fresh()->status);
            $audit = $memo->auditLogs()->where('event', 'memo.line_manager.handed_over')->sole();
            $this->assertSame($manager->id, $audit->actor_id);
            $this->assertSame($manager->id, $audit->before_values['line_manager_id']);
            $this->assertSame($recipient->id, $audit->after_values['line_manager_id']);
        }

        $this->assertSame($manager->id, $unselected->fresh()->currentWorkflowStep->assigned_to);
        $this->assertSame(2, AuditLog::query()->where('event', 'memo.line_manager.handed_over')->count());
        $this->assertSame(0, $unselected->auditLogs()->count());

        $this->actingAs($recipient)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->contains('id', $legacy->id) && $memos->contains('id', $current->id));
    }

    public function test_list_offers_selection_only_for_sdms_the_line_manager_can_handover(): void
    {
        $manager = $this->manager();
        $recipient = $this->manager();
        $inactive = $this->manager(['is_enabled' => false]);
        $pending = $this->pendingMemo($manager);
        $completed = $this->pendingMemo($manager);
        $completed->currentWorkflowStep->update(['decision' => 'forwarded']);

        $this->actingAs($manager)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSee('action="'.url('/sdm-memos/bulk-line-manager-handover').'"', false)
            ->assertSee('Handover selected SDMs')
            ->assertSee('Select All')
            ->assertSee('name="line_manager_employee_number"', false)
            ->assertSee('value="'.$pending->id.'"', false)
            ->assertSee($recipient->employee_number.' - '.$recipient->name)
            ->assertDontSee($inactive->employee_number.' - '.$inactive->name)
            ->assertViewHas('lineManagerHandoverActions', fn ($actions): bool => $actions->get($pending->id) === ['handover'] && $actions->get($completed->id) === []);
    }

    #[TestWith(['other_manager'])]
    #[TestWith(['acted_on'])]
    #[TestWith(['wrong_status'])]
    #[TestWith(['missing'])]
    public function test_an_ineligible_selection_rejects_the_entire_batch(string $reason): void
    {
        $manager = $this->manager();
        $recipient = $this->manager();
        $eligible = $this->pendingMemo($manager);
        $ineligible = $this->pendingMemo($reason === 'other_manager' ? $recipient : $manager);
        if ($reason === 'acted_on') {
            $ineligible->currentWorkflowStep->update(['decision' => 'forwarded']);
        }
        if ($reason === 'wrong_status') {
            $ineligible->update(['status' => MemoStatus::AmCmcReview]);
        }

        $this->actingAs($manager)->post('/sdm-memos/bulk-line-manager-handover', [
            'memo_ids' => [$eligible->id, $reason === 'missing' ? 999999 : $ineligible->id],
            'line_manager_employee_number' => $recipient->employee_number,
        ])->assertSessionHasErrors(['memo_ids' => 'One or more selected SDMs can no longer be handed over. Refresh the list and select again.']);

        $this->assertSame($manager->id, $eligible->fresh()->currentWorkflowStep->assigned_to);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.line_manager.handed_over']);
    }

    #[TestWith(['self'])]
    #[TestWith(['disabled'])]
    #[TestWith(['wrong_role'])]
    #[TestWith(['unknown'])]
    public function test_invalid_recipients_leave_all_selected_sdms_unchanged(string $reason): void
    {
        $manager = $this->manager();
        $recipient = $reason === 'self' ? $manager : $this->manager(['is_enabled' => $reason !== 'disabled']);
        if ($reason === 'wrong_role') {
            $recipient->syncRoles([UserRole::StationManager->value]);
        }
        $memo = $this->pendingMemo($manager);

        $this->actingAs($manager)->post('/sdm-memos/bulk-line-manager-handover', [
            'memo_ids' => [$memo->id],
            'line_manager_employee_number' => $reason === 'unknown' ? 'DOES-NOT-EXIST' : $recipient->employee_number,
        ])->assertSessionHasErrors(['line_manager_employee_number' => $reason === 'self'
            ? 'Select a different AM/Manager (Line).'
            : 'Enter the employee number of an enabled AM/Manager (Line).']);

        $this->assertSame($manager->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.line_manager.handed_over']);
    }

    #[TestWith([[]])]
    #[TestWith([[1, 1]])]
    #[TestWith([['invalid']])]
    public function test_a_valid_nonempty_selection_is_required(array $ids): void
    {
        $manager = $this->manager();

        $this->actingAs($manager)->post('/sdm-memos/bulk-line-manager-handover', [
            'memo_ids' => $ids,
            'line_manager_employee_number' => 'RECIPIENT',
        ])->assertSessionHasErrors();

        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.line_manager.handed_over']);
    }

    public function test_non_line_managers_cannot_bulk_handover_sdms(): void
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::StationManager->value);

        $this->actingAs($user)->post('/sdm-memos/bulk-line-manager-handover', [])->assertForbidden();
    }

    public function test_guests_cannot_bulk_handover_sdms(): void
    {
        $this->post('/sdm-memos/bulk-line-manager-handover', [])->assertRedirectToRoute('login');
    }

    private function manager(array $attributes = []): User
    {
        $manager = User::factory()->create(['employee_number' => fake()->unique()->bothify('AM-#####'), ...$attributes]);
        $manager->assignRole(UserRole::AssistantManager->value);

        return $manager;
    }

    private function pendingMemo(User $manager, int $version = 2): ServiceDeficiencyMemo
    {
        $memo = ServiceDeficiencyMemo::factory()->create([
            'serial_number' => fake()->unique()->bothify('HANDOVER-#####'),
            'workflow_version' => $version,
            'status' => $version >= 2 ? MemoStatus::LineReview : MemoStatus::UnderReview,
            'current_stage' => $version >= 2 ? null : WorkflowStage::LineManager,
        ]);
        $attributes = [
            'assigned_to' => $manager->id,
            'assigned_name' => $manager->name,
            'assigned_employee_number' => $manager->employee_number,
            'decision' => 'pending',
            'sequence' => 2,
        ];
        if ($version >= 2) {
            $step = $memo->workflowSteps()->create([
                ...$attributes,
                'round' => 1,
                'stage' => WorkflowStepType::LineReview,
                'role' => UserRole::AssistantManager->value,
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        } else {
            $memo->approvals()->create([...$attributes, 'role' => WorkflowStage::LineManager]);
        }

        return $memo->refresh();
    }
}
