<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\PenaltyCalculationType;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\HistoricalSdm;
use App\Models\HistoricalSdmImport;
use App\Models\Line;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcStaffBulkVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $cmcSm;

    private User $cmcStaff;

    private Station $station;

    private ServiceContract $contract;

    private int $clauseId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->cmcSm = User::factory()->create();
        $this->cmcSm->assignRole(UserRole::CmcTeamLead->value);
        $this->cmcStaff = User::factory()->create();
        $this->cmcStaff->assignRole(UserRole::CmcStaff->value);
        $line = Line::query()->create(['code' => 'YL', 'name' => 'Yellow Line', 'is_active' => true]);
        $this->station = Station::query()->create([
            'code' => 'YL-01',
            'name' => 'Central Secretariat',
            'line_id' => $line->id,
            'is_active' => true,
        ]);
        $this->contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(),
            'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => SdmType::Cfs->value,
            'contract_number' => 'CFA/BULK-VERIFY',
            'title' => 'Bulk verification contract',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
        ]);
        $this->contract->seedPenaltyClauses();
        $this->clauseId = $this->contract->penaltyClauses()
            ->where('calculation_type', PenaltyCalculationType::Maximum->value)
            ->where('maximum_amount', '>=', 200)
            ->firstOrFail()->id;
    }

    public function test_cmc_staff_can_verify_selected_sdms_directly_from_the_pending_list(): void
    {
        $first = $this->pendingMemo('SDM-BULK-001');
        $second = $this->pendingMemo('SDM-BULK-002');
        $unselected = $this->pendingMemo('SDM-BULK-003');
        $this->existingAssessment($first);
        $this->existingAssessment($second, 200, 3, 'final_warning');
        $pendingUrl = route('sdm-memos.index', ['category' => 'pending']);

        $this->actingAs($this->cmcStaff)->get($pendingUrl)
            ->assertOk()
            ->assertSee('Verify and forward selected SDMs')
            ->assertSee('method="POST" action="'.route('sdm-memos.bulk-verify.store').'"', false)
            ->assertDontSee('Review selected SDMs')
            ->assertSee('Select '.$first->serial_number)
            ->assertSee('Select '.$second->serial_number);
        $this->get(route('sdm-memos.index', ['category' => 'pending_action']))
            ->assertOk()->assertSee('Verify and forward selected SDMs');

        $payload = ['memo_ids' => [$first->id, $second->id], 'category' => 'pending'];
        $this->post(route('sdm-memos.bulk-verify.store'), $payload)
            ->assertRedirect($pendingUrl)->assertSessionHasNoErrors()
            ->assertSessionHas('status', '2 SDMs verified and forwarded to CMC SM.');

        foreach ([$first, $second] as $memo) {
            $this->assertSame(WorkflowStepType::CmcVerification, $memo->fresh()->currentWorkflowStep->stage);
            $this->assertSame($this->cmcSm->id, $memo->fresh()->currentWorkflowStep->assigned_to);
            $this->assertSame($this->cmcStaff->id, $memo->auditLogs()->where('event', 'memo.workflow.forward')->sole()->actor_id);
            $this->assertSame($this->cmcStaff->id, $memo->auditLogs()->where('event', 'memo.assessment.created')->sole()->actor_id);
        }
        $this->assertSame('100.00', $first->latestAssessment()->sole()->proposed_total);
        $this->assertSame('200.00', $second->latestAssessment()->sole()->proposed_total);
        $this->assertSame('warning', $second->latestAssessment()->sole()->staff_action);
        $this->assertSame(WorkflowStepType::CmcAssessment, $unselected->fresh()->currentWorkflowStep->stage);

        $this->post(route('sdm-memos.bulk-verify.store'), $payload)->assertSessionHasErrors('memo_ids');
        $this->assertSame(2, $first->assessments()->count());
    }

    public function test_cmc_staff_can_verify_more_than_fifteen_selected_sdms(): void
    {
        $memos = collect();
        foreach (range(1, 16) as $number) {
            $memo = $this->pendingMemo('UNCAPPED-VERIFY-'.$number);
            $this->existingAssessment($memo);
            $memos->push($memo);
        }

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), [
            'category' => 'pending', 'memo_ids' => $memos->pluck('id')->all(),
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', '16 SDMs verified and forwarded to CMC SM.');

        foreach ($memos as $memo) {
            $this->assertSame(WorkflowStepType::CmcVerification, $memo->fresh()->currentWorkflowStep->stage);
            $this->assertSame($this->cmcStaff->id, $memo->auditLogs()->where('event', 'memo.workflow.forward')->sole()->actor_id);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cmc_submission_snapshots_history_and_preserves_it_through_all_review_levels(bool $bulk): void
    {
        $memo = $this->memoWithApprovedHistory(101, 2);
        $this->existingAssessment($memo);
        $this->actingAs($this->cmcStaff)->get(route('sdm-memos.show', $memo))->assertOk();
        // History received after opening the form must be included at submission.
        $import = HistoricalSdmImport::query()->create([
            'contractor_id' => $this->contract->contractor_id, 'source_file' => 'history.xlsx',
            'source_sha256' => str_repeat('a', 64), 'source_sheet' => 'SDMs', 'row_count' => 1, 'summary' => [],
        ]);
        $history = HistoricalSdm::query()->create([
            'import_id' => $import->id, 'contractor_id' => $this->contract->contractor_id,
            'source_row' => 1, 'employee_number' => 'EMP-1', 'incident_date' => '2026-09-01',
            'negative_points' => '2.50', 'recommended_action' => 'Final Warning 3', 'import_issues' => [],
        ]);
        $actors = [$this->cmcStaff, $this->cmcSm];
        foreach ([WorkflowStepType::AmCmcToDgm, WorkflowStepType::DgmApproval] as $index => $stage) {
            $actor = User::factory()->create();
            $actor->assignRole($stage->role()->value);
            $actors[] = $actor;
            $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => $index + 3, 'stage' => $stage,
                'role' => $stage->role()->value, 'assigned_to' => $actor->id,
                'assigned_name' => $actor->name, 'decision' => 'pending',
            ]);
        }

        if ($bulk) {
            $this->post(route('sdm-memos.bulk-verify.store'), ['memo_ids' => [$memo->id]])
                ->assertRedirect()->assertSessionHasNoErrors();
        } else {
            $this->post(route('sdm-memos.workflow.store', $memo), [
                'action' => 'forward',
                'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
                'proposed_total' => 100, 'negative_points' => 7, 'staff_action' => 'warning',
                'cumulative_negative_points' => 999, 'previous_final_warning_count' => 999,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $assessment = $memo->latestAssessment()->sole();
        $this->assertSame('103.50', $assessment->cumulative_negative_points);
        $this->assertSame(3, $assessment->previous_final_warning_count);
        $audit = $memo->auditLogs()->where('event', 'memo.assessment.created')->sole();
        $this->assertSame('103.50', $audit->after_values['cumulative_negative_points']);
        $this->assertSame(3, $audit->after_values['previous_final_warning_count']);
        $history->update(['negative_points' => 900, 'recommended_action' => 'Warning']);

        foreach ($actors as $index => $actor) {
            $response = $this->actingAs($actor)->get(route('sdm-memos.show', $memo))->assertOk();
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $article = '//article[.//p[normalize-space(.)="CMC Review 1"]]';
            foreach (['Cumulative Negative Points' => '103.5', 'Previous Final Warnings' => '3'] as $label => $expected) {
                $this->assertSame($expected, trim($xpath->evaluate('string('.$article.'//dt[normalize-space(.)="'.$label.'"]/following-sibling::dd[1])')));
            }
            $this->assertSame(0, $xpath->query($article.'//input | '.$article.'//select | '.$article.'//textarea')->length);
            if ($index === 0) {
                continue;
            }
            $this->post(route('sdm-memos.workflow.store', $memo), [
                'action' => $index === 3 ? 'approve' : 'forward', 'staff_action' => 'recall',
                'cumulative_negative_points' => 888, 'previous_final_warning_count' => 888,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertSame('103.50', $assessment->fresh()->cumulative_negative_points);
        $this->assertSame(3, $assessment->fresh()->previous_final_warning_count);
        $this->assertSame('approved', $assessment->fresh()->status);
    }

    #[TestWith(['EMP-NO-HISTORY', '0.00', 0])]
    #[TestWith([null, null, null])]
    public function test_cmc_snapshot_distinguishes_zero_history_from_missing_employee_identity(?string $employee, ?string $points, ?int $warnings): void
    {
        $this->travelTo('2026-12-18 09:00:00');
        $memo = $this->pendingMemo('SNAPSHOT-EMPTY');
        $memo->update(['contractor_id' => $this->contract->contractor_id, 'employee_number' => $employee]);

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => 7, 'staff_action' => 'warning',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $assessment = $memo->latestAssessment()->sole();
        $this->assertSame($points, $assessment->cumulative_negative_points);
        $this->assertSame($warnings, $assessment->previous_final_warning_count);
    }

    #[TestWith(['warning', 0])]
    #[TestWith(['final_warning', 1])]
    public function test_each_sdm_keeps_its_snapshot_while_new_sdms_show_new_dgm_approved_totals_for_all_cmc_roles(string $action, int $warnings): void
    {
        $this->travelTo('2026-12-18 09:00:00');
        $first = $this->pendingMemo('HISTORY-FIRST');
        $first->update(['contractor_id' => $this->contract->contractor_id, 'employee_number' => 'EMP-HISTORY']);
        $actors = $this->historyReviewers($first);
        $this->submitHistoryReview($first, 7, $action);
        $this->travelTo('2026-12-18 10:00:00');
        $second = $this->pendingMemo('HISTORY-SECOND');
        $second->update(['contractor_id' => $this->contract->contractor_id, 'employee_number' => 'EMP-HISTORY']);
        $this->historyReviewers($second, $actors);

        foreach ($actors as $actor) {
            $this->assertHistoryCards($first, $actor, '0', '0', true);
            $this->assertHistoryCards($second, $actor, '0', '0', false);
        }
        $this->approveHistoryReview($first, $actors);

        foreach ($actors as $actor) {
            $this->assertHistoryCards($first, $actor, '0', '0', true);
            $this->assertHistoryCards($second, $actor, '7', (string) $warnings, false);
        }
        $this->submitHistoryReview($second, 3, 'warning');
        $this->approveHistoryReview($second, $actors);
        $this->travelTo('2026-12-18 11:00:00');
        $third = $this->pendingMemo('HISTORY-THIRD');
        $third->update(['contractor_id' => $this->contract->contractor_id, 'employee_number' => 'EMP-HISTORY']);

        foreach ($actors as $actor) {
            $this->assertHistoryCards($first, $actor, '0', '0', true);
            $this->assertHistoryCards($second, $actor, '7', (string) $warnings, true);
            $this->assertHistoryCards($third, $actor, '10', (string) $warnings, false);
        }
        $this->assertSame('0.00', $first->latestAssessment()->sole()->cumulative_negative_points);
        $this->assertSame('7.00', $second->latestAssessment()->sole()->cumulative_negative_points);
        $this->assertSame($warnings, $second->latestAssessment()->sole()->previous_final_warning_count);
    }

    public function test_returning_and_resubmitting_the_same_sdm_retains_its_first_cmc_history_snapshot(): void
    {
        $memo = $this->memoWithApprovedHistory(101, 2);
        $actors = $this->historyReviewers($memo);
        $this->submitHistoryReview($memo, 7, 'warning');
        $original = $memo->latestAssessment()->sole();
        $prior = ServiceDeficiencyMemo::query()->where('serial_number', 'PRIOR-POINTS')->sole();
        $prior->assessments()->where('status', 'approved')->update(['negative_points' => 106, 'staff_action' => 'final_warning_3']);

        $this->actingAs($this->cmcSm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Recheck the proposed penalty.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->submitHistoryReview($memo, 8, 'warning');

        $latest = $memo->latestAssessment()->sole();
        $this->assertSame('101.00', $original->fresh()->cumulative_negative_points);
        $this->assertSame(2, $original->fresh()->previous_final_warning_count);
        $this->assertSame('101.00', $latest->cumulative_negative_points);
        $this->assertSame(2, $latest->previous_final_warning_count);
        $this->assertSame(8, $latest->negative_points);
        $this->assertSame('101.00', $memo->auditLogs()->where('event', 'memo.assessment.created')->reorder('id', 'desc')->first()->after_values['cumulative_negative_points']);
        foreach ($actors as $actor) {
            $this->assertHistoryCards($memo, $actor, '101', '2', true);
        }
    }

    private function historyReviewers(ServiceDeficiencyMemo $memo, ?array $actors = null): array
    {
        $actors ??= [$this->cmcStaff, $this->cmcSm];
        foreach ([WorkflowStepType::AmCmcToDgm, WorkflowStepType::DgmApproval] as $index => $stage) {
            if (! isset($actors[$index + 2])) {
                $actor = User::factory()->create();
                $actor->assignRole($stage->role()->value);
                $actors[] = $actor;
            }
            $actor = $actors[$index + 2];
            $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => $index + 3, 'stage' => $stage,
                'role' => $stage->role()->value, 'assigned_to' => $actor->id,
                'assigned_name' => $actor->name, 'decision' => 'pending',
            ]);
        }

        return $actors;
    }

    private function submitHistoryReview(ServiceDeficiencyMemo $memo, int $points, string $action): void
    {
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => $points, 'staff_action' => $action,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function approveHistoryReview(ServiceDeficiencyMemo $memo, array $actors): void
    {
        foreach (array_slice($actors, 1) as $index => $actor) {
            $this->actingAs($actor)->post(route('sdm-memos.workflow.store', $memo), [
                'action' => $index === 2 ? 'approve' : 'forward',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
    }

    private function assertHistoryCards(ServiceDeficiencyMemo $memo, User $viewer, string $points, string $warnings, bool $reviewed): void
    {
        $response = $this->actingAs($viewer)->get(route('sdm-memos.show', $memo))->assertOk();
        if ($reviewed) {
            $response->assertDontSee('aria-label="Employee history before this SDM"', false);
        }
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $history = '//dl[@aria-label="'.($reviewed ? 'Employee history at CMC submission' : 'Employee history before this SDM').'"]';
        foreach (['Cumulative Negative Points' => $points, 'Previous Final Warnings' => $warnings] as $label => $expected) {
            $values = $xpath->query($history.'//dt[normalize-space(.)="'.$label.'"]/following-sibling::dd[1]');
            $this->assertGreaterThan(0, $values->length, $label);
            foreach ($values as $value) {
                $this->assertSame($expected, trim($value->textContent), $viewer->name.' '.$label);
            }
        }
        $this->assertSame(0, $xpath->query($history.'//input | '.$history.'//select | '.$history.'//textarea')->length);
    }

    public function test_bulk_verification_rejects_other_assignees_and_unauthorised_users(): void
    {
        $own = $this->pendingMemo('SDM-BULK-OWN');
        $otherStaff = User::factory()->create();
        $otherStaff->assignRole(UserRole::CmcStaff->value);
        $other = $this->pendingMemo('SDM-BULK-OTHER', $otherStaff);
        $payload = ['memo_ids' => [$own->id, $other->id]];

        $this->actingAs($this->cmcSm)->post(route('sdm-memos.bulk-verify.store'), $payload)->assertForbidden();
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), $payload)
            ->assertSessionHasErrors('memo_ids');
        $this->assertSame(WorkflowStepType::CmcAssessment, $own->fresh()->currentWorkflowStep->stage);
        $this->assertDatabaseCount('memo_assessments', 0);
    }

    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::CmcTeamLead])]
    public function test_cmc_review_displays_the_actual_processor_after_forwarding(UserRole $role): void
    {
        $processor = $role === UserRole::CmcStaff ? $this->cmcStaff : $this->cmcSm;
        $processor->update(['name' => 'Vinod Yadav', 'employee_number' => '10096']);
        $memo = $this->pendingMemo('SDM-PROCESSOR', $processor);
        $this->existingAssessment($memo);
        $lineProcessor = User::factory()->create(['name' => 'Line Reviewer', 'employee_number' => '10098']);
        $memo->assessments()->update(['proposed_by' => $lineProcessor->id]);
        if ($role === UserRole::CmcTeamLead) {
            $memo->update(['cmc_staff_id' => null]);
            $memo->currentWorkflowStep->update(['role' => $role->value]);
        }

        $this->actingAs($processor)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => '100']],
            'proposed_total' => '100',
            'negative_points' => 1,
            'staff_action' => 'warning',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($processor->id, $memo->latestAssessment()->sole()->proposed_by);
        $response = $this->actingAs($this->cmcSm)->get(route('sdm-memos.show', $memo))->assertOk();
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $cmcReview = $xpath->query('//article[.//p[text()="CMC Review 1"]]')->item(0);
        $this->assertNotNull($cmcReview);
        $this->assertStringContainsString('Process by: Vinod Yadav(10096)', $cmcReview->textContent);
        $lineReview = $xpath->query('//article[.//p[text()="AM/Manager (Line) Review 1"]]')->item(0);
        $this->assertNotNull($lineReview);
        $this->assertStringContainsString('Process by: Line Reviewer(10098)', $lineReview->textContent);
    }

    #[TestWith([null, null, 'Process by: Unknown user'])]
    #[TestWith(['Vinod Yadav', null, 'Process by: Vinod Yadav'])]
    #[TestWith(['Vinod <script>alert(1)</script>', '0010096', 'Process by: Vinod <script>alert(1)</script>(0010096)'])]
    #[TestWith([null, null, 'Process by: Unknown user', WorkflowStepType::LineReview])]
    #[TestWith(['Line Reviewer', null, 'Process by: Line Reviewer', WorkflowStepType::LineReview])]
    #[TestWith(['Line <script>alert(1)</script>', '0010098', 'Process by: Line <script>alert(1)</script>(0010098)', WorkflowStepType::LineReview])]
    public function test_review_handles_missing_processor_details_and_escapes_names(?string $name, ?string $employeeNumber, string $expected, WorkflowStepType $stage = WorkflowStepType::CmcAssessment): void
    {
        $this->cmcStaff->update(['name' => $name ?? 'CMC Staff', 'employee_number' => $employeeNumber]);
        $memo = $this->pendingMemo('SDM-PROCESSOR-DETAILS');
        $this->existingAssessment($memo);
        $memo->assessments()->update([
            'source_stage' => $stage->value,
            'proposed_by' => $name === null ? null : $this->cmcStaff->id,
        ]);

        $this->actingAs($this->cmcSm)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee($expected)
            ->assertDontSee('Vinod <script>', false)
            ->assertDontSee('Line <script>', false)
            ->assertDontSee('Yadav()');
    }

    #[TestWith([WorkflowStepType::CmcAssessment, 'CMC'])]
    #[TestWith([WorkflowStepType::LineReview, 'AM/Manager (Line)'])]
    public function test_each_review_round_keeps_its_own_processor(WorkflowStepType $stage, string $reviewLabel): void
    {
        $this->cmcStaff->update(['name' => 'Vinod Yadav', 'employee_number' => '10096']);
        $this->cmcSm->update(['name' => 'CMC Manager', 'employee_number' => '10097']);
        $memo = $this->pendingMemo('SDM-PROCESSOR-ROUNDS');
        $this->existingAssessment($memo);
        $memo->assessments()->update([
            'source_stage' => $stage->value,
            'proposed_by' => $this->cmcStaff->id,
        ]);
        $memo->assessments()->create([
            'round' => 2, 'version' => 2, 'source_stage' => $stage->value,
            'proposed_by' => $this->cmcSm->id, 'proposed_total' => 100, 'status' => 'proposed',
        ]);

        $response = $this->actingAs($this->cmcSm)->get(route('sdm-memos.show', $memo))->assertOk();

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        foreach ([1 => 'Process by: Vinod Yadav(10096)', 2 => 'Process by: CMC Manager(10097)'] as $round => $expected) {
            $review = $xpath->query('//article[.//p[text()="'.$reviewLabel.' Review '.$round.'"]]')->item(0);
            $this->assertNotNull($review);
            $this->assertStringContainsString($expected, $review->textContent);
            $this->assertSame(1, substr_count($review->textContent, 'Process by:'));
        }
    }

    #[TestWith([1, 3, 5])]
    #[TestWith([4, 4, 9])]
    public function test_contract_assessment_numbers_each_review_type_consecutively_regardless_of_workflow_rounds(int $firstRound, int $secondRound, int $thirdRound): void
    {
        $memo = $this->pendingMemo('SDM-REVIEW-NUMBERS');
        $memo->assessments()->createMany([
            ['round' => $firstRound, 'version' => 1, 'source_stage' => WorkflowStepType::LineReview->value, 'proposed_total' => 100, 'status' => 'proposed'],
            ['round' => $firstRound, 'version' => 2, 'source_stage' => WorkflowStepType::CmcAssessment->value, 'proposed_total' => 100, 'status' => 'proposed'],
            ['round' => $secondRound, 'version' => 3, 'source_stage' => WorkflowStepType::LineReview->value, 'proposed_total' => 100, 'status' => 'proposed'],
            ['round' => $secondRound, 'version' => 4, 'source_stage' => WorkflowStepType::CmcAssessment->value, 'proposed_total' => 100, 'status' => 'proposed'],
            ['round' => $thirdRound, 'version' => 5, 'source_stage' => WorkflowStepType::LineReview->value, 'proposed_total' => 100, 'status' => 'proposed'],
            ['round' => $thirdRound, 'version' => 6, 'source_stage' => WorkflowStepType::CmcAssessment->value, 'proposed_total' => 100, 'status' => 'proposed'],
        ]);

        $response = $this->actingAs($this->cmcSm)->get(route('sdm-memos.show', $memo))->assertOk();

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $headings = $xpath->query('//article/div/p[1]');
        $this->assertSame([
            'AM/Manager (Line) Review 1',
            'CMC Review 1',
            'AM/Manager (Line) Review 2',
            'CMC Review 2',
            'AM/Manager (Line) Review 3',
            'CMC Review 3',
        ], array_map(fn ($heading) => trim($heading->textContent), iterator_to_array($headings)));
    }

    public function test_bulk_verification_rolls_back_the_batch_when_an_existing_proposal_is_invalid(): void
    {
        $first = $this->pendingMemo('SDM-BULK-ROLLBACK-1');
        $second = $this->pendingMemo('SDM-BULK-ROLLBACK-2');
        $this->existingAssessment($first);
        $this->existingAssessment($second, 100_000_000);

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), [
            'memo_ids' => [$first->id, $second->id],
        ])->assertSessionHasErrors('memo_ids');

        $this->assertSame(WorkflowStepType::CmcAssessment, $first->fresh()->currentWorkflowStep->stage);
        $this->assertDatabaseCount('memo_assessments', 2);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.workflow.forward', 'actor_id' => $this->cmcStaff->id]);
    }

    public function test_direct_verification_uses_catalogue_defaults_when_no_assessment_exists(): void
    {
        $memo = $this->pendingMemo('SDM-BULK-DEFAULTS');
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode]);
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), ['memo_ids' => [$memo->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(0, $memo->latestAssessment()->sole()->negative_points);
        $this->assertSame(WorkflowStepType::CmcVerification, $memo->fresh()->currentWorkflowStep->stage);
    }

    public function test_incomplete_proposals_report_an_error_on_the_pending_list(): void
    {
        $memo = $this->pendingMemo('SDM-BULK-INCOMPLETE');
        $pendingUrl = route('sdm-memos.index', ['category' => 'pending']);
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), ['memo_ids' => [$memo->id]])
            ->assertRedirect($pendingUrl)->assertSessionHasErrors('memo_ids');
        $this->assertSame(WorkflowStepType::CmcAssessment, $memo->fresh()->currentWorkflowStep->stage);
    }

    #[TestWith([0, 0, 'warning'])]
    #[TestWith([100, 0, 'warning'])]
    #[TestWith([100, 3, 'warning'])]
    #[TestWith([101, 0, 'final_warning_1'])]
    #[TestWith([101, 1, 'final_warning_2'])]
    #[TestWith([101, 2, 'final_warning_3'])]
    #[TestWith([101, 3, 'recall'])]
    #[TestWith([101, 4, 'recall'])]
    public function test_bulk_verification_calculates_staff_action_from_approved_history(int $points, int $warnings, string $expected): void
    {
        $memo = $this->memoWithApprovedHistory($points, $warnings);
        $this->existingAssessment($memo, points: 200, action: 'recall');

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), ['memo_ids' => [$memo->id]])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($expected, $memo->latestAssessment()->sole()->staff_action);
        $audit = $memo->auditLogs()->where('event', 'memo.assessment.created')->sole();
        $this->assertSame($expected, $audit->after_values['staff_action']);
    }

    #[TestWith(['warning', 'warning'])]
    #[TestWith(['final_warning', 'final_warning_2'])]
    #[TestWith(['recall', 'recall'])]
    public function test_single_verification_saves_and_audits_the_selected_staff_action(string $submittedAction, string $expectedAction): void
    {
        $memo = $this->memoWithApprovedHistory(101, 1);
        $this->existingAssessment($memo);

        $this->actingAs($this->cmcStaff);
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => 200, 'staff_action' => $submittedAction,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($expectedAction, $memo->latestAssessment()->sole()->staff_action);
        $audit = $memo->auditLogs()->where('event', 'memo.assessment.created')->sole();
        $this->assertSame($expectedAction, $audit->after_values['staff_action']);
        $this->assertSame($this->cmcStaff->id, $audit->actor_id);
        $this->assertSame(WorkflowStepType::CmcVerification, $memo->fresh()->currentWorkflowStep->stage);
    }

    #[TestWith([0, 0, 'final_warning_1'])]
    #[TestWith([101, 2, 'final_warning_3'])]
    #[TestWith([101, 3, 'final_warning_3'])]
    public function test_selecting_final_warning_preserves_numbered_history_even_when_overriding_the_suggestion(int $points, int $warnings, string $expectedAction): void
    {
        $memo = $this->memoWithApprovedHistory($points, $warnings);
        $this->existingAssessment($memo);

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => 1, 'staff_action' => 'final_warning',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($expectedAction, $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame($expectedAction, $memo->auditLogs()->where('event', 'memo.assessment.created')->sole()->after_values['staff_action']);
    }

    #[TestWith([0, 0, 'warning'])]
    #[TestWith([101, 1, 'final_warning'])]
    #[TestWith([101, 3, 'recall'])]
    public function test_pending_staff_action_dropdown_defaults_to_the_calculated_suggestion(int $points, int $warnings, string $expected): void
    {
        $memo = $this->memoWithApprovedHistory($points, $warnings);
        $this->existingAssessment($memo);

        $response = $this->actingAs($this->cmcStaff)->get(route('sdm-memos.show', $memo))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $options = $xpath->query('//select[@name="staff_action"]/option');
        $this->assertSame(['Warning', 'Final Warning', 'Recall'], array_map(
            fn (\DOMNode $option): string => trim($option->textContent), iterator_to_array($options),
        ));
        $this->assertSame($expected, $xpath->query('//select[@name="staff_action"]/option[@selected]')->item(0)?->getAttribute('value'));
        $response->assertSee('"name":"staff_action"');
    }

    #[TestWith(['dismissal'])]
    #[TestWith([null])]
    public function test_single_verification_rejects_invalid_or_missing_staff_action(?string $action): void
    {
        $memo = $this->pendingMemo('INVALID-ACTION');
        $this->existingAssessment($memo);

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => 1, 'staff_action' => $action,
        ])->assertSessionHasErrors('staff_action');

        $this->assertSame(1, $memo->assessments()->count());
        $this->assertSame(WorkflowStepType::CmcAssessment, $memo->fresh()->currentWorkflowStep->stage);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.assessment.created')->count());
    }

    public function test_staff_action_selection_is_retained_after_validation_fails(): void
    {
        $memo = $this->pendingMemo('RETRY-ACTION');
        $this->existingAssessment($memo);
        $url = route('sdm-memos.show', $memo);

        $this->actingAs($this->cmcStaff)->from($url)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => -1, 'negative_points' => 1, 'staff_action' => 'recall',
        ])->assertRedirect($url)->assertSessionHasErrors('proposed_total');

        $response = $this->get($url)->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame('recall', $xpath->query('//select[@name="staff_action"]/option[@selected]')->item(0)?->getAttribute('value'));
    }

    public function test_other_cmc_staff_cannot_change_the_action_on_an_unassigned_sdm(): void
    {
        $memo = $this->pendingMemo('OTHER-STAFF');
        $this->existingAssessment($memo);
        $otherStaff = User::factory()->create();
        $otherStaff->assignRole(UserRole::CmcStaff->value);

        $this->actingAs($otherStaff)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee('name="staff_action"', false);
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => 1, 'staff_action' => 'recall',
        ])->assertForbidden();

        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.assessment.created')->count());
    }

    public function test_staff_action_cannot_be_changed_after_forwarding(): void
    {
        $memo = $this->pendingMemo('ALREADY-FORWARDED');
        $this->existingAssessment($memo);
        $data = [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $this->clauseId, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => 1, 'staff_action' => 'warning',
        ];
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.workflow.store', $memo), $data)
            ->assertSessionHasNoErrors();

        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertDontSee('name="staff_action"', false);
        $this->post(route('sdm-memos.workflow.store', $memo), [...$data, 'staff_action' => 'recall'])->assertForbidden();

        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(1, $memo->auditLogs()->where('event', 'memo.assessment.created')->count());
    }

    public function test_approved_final_warning_three_leads_to_recall_with_incomplete_earlier_history(): void
    {
        $memo = $this->memoWithApprovedHistory(101, 0);
        $prior = ServiceDeficiencyMemo::query()->where('serial_number', 'PRIOR-POINTS')->sole();
        $prior->assessments()->where('status', 'approved')->update(['staff_action' => 'final_warning_3']);
        $this->existingAssessment($memo);

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), ['memo_ids' => [$memo->id]])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('recall', $memo->latestAssessment()->sole()->staff_action);
    }

    private function memoWithApprovedHistory(int $points, int $warnings): ServiceDeficiencyMemo
    {
        $this->travelTo('2026-10-15 09:00:00');
        $prior = $this->pendingMemo('PRIOR-POINTS');
        $prior->update([
            'contractor_id' => $this->contract->contractor_id, 'employee_number' => 'EMP-1',
            'submitted_at' => '2026-10-01 09:00:00',
        ]);
        $this->existingAssessment($prior, points: $points);
        $prior->assessments()->update(['status' => 'approved']);
        // Pending revisions do not replace the last approved points or add warnings.
        $prior->assessments()->create([
            'round' => 1, 'version' => 2, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $this->cmcStaff->id, 'proposed_total' => 100,
            'negative_points' => 500, 'staff_action' => 'final_warning_3', 'status' => 'proposed',
        ]);
        for ($number = 1; $number <= $warnings; $number++) {
            $warning = $this->pendingMemo('PRIOR-WARNING-'.$number);
            $warning->update([
                'contractor_id' => $this->contract->contractor_id, 'employee_number' => 'EMP-1',
                'submitted_at' => '2026-10-02 09:00:00',
            ]);
            $this->existingAssessment($warning, points: 0, action: $number <= 3 ? 'final_warning_'.$number : 'final_warning');
            $warning->assessments()->update(['status' => 'approved']);
        }
        $memo = $this->pendingMemo('CURRENT');
        $memo->update(['contractor_id' => $this->contract->contractor_id, 'employee_number' => 'EMP-1']);

        return $memo;
    }

    private function existingAssessment(ServiceDeficiencyMemo $memo, int $amount = 100, int $points = 1, string $action = 'warning'): void
    {
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::LineReview->value,
            'proposed_by' => $this->cmcSm->id, 'proposed_total' => $amount, 'negative_points' => $points,
            'staff_action' => $action, 'status' => 'proposed',
        ])->items()->create([
            'contract_penalty_clause_id' => $this->clauseId, 'clause_serial_number' => 1,
            'clause_description' => 'Existing proposal', 'calculation_type' => PenaltyCalculationType::Maximum->value,
            'proposed_amount' => $amount,
        ]);
    }

    private function pendingMemo(string $serial, ?User $assignee = null): ServiceDeficiencyMemo
    {
        $assignee ??= $this->cmcStaff;
        $memo = ServiceDeficiencyMemo::query()->create([
            'serial_number' => $serial,
            'service_type' => SdmType::Cfs->value,
            'station_id' => $this->station->id,
            'station_name' => $this->station->name,
            'line_code' => 'YL',
            'line_name' => 'Yellow Line',
            'incident_date' => '2026-10-01',
            'service_contract_id' => $this->contract->id,
            'created_by' => $this->cmcSm->id,
            'status' => MemoStatus::CmcScrutiny,
            'workflow_version' => 2,
            'cmc_staff_id' => $assignee->id,
            'submitted_at' => now(),
        ]);
        $assessment = $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
            'decision' => 'pending', 'assignment_source' => 'workflow',
        ]);
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 2, 'stage' => WorkflowStepType::CmcVerification,
            'role' => UserRole::CmcTeamLead->value, 'assigned_to' => $this->cmcSm->id, 'assigned_name' => $this->cmcSm->name,
            'decision' => 'pending', 'assignment_source' => 'workflow',
        ]);
        $memo->update(['current_workflow_step_id' => $assessment->id]);

        return $memo;
    }
}
