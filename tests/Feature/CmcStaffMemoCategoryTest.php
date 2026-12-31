<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcStaffMemoCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([null, 'All SDMs'])]
    #[TestWith(['pending', 'Pending SDMs'])]
    #[TestWith(['pending_action', 'Pending SDMs'])]
    #[TestWith(['urgent_pending_action', 'Pending SDMs'])]
    #[TestWith(['processed', 'Processed SDMs'])]
    #[TestWith(['reverted', 'Reverted SDMs'])]
    public function test_cmc_staff_have_category_tabs_and_sidebar_submenus_with_drafts(?string $category, string $activeLabel): void
    {
        $staff = $this->staff();

        $response = $this->actingAs($staff)->get(route('sdm-memos.index', array_filter(['category' => $category])))
            ->assertOk();

        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);

        foreach (['//nav[@aria-label="SDM categories"]', '//ul[@aria-label="SDM submenus"]'] as $navigation) {
            $links = $xpath->query($navigation.'//a');
            $expectedLabels = ['All SDMs', 'Pending SDMs', 'Processed SDMs', 'Reverted SDMs'];
            if ($navigation === '//ul[@aria-label="SDM submenus"]') {
                $expectedLabels[] = 'Drafts';
            }
            $this->assertSame($expectedLabels, array_map(
                fn ($link): string => trim($xpath->query('./span[1]', $link)->item(0)?->textContent ?? $link->textContent), iterator_to_array($links),
            ));
            $this->assertSame($activeLabel, trim($xpath->query($navigation.'//a[@aria-current="page"]')->item(0)?->textContent ?? ''));
            $this->assertSame(route('sdm-memos.index', ['category' => 'processed']), $links->item(2)->getAttribute('href'));
        }
    }

    public function test_processed_sdms_are_selected_by_the_current_staffs_completed_assessment_history(): void
    {
        $staff = $this->staff();
        $other = $this->staff();
        $processed = $this->memo($staff, 'MY-PROCESSED', 'forwarded', $staff);
        $processed->update(['cmc_staff_id' => $other->id, 'status' => MemoStatus::Closed, 'current_workflow_step_id' => null]);
        $processed->workflowSteps()->create([
            'round' => 2, 'sequence' => 2, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $other->id, 'assigned_name' => $other->name,
            'decision' => 'forwarded', 'acted_by' => $staff->id, 'acted_at' => now(),
        ]);
        $this->memo($staff, 'OTHER-PROCESSED', 'forwarded', $other);
        $this->memo($staff, 'MY-PENDING');
        $saved = $this->memo($staff, 'SAVED-PROPOSAL');
        $saved->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment,
            'proposed_by' => $staff->id, 'proposed_total' => 100, 'status' => 'proposed',
        ]);
        $teamLeadStep = $this->memo($staff, 'TEAM-LEAD-ASSESSMENT', 'forwarded', $staff);
        $teamLeadStep->currentWorkflowStep->update(['role' => UserRole::CmcTeamLead->value]);
        $unrelated = $this->memo($staff, 'OTHER-STAGE', 'forwarded', $staff);
        $unrelated->currentWorkflowStep->update(['stage' => WorkflowStepType::LineReview]);

        $this->actingAs($staff)->get(route('sdm-memos.index', ['category' => 'processed']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 1 && $memos->first()->is($processed))
            ->assertDontSee('id="bulk-verify-form"', false)
            ->assertDontSee('SAVED-PROPOSAL');
    }

    public function test_processed_sdms_keep_filters_pagination_and_operator_options_scoped_to_the_current_staff(): void
    {
        $staff = $this->staff();
        for ($index = 1; $index <= 16; $index++) {
            $this->memo($staff, 'PROCESSED-'.$index, 'forwarded', $staff)
                ->update(['contractor_name' => 'Processed contractor']);
        }
        $this->memo($staff, 'PROCESSED-17', 'forwarded', $this->staff())
            ->update(['contractor_name' => 'Other contractor']);

        $response = $this->actingAs($staff)->get(route('sdm-memos.index', ['category' => 'processed', 'contractor_name' => 'Processed contractor']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 16)
            ->assertViewHas('operatorFilterOptions', fn ($options): bool => $options['contractor_name']->all() === ['Processed contractor'])
            ->assertSee('name="category" value="processed"', false);

        $this->assertStringContainsString('category=processed', $response->viewData('memos')->nextPageUrl());
        $this->get(route('sdm-memos.index', ['category' => 'processed', 'serial_number' => 'PROCESSED-16']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 1 && $memos->first()->serial_number === 'PROCESSED-16');

        $response = $this->get(route('sdm-memos.index', ['category' => 'processed', 'serial_number' => 'PROCESSED-1']))
            ->assertOk();

        $this->assertSame(8, $response->viewData('memos')->total());
        $this->assertSame([
            'PROCESSED-1', 'PROCESSED-10', 'PROCESSED-11', 'PROCESSED-12',
            'PROCESSED-13', 'PROCESSED-14', 'PROCESSED-15', 'PROCESSED-16',
        ], $response->viewData('memos')->pluck('serial_number')->sort()->values()->all());
    }

    public function test_pending_and_all_sdms_keep_their_existing_scope(): void
    {
        $staff = $this->staff();
        $pending = $this->memo($staff, 'MY-PENDING');
        $this->memo($staff, 'MY-PROCESSED', 'forwarded', $staff);
        $this->memo($this->staff(), 'OTHER-PENDING');

        $this->actingAs($staff)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 1 && $memos->first()->is($pending));
        $this->get(route('sdm-memos.index'))->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 3);
    }

    public function test_other_roles_cannot_select_the_staff_processed_category(): void
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::CmcTeamLead->value);

        $this->actingAs($user)->get(route('sdm-memos.index', ['category' => 'processed']))
            ->assertSessionHasErrors(['category' => 'The selected category is invalid.']);
    }

    private function staff(): User
    {
        $staff = User::factory()->create();
        $staff->assignRole(UserRole::CmcStaff->value);

        return $staff;
    }

    private function memo(User $assignee, string $serial, string $decision = 'pending', ?User $actor = null): ServiceDeficiencyMemo
    {
        $memo = ServiceDeficiencyMemo::factory()->create([
            'serial_number' => $serial, 'cmc_staff_id' => $assignee->id, 'status' => MemoStatus::CmcScrutiny,
        ]);
        $step = $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
            'decision' => $decision, 'acted_by' => $actor?->id, 'acted_at' => $actor ? now() : null,
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);

        return $memo;
    }
}
