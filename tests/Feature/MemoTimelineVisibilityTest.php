<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MemoTimelineVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_timeline_stops_at_sm_review_while_pending_with_an_sm(int $version): void
    {
        [$memo, $sm] = $this->pendingMemo($version);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertViewHas($version === 2 ? 'timelineSteps' : 'timelineApprovals', fn ($steps): bool => $steps->pluck('sequence')->all() === [1])
            ->assertDontSee(WorkflowStepType::LineReview->label());

        $this->actingAs($this->user(UserRole::StationManager))->get(route('sdm-memos.show', $memo))->assertForbidden();
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_timeline_includes_am_review_after_sm_forwards_and_hides_later_levels(int $version): void
    {
        [$memo, $sm, $am] = $this->pendingMemo($version);
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'forward_to_employee_number' => $am->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertViewHas($version === 2 ? 'timelineSteps' : 'timelineApprovals', fn ($steps): bool => $steps->pluck('sequence')->all() === [1, 2])
            ->assertDontSee(WorkflowStepType::AmCmcToScrutiny->label());

        $this->actingAs($this->user(UserRole::StationManager))->get(route('sdm-memos.show', $memo))->assertForbidden();
    }

    #[TestWith([''])]
    #[TestWith(["Review <station record>\nCheck the second page."])]
    public function test_case_timeline_opens_only_from_its_button_even_when_workflow_remarks_exist(string $remarks): void
    {
        [$memo, $sm, $am] = $this->pendingMemo(2);
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'forward_to_employee_number' => $am->employee_number,
            'remarks' => $remarks,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $response = $this->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('x-on:click="$dispatch(\'open-modal\', \'case-timeline-modal-'.$memo->id.'\')"', false)
            ->assertDontSee('data-case-timeline', false)
            ->assertDontSee('<station record>', false);

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $popups = $xpath->query('//*[@*[name() = "x-on:open-modal.window" and contains(., "case-timeline-modal-'.$memo->id.'")]]');
        $this->assertCount(1, $popups);
        $popup = $popups->item(0);
        $this->assertStringContainsString('show: false', $popup->getAttribute('x-data'));
        $this->assertSame('show', $popup->getAttribute('x-show'));
        $this->assertStringContainsString('Case timeline', $popup->textContent);
        $this->assertStringContainsString($remarks, $popup->textContent);
    }

    #[TestWith([1, 'Station Manager issued and signed the SDM.'])]
    #[TestWith([2, 'Station Manager issued and signed the SDM.'])]
    #[TestWith([1, 'Cancellation requested by Station Manager.'])]
    #[TestWith([2, 'Cancellation requested by Station Manager.'])]
    public function test_remarks_section_is_hidden_when_sm_has_only_automatic_remarks(int $version, string $remarks): void
    {
        [$memo, $sm] = $this->pendingMemo($version);
        $relation = $version === 2 ? $memo->workflowSteps() : $memo->approvals();
        $relation->where('sequence', 1)->update([
            'decision' => 'forwarded', 'acted_by' => $sm->id, 'acted_at' => now(), 'remarks' => $remarks,
        ]);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertDontSee('aria-label="SDM remarks"', false)
            ->assertViewHas('workflowRemarks', []);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_remarks_section_displays_only_the_explicit_sm_cancellation_remarks(int $version): void
    {
        [$memo, $sm] = $this->pendingMemo($version);
        $relation = $version === 2 ? $memo->workflowSteps() : $memo->approvals();
        $relation->where('sequence', 1)->update([
            'decision' => 'forwarded', 'acted_by' => $sm->id, 'acted_at' => now(),
            'remarks' => "Cancellation requested by Station Manager.\n\nPlease check <station records>.",
        ]);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('aria-label="SDM remarks"', false)
            ->assertSee('Please check <station records>.')
            ->assertDontSee('Please check <station records>.', false)
            ->assertViewHas('workflowRemarks', fn ($remarks): bool => array_column($remarks, 'remarks') === ['Please check <station records>.']);
    }

    public function test_sdm_details_display_all_saved_incident_remarks(): void
    {
        [$memo, $sm] = $this->pendingMemo(2);
        $memo->update(['station_record_brief_remarks' => 'Station record remark.']);
        $memo->deficiencies()->create(['type' => DeficiencyType::Other->value, 'remarks' => 'Deficiency remark.']);
        $memo->cashCheck()->create(['remarks' => 'Cash-check remark.']);
        $memo->publicComplaint()->create([
            'complaint_serial_number' => 'PC-1',
            'station_id' => $memo->station_id,
            'station_name' => $memo->station_name,
            'remarks' => 'Complaint remark <follow-up>.',
        ]);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee(['Station record remark.', 'Deficiency remark.', 'Cash-check remark.', 'Complaint remark <follow-up>.'])
            ->assertDontSee('Complaint remark <follow-up>.', false);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_remarks_section_displays_each_hierarchy_levels_remarks_and_author_above_history(int $version): void
    {
        [$memo] = $this->pendingMemo($version);
        $stages = $version === 2 ? WorkflowStepType::cases() : WorkflowStage::cases();
        $expected = [];
        foreach ($stages as $index => $stage) {
            $author = $this->user($stage->role());
            $author->update(['name' => 'Remark author <'.$index.'>']);
            $remark = "Review <level {$index}>\nPlease verify the evidence.";
            $attributes = [
                'assigned_to' => $author->id,
                'assigned_name' => 'Different assignee',
                'acted_by' => $author->id,
                'acted_at' => now(),
                'decision' => ['forwarded', 'returned', 'approved'][$index % 3],
                'remarks' => $remark,
            ];
            if ($version === 2) {
                $memo->workflowSteps()->updateOrCreate(['sequence' => $index + 1], [
                    ...$attributes, 'round' => $index < 8 ? 1 : 2,
                    'stage' => $stage->value, 'role' => $stage->role()->value,
                    'actor_name' => $author->name,
                ]);
            } else {
                $memo->approvals()->updateOrCreate(['sequence' => $index + 1], [
                    ...$attributes, 'role' => $stage->value, 'signer_name' => $author->name,
                ]);
            }
            $expected[] = [$stage->label(), $author->name, $remark];
        }

        $response = $this->actingAs($this->user(UserRole::Administrator))->get(route('sdm-memos.show', $memo));

        $response->assertOk()->assertSeeInOrder([
            'SDM remarks', $expected[0][2], $version === 2 ? 'Case timeline' : 'Approval history',
        ]);
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $rows = $xpath->query('//section[@aria-label="SDM remarks" and not(ancestor::details)]//li');
        $this->assertCount(count($expected), $rows);
        foreach ($expected as $index => [$label, $author, $remark]) {
            $row = $rows->item($index)->textContent;
            $this->assertStringContainsString($label, $row);
            $this->assertStringContainsString($author, $row);
            $this->assertStringContainsString($remark, $row);
            $response->assertDontSee($remark, false)->assertDontSee($author, false);
        }
    }

    #[TestWith([WorkflowStepType::AmCmcToScrutiny, 'forwarded', 'AM/Manager CMC – Initial Review'])]
    #[TestWith([WorkflowStepType::AmCmcToDgm, 'forwarded', 'AM/Manager CMC – Final Review'])]
    #[TestWith([WorkflowStepType::AmCmcToScrutiny, 'returned', 'AM/Manager CMC – Initial Review'])]
    #[TestWith([WorkflowStepType::AmCmcToDgm, 'returned', 'AM/Manager CMC – Final Review'])]
    #[TestWith([WorkflowStepType::LineReview, 'returned', 'AM/Manager (Line) review'])]
    public function test_remarks_preserve_other_workflow_labels(WorkflowStepType $stage, string $decision, string $label): void
    {
        [$memo] = $this->pendingMemo(2);
        $manager = $this->user($stage->role());
        $memo->workflowSteps()->where('sequence', 3)->update([
            'stage' => $stage->value,
            'role' => $stage->role()->value,
            'decision' => $decision,
            'acted_by' => $manager->id,
            'actor_name' => $manager->name,
            'acted_at' => now(),
            'remarks' => 'Please verify the incident evidence.',
        ]);

        $this->actingAs($this->user(UserRole::Administrator))->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertViewHas('workflowRemarks', fn ($remarks): bool => array_column($remarks, 'label') === [$label]);
    }

    #[TestWith(['Station Manager issued and signed the SDM.', []])]
    #[TestWith(['Cancellation requested by Station Manager.', []])]
    #[TestWith(["Cancellation requested by Station Manager.\n\nPlease verify the incident.", ['Please verify the incident.']])]
    public function test_legacy_return_history_displays_only_explicit_sm_remarks(string $remarks, array $expectedSmRemarks): void
    {
        [$memo, $sm, $am] = $this->pendingMemo(1);
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward', 'forward_to_employee_number' => $am->employee_number,
        ])->assertSessionHasNoErrors();
        $memo->approvals()->where('role', WorkflowStage::StationManager->value)->update(['remarks' => $remarks]);
        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Please correct the station record.',
        ])->assertSessionHasNoErrors();

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertViewHas('workflowRemarks', fn ($remarks): bool => array_column($remarks, 'remarks') === [
                ...$expectedSmRemarks, 'Please correct the station record.',
            ]);
    }

    public function test_remarks_section_preserves_legacy_return_remarks_with_the_original_authors(): void
    {
        [$memo, $sm, $am] = $this->pendingMemo(1);
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward', 'forward_to_employee_number' => $am->employee_number,
            'remarks' => 'Original SM forwarding remark.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Please correct the station record.',
        ])->assertSessionHasNoErrors();

        $this->actingAs($memo->creator)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('Original SM forwarding remark.')
            ->assertDontSee('Please correct the station record.')
            ->assertDontSee('Revert remarks from AM/Manager (Line)')
            ->assertViewHas('legacyTimelineHistory', fn ($steps): bool => $steps->every(fn ($step): bool => $step->role === WorkflowStage::StationManager));

        $response = $this->actingAs($sm)->get(route('sdm-memos.show', $memo));

        $response->assertOk()->assertSeeInOrder([
            'SDM remarks', $sm->name, 'Original SM forwarding remark.',
            $am->name, 'Please correct the station record.', 'Approval history',
        ]);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_remarks_section_respects_hierarchy_visibility_and_omits_blank_remarks(int $version): void
    {
        [$memo, $sm] = $this->pendingMemo($version);
        $relation = $version === 2 ? $memo->workflowSteps() : $memo->approvals();
        $relation->where('sequence', 1)->update(['remarks' => '   ']);
        $relation->where('sequence', 3)->update(['remarks' => 'Restricted AM/Manager CMC remark.']);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSee('aria-label="SDM remarks"', false)
            ->assertDontSee('Restricted AM/Manager CMC remark.');
    }

    #[TestWith([1, false, false])]
    #[TestWith([2, false, false])]
    #[TestWith([1, true, false])]
    #[TestWith([2, true, false])]
    #[TestWith([1, false, true])]
    #[TestWith([2, false, true])]
    #[TestWith([1, true, true])]
    #[TestWith([2, true, true])]
    public function test_station_controller_cannot_see_am_line_or_higher_actions_and_remarks(int $version, bool $customRole, bool $cancelled): void
    {
        [$memo] = $this->pendingMemo($version);
        $controller = $memo->creator;
        if ($customRole) {
            $role = Role::findOrCreate('station_controller');
            $role->syncPermissions(Role::findByName(UserRole::Station->value)->permissions);
            $controller->syncRoles($role);
        }
        $stages = $version === 2 ? WorkflowStepType::cases() : WorkflowStage::cases();
        $restrictedRemarks = [];
        foreach ($stages as $index => $stage) {
            $author = $this->user($stage->role());
            $remark = "Private hierarchy remark {$index}.";
            $attributes = [
                'sequence' => $index + 1,
                'assigned_to' => $author->id,
                'assigned_name' => $author->name,
                'acted_by' => $author->id,
                'acted_at' => now(),
                'remarks' => $remark,
                'decision' => $cancelled && $index === count($stages) - 1 ? 'cancelled' : ($index === 1 ? 'returned' : 'forwarded'),
            ];
            if ($version === 2) {
                $memo->workflowSteps()->updateOrCreate(['sequence' => $index + 1], [
                    ...$attributes, 'round' => 1, 'stage' => $stage->value,
                    'role' => $stage->role()->value, 'actor_name' => $author->name,
                ]);
            } else {
                $memo->approvals()->updateOrCreate(['sequence' => $index + 1], [
                    ...$attributes, 'role' => $stage->value, 'signer_name' => $author->name,
                ]);
            }
            if ($index > 0) {
                $restrictedRemarks[] = $remark;
            }
        }
        if ($cancelled) {
            $memo->update(['status' => MemoStatus::Cancelled]);
        }

        $this->actingAs($controller)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertViewHas($version === 2 ? 'timelineSteps' : 'timelineApprovals', fn ($steps): bool => $steps->pluck('sequence')->all() === [1])
            ->assertSee('Private hierarchy remark 0.')
            ->assertDontSee($restrictedRemarks)
            ->assertDontSee('data-timeline-state="returned"', false)
            ->assertDontSee('data-timeline-state="cancelled"', false);
    }

    #[TestWith([UserRole::Administrator])]
    #[TestWith([UserRole::CmcStaff])]
    public function test_reassessment_timeline_hides_waiting_stages_and_keeps_current_staff_review_after_assignment(UserRole $viewerRole): void
    {
        [$memo, $sm] = $this->pendingMemo(2);
        $viewer = $this->user($viewerRole);
        $assignee = $this->user(UserRole::CmcStaff);
        $events = [];
        foreach (WorkflowStepType::generalRoute() as $index => $stage) {
            $events[] = [$index + 1, 1, $stage, $index < 5 ? 'forwarded' : ($index === 5 ? 'returned' : 'pending')];
        }
        $events = [...$events,
            [9, 2, WorkflowStepType::CmcAssessment, 'returned'],
            [13, 3, WorkflowStepType::CmcAssignment, 'forwarded'],
            [14, 3, WorkflowStepType::CmcAssessment, 'pending'],
            [15, 3, WorkflowStepType::CmcVerification, 'pending'],
            [16, 3, WorkflowStepType::AmCmcToDgm, 'pending'],
            [17, 3, WorkflowStepType::DgmApproval, 'pending'],
        ];
        foreach ($events as [$sequence, $round, $stage, $decision]) {
            $step = $memo->workflowSteps()->updateOrCreate(['sequence' => $sequence], [
                'round' => $round, 'stage' => $stage->value, 'role' => $stage->role()->value,
                'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
                'decision' => $decision,
                'acted_at' => $decision === 'pending' ? null : Carbon::parse('2026-12-14 09:00:00')->addMinutes($sequence),
                'acted_by' => $decision === 'pending' ? null : $sm->id,
            ]);
            if ($sequence === 14) {
                $memo->update(['current_workflow_step_id' => $step->id, 'status' => MemoStatus::CmcScrutiny->value]);
            }
        }

        $response = $this->actingAs($viewer)->get(route('sdm-memos.show', $memo));

        $response->assertOk()
            ->assertDontSee('data-timeline-state="waiting"', false)
            ->assertDontSee(WorkflowStepType::AmCmcToDgm->label())
            ->assertDontSee(WorkflowStepType::DgmApproval->label());
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $cycleHeadings = $xpath->query('//h4[normalize-space(.) = "Reassessment cycle 2"]');
        $this->assertCount(1, $cycleHeadings);
        $stageHeadings = $xpath->query('../following-sibling::ol/li//h5', $cycleHeadings->item(0));
        $this->assertSame([
            WorkflowStepType::CmcAssignment->label(),
            WorkflowStepType::CmcAssessment->label(),
        ], array_map(fn ($heading): string => trim($heading->textContent), iterator_to_array($stageHeadings)));
        $this->assertCount(1, $xpath->query('../following-sibling::ol/li[@data-timeline-state="current"]', $cycleHeadings->item(0)));
    }

    #[TestWith([UserRole::Administrator])]
    #[TestWith([UserRole::AssistantManager])]
    public function test_case_timeline_orders_reassessment_actions_by_date_and_time_across_rounds(UserRole $viewerRole): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 08:00:00'));
        [$memo, $sm] = $this->pendingMemo(2);
        $events = [
            [1, 1, WorkflowStepType::StationManager, 'forwarded', '2026-12-07 09:00:00', 'Original SM action'],
            [2, 1, WorkflowStepType::LineReview, 'returned', '2026-12-07 09:01:00', 'AM Line returns to SM'],
            [3, 1, WorkflowStepType::AmCmcToScrutiny, 'forwarded', '2026-12-07 09:05:00', 'CMC forwarding after reassessment'],
            [4, 1, WorkflowStepType::CmcAssessment, 'forwarded', '2026-12-08 08:00:00', 'Later CMC staff scrutiny'],
            [5, 2, WorkflowStepType::StationManager, 'forwarded', '2026-12-07 09:02:01', 'SM reassessment action'],
            [6, 2, WorkflowStepType::LineReview, 'forwarded', '2026-12-07 09:02:02', 'AM Line reassessment action'],
            [7, 2, WorkflowStepType::AmCmcToScrutiny, 'returned', '2026-12-07 09:04:00', 'CMC return action'],
            [8, 3, WorkflowStepType::LineReview, 'pending', null, 'Current pending review'],
            [9, 3, WorkflowStepType::CmcAssessment, 'pending', null, 'Future pending scrutiny'],
        ];
        foreach ($events as [$sequence, $round, $stage, $decision, $actedAt, $remarks]) {
            $step = $memo->workflowSteps()->updateOrCreate(['sequence' => $sequence], [
                'round' => $round, 'stage' => $stage->value, 'role' => $stage->role()->value,
                'assigned_to' => $sm->id, 'assigned_name' => $sm->name,
                'decision' => $decision, 'acted_at' => $actedAt, 'remarks' => $remarks,
            ]);
            if ($sequence === 8) {
                $memo->update(['current_workflow_step_id' => $step->id]);
            }
        }

        $response = $this->actingAs($this->user($viewerRole))->get(route('sdm-memos.show', $memo));

        $response->assertOk()->assertSeeInOrder([
            'Case timeline', 'SDM created', 'Original SM action', 'AM Line returns to SM',
            'SM reassessment action', 'AM Line reassessment action',
        ]);
        if ($viewerRole === UserRole::Administrator) {
            $response->assertSeeInOrder(['CMC return action', 'CMC forwarding after reassessment', 'Later CMC staff scrutiny', 'Current pending review'])
                ->assertDontSee('Future pending scrutiny');
        } else {
            $response->assertSee('CMC return action')
                ->assertViewHas('timelineSteps', fn ($steps): bool => $steps->pluck('sequence')->all() === [1, 2, 5, 6, 8])
                ->assertDontSee('CMC forwarding after reassessment')
                ->assertDontSee('Later CMC staff scrutiny')
                ->assertDontSee('Future pending scrutiny');
        }
    }

    public function test_am_line_cannot_see_cmc_returns_to_cmc_staff_or_their_remarks(): void
    {
        [$memo, , $am] = $this->pendingMemo(2);
        $memo->workflowSteps()->where('sequence', 2)->update([
            'decision' => 'forwarded', 'acted_by' => $am->id, 'acted_at' => now(),
        ]);
        $memo->workflowSteps()->where('sequence', 3)->update([
            'stage' => WorkflowStepType::AmCmcToDgm->value,
            'role' => UserRole::ManagerOperations->value,
            'decision' => 'returned', 'acted_at' => now(),
            'remarks' => 'Internal CMC return to staff.',
        ]);
        $staffReview = $memo->workflowSteps()->create([
            'sequence' => 4, 'round' => 2, 'stage' => WorkflowStepType::CmcAssessment->value,
            'role' => UserRole::CmcStaff->value, 'assigned_name' => 'CMC Staff', 'decision' => 'pending',
        ]);
        $memo->update(['current_workflow_step_id' => $staffReview->id]);

        $this->actingAs($am)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertDontSee('Internal CMC return to staff.')
            ->assertDontSee('data-timeline-state="returned"', false)
            ->assertDontSee('Reason for reversion:');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_timeline_records_each_sm_and_line_manager_handover_in_order(int $version): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));
        [$memo, $sm, $am] = $this->pendingMemo($version);
        $replacementSm = $this->user(UserRole::StationManager);
        $replacementSm->update(['name' => 'Replacement <SM>']);
        $replacementAm = $this->user(UserRole::AssistantManager);

        $this->travelTo(Carbon::parse('2026-12-11 09:05:00'));
        $this->actingAs($sm)->patch(route('sdm-memos.station-manager.update', $memo), [
            'station_manager_employee_number' => $replacementSm->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->travelTo(Carbon::parse('2026-12-11 09:10:00'));
        $this->actingAs($replacementSm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward', 'forward_to_employee_number' => $am->employee_number,
            'remarks' => 'Forwarded after SM handover',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->travelTo(Carbon::parse('2026-12-11 09:15:00'));
        $this->actingAs($am)->patch(route('sdm-memos.line-manager.update', $memo), [
            'line_manager_employee_number' => $replacementAm->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->travelTo(Carbon::parse('2026-12-11 09:20:00'));
        $this->actingAs($replacementAm)->patch(route('sdm-memos.line-manager.update', $memo), [
            'line_manager_employee_number' => $am->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($replacementSm)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSeeTextInOrder([
                $version === 2 ? 'Case timeline' : 'Approval history',
                'SDM handover', 'From '.$sm->name, $sm->employee_number,
                'To '.$replacementSm->name, $replacementSm->employee_number, '11-12-2026 09:05',
                'Forwarded after SM handover',
                'SDM handover', 'From '.$am->name, $am->employee_number,
                'To '.$replacementAm->name, $replacementAm->employee_number, '11-12-2026 09:15',
                'SDM handover', 'From '.$replacementAm->name,
                'To '.$am->name, '11-12-2026 09:20',
            ])
            ->assertDontSee('Replacement <SM>', false);

        $this->actingAs($memo->creator)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('11-12-2026 09:05')
            ->assertDontSee('11-12-2026 09:15')->assertDontSee('11-12-2026 09:20');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_same_second_handovers_follow_workflow_action_order(int $version): void
    {
        $this->freezeTime();
        [$memo, $sm, $am] = $this->pendingMemo($version);
        $replacementSm = $this->user(UserRole::StationManager);
        $replacementAm = $this->user(UserRole::AssistantManager);
        $this->actingAs($sm)->patch(route('sdm-memos.station-manager.update', $memo), [
            'station_manager_employee_number' => $replacementSm->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($replacementSm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward', 'forward_to_employee_number' => $am->employee_number,
            'remarks' => 'SM forwarded between handovers',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($am)->patch(route('sdm-memos.line-manager.update', $memo), [
            'line_manager_employee_number' => $replacementAm->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($replacementSm)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSeeTextInOrder([
                $version === 2 ? 'Case timeline' : 'Approval history',
                'SDM handover', 'From '.$sm->name, 'To '.$replacementSm->name,
                'SM forwarded between handovers',
                'SDM handover', 'From '.$am->name, 'To '.$replacementAm->name,
            ]);
    }

    /** @return array{ServiceDeficiencyMemo, User, User} */
    private function pendingMemo(int $version): array
    {
        $line = Line::query()->create(['code' => 'TIMELINE', 'name' => 'Timeline Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'TL-01', 'name' => 'Timeline Station', 'line_id' => $line->id, 'is_active' => true]);
        $creator = $this->user(UserRole::Station);
        $sm = $this->user(UserRole::StationManager);
        $am = $this->user(UserRole::AssistantManager);
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'SM-TIMELINE',
            'station_id' => $station->id,
            'station_name' => $station->name,
            'line_code' => $line->code,
            'line_name' => $line->name,
            'status' => $version === 2 ? MemoStatus::AwaitingStationManager->value : MemoStatus::Submitted->value,
            'workflow_version' => $version,
            'current_stage' => WorkflowStage::StationManager->value,
            'created_by' => $creator->id,
            'submitted_at' => now(),
        ]);
        foreach ([WorkflowStage::StationManager, WorkflowStage::LineManager, WorkflowStage::OperationsManager] as $index => $stage) {
            $assignee = $index === 0 ? $sm : $am;
            $attributes = [
                'role' => $version === 2 ? $stage->role()->value : $stage->value,
                'sequence' => $index + 1,
                'assigned_to' => $assignee->id,
                'assigned_name' => $assignee->name,
                'assigned_employee_number' => $assignee->employee_number,
                'decision' => 'pending',
            ];
            if ($version === 2) {
                $step = $memo->workflowSteps()->create([
                    ...$attributes,
                    'round' => 1,
                    'stage' => [WorkflowStepType::StationManager, WorkflowStepType::LineReview, WorkflowStepType::AmCmcToScrutiny][$index]->value,
                ]);
                if ($index === 0) {
                    $memo->update(['current_workflow_step_id' => $step->id]);
                }
            } else {
                $memo->approvals()->create($attributes);
            }
        }

        return [$memo, $sm, $am];
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create(['employee_number' => 'TL-'.(User::query()->count() + 1)]);
        $user->assignRole($role->value);

        return $user;
    }
}
