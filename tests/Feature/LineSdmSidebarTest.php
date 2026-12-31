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

class LineSdmSidebarTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['station_manager'])]
    #[TestWith(['assistant_manager'])]
    public function test_line_sidebar_links_to_queues_and_permitted_drafts_from_other_pages(string $role): void
    {
        $user = $this->manager($role);
        $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        $links = $this->links($response->getContent());

        $expectedLabels = ['All SDMs', 'Pending SDMs', 'Transferred SDMs', 'Reverted SDMs'];
        $expectedUrls = [
            route('sdm-memos.index', ['acknowledge_notifications' => 1]),
            route('sdm-memos.index', ['category' => 'pending']),
            route('sdm-memos.index', ['category' => 'transferred']),
            route('sdm-memos.index', ['category' => 'reverted']),
        ];
        if ($role === 'station_manager') {
            $expectedLabels[] = 'Drafts';
            $expectedUrls[] = route('sdm-memos.drafts');
        }

        $this->assertSame($expectedLabels, array_map(
            fn (\DOMElement $link): string => $link->getAttribute('title'), $links,
        ));
        $this->assertSame($expectedUrls, array_map(fn (\DOMElement $link): string => $link->getAttribute('href'), $links));
        $this->assertSame([0, 0, 0, 0], $this->counts($response->getContent()));
    }

    #[TestWith(['station_manager', 1])]
    #[TestWith(['station_manager', 2])]
    #[TestWith(['assistant_manager', 1])]
    #[TestWith(['assistant_manager', 2])]
    public function test_unread_counts_are_personal_and_listing_does_not_mark_memos_read(string $role, int $version): void
    {
        $user = $this->manager($role);
        $unread = $this->memo($user, $version);
        $read = $this->memo($user, $version);
        $read->forceFill([$role === 'station_manager' ? 'station_manager_opened_at' : 'line_manager_opened_at' => now()])->save();
        $this->memo(User::factory()->create()->assignRole($role), $version);
        $closed = $this->memo($user, $version);
        $closed->update(['status' => MemoStatus::Closed]);

        $response = $this->actingAs($user)->get(route('sdm-memos.index', ['acknowledge_notifications' => 1]))->assertOk();
        $this->assertSame([1, 1, 0, 0], $this->counts($response->getContent()));
        $this->assertNull($unread->refresh()->getAttribute($role === 'station_manager' ? 'station_manager_opened_at' : 'line_manager_opened_at'));

        $this->get(route('sdm-memos.show', $unread))->assertOk();
        $response = $this->get(route('profile.edit'))->assertOk();
        $this->assertSame([0, 0, 0, 0], $this->counts($response->getContent()));
    }

    #[TestWith(['station_manager', 1])]
    #[TestWith(['station_manager', 2])]
    #[TestWith(['assistant_manager', 1])]
    #[TestWith(['assistant_manager', 2])]
    public function test_new_handover_is_unread_for_recipient_and_opening_is_audited_once(string $role, int $version): void
    {
        $recipient = $this->manager($role);
        $sender = User::factory()->create()->assignRole($role);
        $memo = $this->memo($recipient, $version);
        $memo->forceFill([$role === 'station_manager' ? 'station_manager_opened_at' : 'line_manager_opened_at' => now()])->save();
        ($version === 2 ? $memo->currentWorkflowStep : $memo->approvals()->first())->update(['assignment_source' => 'handover']);
        $prefix = $role === 'station_manager' ? 'station_manager' : 'line_manager';
        $memo->auditLogs()->create([
            'actor_id' => $sender->id, 'event' => 'memo.'.$prefix.'.handed_over',
            'after_values' => [$prefix.'_id' => $recipient->id],
        ]);

        $response = $this->actingAs($sender)->get(route('sdm-memos.index', ['category' => 'transferred']))->assertOk();
        $this->assertSame([0, 0, 0, 0], $this->counts($response->getContent()));
        $response = $this->actingAs($recipient)->get(route('profile.edit'))->assertOk();
        $this->assertSame([1, 1, 0, 0], $this->counts($response->getContent()));
        $this->get(route('sdm-memos.show', $memo))->assertOk();
        $this->get(route('sdm-memos.show', $memo))->assertOk();
        $response = $this->get(route('profile.edit'))->assertOk();
        $this->assertSame([0, 0, 0, 0], $this->counts($response->getContent()));
        $this->assertSame(1, $memo->auditLogs()->where('event', 'memo.inbox.opened')->where('actor_id', $recipient->id)->count());
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_reverted_memo_becomes_unread_again_after_each_return(int $version): void
    {
        $user = $this->manager('station_manager');
        $memo = $this->memo($user, $version);
        $this->actingAs($user)->get(route('sdm-memos.show', $memo))->assertOk();

        foreach ([2, 3] as $sequence) {
            if ($version === 2) {
                $memo->workflowSteps()->create([
                    'round' => 1, 'sequence' => $sequence, 'stage' => WorkflowStepType::LineReview,
                    'role' => UserRole::AssistantManager->value, 'assigned_name' => 'Line Manager', 'decision' => 'returned',
                    'acted_at' => now(),
                ]);
            }
            $memo->auditLogs()->create([
                'event' => 'memo.workflow.return',
                'after_values' => ['stage' => $version === 2 ? WorkflowStepType::LineReview->value : WorkflowStage::LineManager->value, 'returned_to' => $user->id],
            ]);

            $response = $this->get(route('sdm-memos.index', ['category' => 'reverted']))->assertOk();
            $this->assertSame([1, 1, 0, 1], $this->counts($response->getContent()));
            $response = $this->get(route('sdm-memos.show', $memo))->assertOk();
            $this->assertSame([0, 0, 0, 0], $this->counts($response->getContent()));
        }
    }

    #[TestWith([null, 'All SDMs'])]
    #[TestWith(['pending', 'Pending SDMs'])]
    #[TestWith(['pending_action', 'Pending SDMs'])]
    #[TestWith(['urgent_pending_action', 'Pending SDMs'])]
    #[TestWith(['transferred', 'Transferred SDMs'])]
    #[TestWith(['reverted', 'Reverted SDMs'])]
    public function test_only_the_open_queue_is_current(?string $category, string $label): void
    {
        $user = $this->manager('station_manager');
        $response = $this->actingAs($user)->get(route('sdm-memos.index', ['category' => $category]))->assertOk();
        $current = array_values(array_filter($this->links($response->getContent()), fn (\DOMElement $link): bool => $link->getAttribute('aria-current') === 'page'));

        $this->assertCount(1, $current);
        $this->assertSame($label, $current[0]->getAttribute('title'));
    }

    private function manager(string $role): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        return User::factory()->create()->assignRole($role);
    }

    private function memo(User $user, int $version): ServiceDeficiencyMemo
    {
        $stationManager = $user->hasRole(UserRole::StationManager);
        $legacyStage = $stationManager ? WorkflowStage::StationManager : WorkflowStage::LineManager;
        $memo = ServiceDeficiencyMemo::factory()->create([
            'workflow_version' => $version,
            'serial_number' => fake()->unique()->bothify('SIDEBAR-#####'),
            'created_by' => User::factory(),
            'status' => $version === 1 ? MemoStatus::Submitted : ($stationManager ? MemoStatus::AwaitingStationManager : MemoStatus::LineReview),
            'current_stage' => $version === 1 ? $legacyStage : null,
        ]);
        $assignment = ['sequence' => 1, 'assigned_to' => $user->id, 'assigned_name' => $user->name, 'decision' => 'pending'];
        if ($version === 1) {
            $memo->approvals()->create([...$assignment, 'role' => $legacyStage->value]);
        } else {
            $contract = ServiceContract::query()->create([
                'contract_group' => (string) str()->ulid(),
                'contractor_id' => Contractor::factory()->create()->id,
                'service_type' => $memo->service_type,
                'contract_number' => $memo->serial_number, 'title' => 'Sidebar test contract',
                'effective_from' => now()->startOfYear(), 'effective_to' => now()->endOfYear(),
            ]);
            $step = $memo->workflowSteps()->create([
                ...$assignment, 'round' => 1, 'role' => $user->getRoleNames()->first(),
                'stage' => $stationManager ? WorkflowStepType::StationManager : WorkflowStepType::LineReview,
            ]);
            $memo->update(['current_workflow_step_id' => $step->id, 'service_contract_id' => $contract->id]);
        }

        return $memo;
    }

    private function links(string $html): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);

        return iterator_to_array((new \DOMXPath($document))->query('//ul[@aria-label="SDM submenus"]//a'));
    }

    private function counts(string $html): array
    {
        return array_map(function (\DOMElement $link): int {
            $badges = (new \DOMXPath($link->ownerDocument))->query('.//*[@data-sdm-unread-count]', $link);
            $this->assertCount(1, $badges);

            return (int) $badges->item(0)->getAttribute('data-sdm-unread-count');
        }, array_values(array_filter($this->links($html), fn (\DOMElement $link): bool => $link->getAttribute('title') !== 'Drafts')));
    }
}
