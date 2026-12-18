<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TransferredMemoTabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([UserRole::StationManager, 1])]
    #[TestWith([UserRole::StationManager, 2])]
    public function test_station_manager_handovers_appear_in_the_regular_inbox_instead_of_the_transferred_tab(UserRole $role, int $version): void
    {
        $recipient = $this->manager($role);
        $otherManager = $this->manager($role);
        $pending = $this->pendingMemo($recipient, $role, $version);
        $transferred = $this->pendingMemo($recipient, $role, $version, 'handover');
        $otherTransfer = $this->pendingMemo($otherManager, $role, $version, 'handover');

        $this->actingAs($recipient);
        foreach ([null, 'pending'] as $category) {
            $this->get(route('sdm-memos.index', array_filter(['category' => $category])))
                ->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => $memos->contains('id', $pending->id)
                    && $memos->contains('id', $transferred->id)
                    && ! $memos->contains('id', $otherTransfer->id));
        }

        $this->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());

        $this->get(route('sdm-memos.index', ['serial_number' => $transferred->serial_number]))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$transferred->id]);
    }

    #[TestWith([1, 'pending_action'])]
    #[TestWith([2, 'pending_action'])]
    #[TestWith([1, 'urgent_pending_action'])]
    #[TestWith([2, 'urgent_pending_action'])]
    public function test_summary_card_pending_lists_include_current_handovers(int $version, string $category): void
    {
        $manager = $this->manager(UserRole::StationManager);
        $pending = $this->pendingMemo($manager, UserRole::StationManager, $version);
        $transferred = $this->pendingMemo($manager, UserRole::StationManager, $version, 'handover');
        $normalTransfer = $this->pendingMemo($manager, UserRole::StationManager, $version, 'handover');
        $normalTransfer->update(['is_urgent' => false]);
        $this->pendingMemo($this->manager(UserRole::StationManager), UserRole::StationManager, $version, 'handover');

        $response = $this->actingAs($manager)->get(route('sdm-memos.index', ['category' => $category]))
            ->assertOk();

        $expectedIds = [$pending->id, $transferred->id];
        if ($category === 'pending_action') {
            $expectedIds[] = $normalTransfer->id;
        }
        $this->assertSame($expectedIds, $response->viewData('memos')->pluck('id')->sort()->values()->all());
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sent_handovers_show_the_recipient_in_the_senders_transferred_tab_and_the_receivers_inbox(int $version): void
    {
        $sender = $this->manager(UserRole::AssistantManager);
        $recipient = $this->manager(UserRole::AssistantManager);
        $memo = $this->pendingMemo($sender, UserRole::AssistantManager, $version);

        $this->actingAs($sender)->post(route('sdm-memos.bulk-line-manager-handover'), [
            'memo_ids' => [$memo->id],
            'line_manager_employee_number' => $recipient->employee_number,
        ])->assertRedirect()->assertSessionHasNoErrors();

        foreach ([null, 'pending', 'pending_action', 'urgent_pending_action'] as $category) {
            $this->get(route('sdm-memos.index', array_filter(['category' => $category])))
                ->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
        }

        $this->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id])
            ->assertSeeText('Sent To')
            ->assertSeeText($recipient->name)
            ->assertSeeText($recipient->employee_number);

        $this->actingAs($recipient);
        foreach ([null, 'pending', 'pending_action', 'urgent_pending_action'] as $category) {
            $this->get(route('sdm-memos.index', array_filter(['category' => $category])))
                ->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
        }

        $this->get(route('sdm-memos.index', ['serial_number' => $memo->serial_number]))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sent_handover_history_keeps_each_senders_recipient_when_the_sdm_is_handed_over_again(int $version): void
    {
        $sender = $this->manager(UserRole::AssistantManager);
        $firstRecipient = $this->manager(UserRole::AssistantManager);
        $firstRecipient->update(['name' => '<script>alert("recipient")</script>']);
        $recipientNameAtHandover = $firstRecipient->name;
        $lastRecipient = $this->manager(UserRole::AssistantManager);
        $unrelatedManager = $this->manager(UserRole::AssistantManager);
        $memo = $this->pendingMemo($sender, UserRole::AssistantManager, $version);

        $this->actingAs($sender)->post(route('sdm-memos.bulk-line-manager-handover'), [
            'memo_ids' => [$memo->id], 'line_manager_employee_number' => $firstRecipient->employee_number,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($firstRecipient)->post(route('sdm-memos.bulk-line-manager-handover'), [
            'memo_ids' => [$memo->id], 'line_manager_employee_number' => $lastRecipient->employee_number,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $firstRecipient->update(['name' => 'Renamed Line Manager']);

        $senderList = $this->actingAs($sender)->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
        $this->assertSame($recipientNameAtHandover, $senderList->viewData('sentTransfers')->get($memo->id)['name']);
        $senderList->assertSee($recipientNameAtHandover)
            ->assertDontSee($recipientNameAtHandover, false)
            ->assertSeeText($firstRecipient->employee_number);

        $this->actingAs($firstRecipient)->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()->assertSeeText($lastRecipient->employee_number);
        $this->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
        $this->actingAs($lastRecipient)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
        $this->actingAs($unrelatedManager)->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());

        $this->actingAs($lastRecipient)->post(route('sdm-memos.bulk-line-manager-handover'), [
            'memo_ids' => [$memo->id], 'line_manager_employee_number' => $sender->employee_number,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($sender);
        foreach ([null, 'pending'] as $category) {
            $this->get(route('sdm-memos.index', array_filter(['category' => $category])))
                ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_an_sdm_forwarded_after_handover_returns_to_the_general_list(int $version): void
    {
        $sender = $this->manager(UserRole::AssistantManager);
        $manager = $this->manager(UserRole::AssistantManager);
        $memo = $this->pendingMemo($sender, UserRole::AssistantManager, $version);
        $this->actingAs($sender)->post(route('sdm-memos.bulk-line-manager-handover'), [
            'memo_ids' => [$memo->id], 'line_manager_employee_number' => $manager->employee_number,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $memo->refresh();
        if ($version >= 2) {
            $memo->currentWorkflowStep->update(['decision' => 'forwarded']);
            $next = $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => 3, 'stage' => WorkflowStepType::AmCmcToScrutiny,
                'role' => UserRole::ManagerOperations->value, 'decision' => 'pending',
                'assigned_name' => 'CMC Manager', 'assigned_employee_number' => 'CMC-001',
            ]);
            $memo->update(['current_workflow_step_id' => $next->id, 'status' => MemoStatus::AmCmcReview]);
        } else {
            $memo->lineManagerApproval->update(['decision' => 'approved']);
            $memo->update(['current_stage' => WorkflowStage::OperationsManager]);
        }

        $this->actingAs($manager)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
        $this->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
        $this->actingAs($sender)->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id])
            ->assertSeeText($manager->employee_number);
    }

    #[TestWith([UserRole::StationManager, 1])]
    #[TestWith([UserRole::StationManager, 2])]
    #[TestWith([UserRole::AssistantManager, 1])]
    #[TestWith([UserRole::AssistantManager, 2])]
    public function test_sent_transfers_have_five_columns_and_incoming_transfers_are_tagged_until_opened(UserRole $role, int $version): void
    {
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(9, 30));
        $sender = $this->manager($role);
        $recipient = $this->manager($role);
        $memo = $this->pendingMemo($sender, $role, $version);
        if ($version >= 2) {
            $contract = ServiceContract::query()->create([
                'contract_group' => (string) str()->ulid(),
                'contractor_id' => Contractor::factory()->create()->id,
                'service_type' => $memo->service_type,
                'contract_number' => 'HANDOVER-CONTRACT', 'title' => 'Handover contract',
                'effective_from' => now()->startOfYear(), 'effective_to' => now()->endOfYear(),
            ]);
            $memo->update(['service_contract_id' => $contract->id]);
        }
        $memo->update(['submitted_at' => now(), 'station_manager_opened_at' => now(), 'line_manager_opened_at' => now()]);
        $this->travel(2)->days();

        $this->handover($memo, $sender, $recipient, $role);

        $sent = $this->actingAs($sender)->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()
            ->assertSeeInOrder(['S.No.', 'SDM Serial Number', 'Received On', 'Sent To', 'Sent on'])
            ->assertSeeText($recipient->name)->assertSeeText($recipient->employee_number)
            ->assertSeeText('10-12-2026')->assertSeeText('12-12-2026')
            ->assertDontSee('href="'.route('sdm-memos.show', $memo).'"', false);
        preg_match('/<thead[^>]*>(.*?)<\/thead>/s', $sent->getContent(), $head);
        $this->assertSame(5, preg_match_all('/<th\b/', $head[1]));

        $this->actingAs($recipient)->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
        foreach (['pending', 'pending_action', 'urgent_pending_action'] as $category) {
            $this->get(route('sdm-memos.index', ['category' => $category]))
                ->assertOk()->assertSeeText($memo->serial_number)
                ->assertSeeText('Transferred by:')->assertSeeText($sender->name)->assertSeeText($sender->employee_number);
        }

        $this->actingAs($sender)->get(route('sdm-memos.show', $memo));
        $this->actingAs($recipient)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertSeeText('Transferred by:');
        $this->get(route('sdm-memos.show', $memo))->assertOk();
        $this->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertSeeText($memo->serial_number)->assertDontSeeText('Transferred by:');
        $this->get(route('sdm-memos.show', $memo))->assertOk();
        $this->assertSame(1, $memo->auditLogs()->where('event', 'memo.handover.opened')->where('actor_id', $recipient->id)->count());

        $this->travel(1)->days();
        $this->handover($memo, $recipient, $sender, $role);
        $this->actingAs($recipient)->get(route('sdm-memos.index', ['category' => 'transferred']))
            ->assertOk()->assertSeeText('12-12-2026')->assertSeeText('13-12-2026');
        $this->actingAs($sender)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertSeeText('Transferred by:')->assertSeeText($recipient->employee_number);
        $this->get(route('sdm-memos.show', $memo))->assertOk();
        $this->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertDontSeeText('Transferred by:');
    }

    private function handover(ServiceDeficiencyMemo $memo, User $sender, User $recipient, UserRole $role): void
    {
        $route = $role === UserRole::StationManager ? 'sdm-memos.station-manager.update' : 'sdm-memos.line-manager.update';
        $field = $role === UserRole::StationManager ? 'station_manager_employee_number' : 'line_manager_employee_number';

        $this->actingAs($sender)->patch(route($route, $memo), [$field => $recipient->employee_number])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function manager(UserRole $role): User
    {
        $manager = User::factory()->create(['employee_number' => fake()->unique()->bothify('MANAGER-#####')]);
        $manager->assignRole($role->value);

        return $manager;
    }

    private function pendingMemo(User $manager, UserRole $role, int $version, string $source = 'workflow'): ServiceDeficiencyMemo
    {
        $isStationManager = $role === UserRole::StationManager;
        $stage = $isStationManager ? WorkflowStage::StationManager : WorkflowStage::LineManager;
        $memo = ServiceDeficiencyMemo::factory()->create([
            'created_by' => $manager->id,
            'serial_number' => fake()->unique()->bothify('TRANSFER-#####'),
            'workflow_version' => $version,
            'is_urgent' => true,
            'status' => $version >= 2
                ? ($isStationManager ? MemoStatus::AwaitingStationManager : MemoStatus::LineReview)
                : ($isStationManager ? MemoStatus::Submitted : MemoStatus::UnderReview),
            'current_stage' => $version >= 2 ? null : $stage,
        ]);
        $assignment = [
            'assigned_to' => $manager->id, 'assigned_name' => $manager->name,
            'assigned_employee_number' => $manager->employee_number,
            'decision' => 'pending', 'assignment_source' => $source,
            'sequence' => $isStationManager ? 1 : 2,
        ];
        if ($version >= 2) {
            $step = $memo->workflowSteps()->create([
                ...$assignment, 'round' => 1, 'role' => $role->value,
                'stage' => $isStationManager ? WorkflowStepType::StationManager : WorkflowStepType::LineReview,
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        } else {
            $memo->approvals()->create([...$assignment, 'role' => $stage]);
        }

        return $memo->refresh();
    }
}
