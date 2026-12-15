<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerCmcForwardedMemosTest extends TestCase
{
    use RefreshDatabase;

    public function test_forwarded_tab_lists_forwarded_sdms_through_later_workflow_stages(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create()->assignRole(UserRole::ManagerOperations);
        $forwardedIds = [];

        foreach ([WorkflowStepType::CmcAssignment, WorkflowStepType::CmcAssessment, WorkflowStepType::CmcVerification, WorkflowStepType::AmCmcToDgm, WorkflowStepType::DgmApproval, null] as $stage) {
            $memo = ServiceDeficiencyMemo::factory()->create(['status' => $stage === null ? MemoStatus::Closed : MemoStatus::CmcScrutiny]);
            $this->step($memo, WorkflowStepType::AmCmcToScrutiny, 'forwarded');
            if ($stage !== null) {
                $memo->update(['current_workflow_step_id' => $this->step($memo, $stage, 'pending')]);
            }
            $forwardedIds[] = $memo->id;
        }

        $aft = ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::CmcAssignment]);
        $this->step($aft, WorkflowStepType::DgmAftReview, 'forwarded');
        $this->step($aft, WorkflowStepType::AmCmcToScrutiny, 'forwarded');
        $this->step($aft, WorkflowStepType::AmCmcToScrutiny, 'forwarded');
        $aft->update(['current_workflow_step_id' => $this->step($aft, WorkflowStepType::CmcAssignment, 'pending')]);
        $forwardedIds[] = $aft->id;

        foreach (['pending', 'returned'] as $decision) {
            $memo = ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::AmCmcReview]);
            $memo->update(['current_workflow_step_id' => $this->step($memo, WorkflowStepType::AmCmcToScrutiny, $decision)]);
        }
        $unforwarded = ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::CmcAssignment]);
        $unforwarded->update(['current_workflow_step_id' => $this->step($unforwarded, WorkflowStepType::CmcAssignment, 'pending')]);

        $response = $this->actingAs($manager)->get(route('sdm-memos.index', ['category' => 'forwarded_to_sm_cmc']))
            ->assertOk()
            ->assertSee('SDMs forwarded to SM CMC')
            ->assertSee('name="category" value="forwarded_to_sm_cmc"', false)
            ->assertDontSee('id="bulk-line-receipts-form"', false);

        $this->assertSame($forwardedIds, $response->viewData('memos')->pluck('id')->sort()->values()->all());

        $this->get(route('sdm-memos.index', ['category' => 'forwarded_to_sm_cmc', 'station_id' => $aft->station_id]))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$aft->id]);
    }

    public function test_forwarded_tab_uses_the_received_from_lines_data_columns_and_filters(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create()->assignRole(UserRole::ManagerOperations);

        $received = $this->actingAs($manager)->get(route('sdm-memos.index', ['category' => 'received_from_lines']))->assertOk();
        $forwarded = $this->get(route('sdm-memos.index', ['category' => 'forwarded_to_sm_cmc']))
            ->assertOk()
            ->assertSee('aria-label="Open Line filter"', false)
            ->assertSee('aria-label="Open Current status filter"', false);

        $this->assertSame($this->dataHeadings($received->getContent()), $this->dataHeadings($forwarded->getContent()));
    }

    public function test_other_roles_cannot_open_the_manager_cmc_forwarded_tab(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $teamLead = User::factory()->create()->assignRole(UserRole::CmcTeamLead);

        $this->actingAs($teamLead)->from(route('sdm-memos.index'))
            ->get(route('sdm-memos.index', ['category' => 'forwarded_to_sm_cmc']))
            ->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHasErrors('category');
    }

    private function step(ServiceDeficiencyMemo $memo, WorkflowStepType $stage, string $decision): int
    {
        return $memo->workflowSteps()->create([
            'round' => 1,
            'sequence' => $memo->workflowSteps()->count() + 1,
            'stage' => $stage->value,
            'role' => $stage->role()->value,
            'assigned_name' => $stage->label(),
            'decision' => $decision,
        ])->id;
    }

    private function dataHeadings(string $html): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $headings = (new \DOMXPath($document))->query('//table[@data-server-paginated]/thead/tr[1]/th');

        return collect($headings)
            ->map(fn (\DOMElement $heading): string => preg_replace('/\s+/', ' ', trim($heading->textContent)))
            ->reject(fn (string $heading): bool => in_array($heading, ['Select All', 'Action'], true))
            ->values()->all();
    }
}
