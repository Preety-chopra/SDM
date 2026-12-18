<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\MemoApproval;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CmcSdmSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(12, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public static function cmcRoles(): array
    {
        return [
            'staff' => [UserRole::CmcStaff],
            'SM' => [UserRole::CmcTeamLead],
            'manager' => [UserRole::ManagerOperations],
            'DGM' => [UserRole::DeputyGeneralManager],
        ];
    }

    #[DataProvider('cmcRoles')]
    public function test_cmc_dashboard_defaults_to_current_month_and_shows_all_cmc_sdms(UserRole $role): void
    {
        $user = $this->user($role);
        $this->memo('2026-12-01 00:00:00', SdmType::Ticketing);
        $this->memo('2026-11-30 23:59:59', SdmType::Cfs);

        $response = $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()->assertSee('Summary of SDM')->assertSee('Download XLSX')->assertSee('Print summary')
            ->assertSeeInOrder(['My assigned SDMs', 'name="date_from"', 'Total assigned', 'Returned or cancelled', 'Summary of SDM'], false)
            ->assertDontSee('Pending and processed SDMs by month and type')
            ->assertDontSee('x-ref="summaryChart"', false);
        $summary = $response->viewData('cmcSdmSummary');

        $this->assertSame(['2026-12'], $summary['months']);
        $this->assertCount(1, $summary['rows']);
        $this->assertSame('TVS', $summary['rows'][0]['type']);
        $this->assertSame(1, $summary['rows'][0]['pending']['station_manager']);
        $this->assertSame(1, $summary['rows'][0]['total']);
    }

    #[DataProvider('cmcRoles')]
    public function test_summary_filters_can_be_applied_and_cleared_without_resetting_other_dashboard_filters(UserRole $role): void
    {
        $otherFilters = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'service_type' => SdmType::Cfs->value, 'serial_number' => 'SDM-123'];
        $response = $this->actingAs($this->user($role))->get(route('dashboard', [
            ...$otherFilters,
            'summary_months' => ['2026-11'],
            'summary_types' => [SdmType::Ticketing->value],
            'page' => 2,
        ]))->assertOk()->assertSee('Apply filter')->assertSee('Clear filter');

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $clearLink = $xpath->evaluate('string(//section[@aria-labelledby="cmc-sdm-summary-heading"]//a[normalize-space(.)="Clear filter"]/@href)');

        $this->assertSame(route('dashboard', $otherFilters).'#cmc-sdm-summary-heading', $clearLink);

        $summary = $this->get($clearLink)->assertOk()->viewData('cmcSdmSummary');

        $this->assertSame(['2026-12'], $summary['months']);
        $this->assertSame(array_column(SdmType::cases(), 'value'), $summary['types']);
    }

    public function test_month_pairs_remain_independent_and_use_submission_dates_excluding_drafts_and_deleted_memos(): void
    {
        $this->memo('2025-11-30 23:59:59', SdmType::Ticketing);
        $this->memo('2026-12-31 23:59:59', SdmType::Cfs);
        $this->memo('2025-12-01 00:00:00', SdmType::WandW);
        $this->memo('2026-11-01 00:00:00', SdmType::Marshal);
        $this->memo(null, SdmType::BaggageHandling, MemoStatus::Draft);
        $this->memo('2026-12-02 12:00:00', SdmType::BaggageHandling, MemoStatus::Draft);
        $this->memo('2026-12-02 12:00:00', SdmType::Marshal)->delete();

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('dashboard', [
            'summary_months' => ['2026-12', '2025-11', '2026-12'],
            'date_from' => '2026-01-01', 'date_to' => '2026-01-02', 'service_type' => SdmType::Marshal->value,
        ]))->assertOk();
        $summary = $response->viewData('cmcSdmSummary');

        $this->assertSame(['2025-11', '2026-12'], $summary['months']);
        $this->assertSame(['TVS', 'CFA'], array_column($summary['rows'], 'type'));
        $this->assertSame(['Nov-25', 'Dec-26'], array_column($summary['rows'], 'month_label'));
        $this->assertSame(2, $summary['totals']['total']);
    }

    public function test_pending_counts_use_only_current_stage_and_processed_means_any_dgm_cmc_action_once(): void
    {
        foreach ([
            WorkflowStepType::StationManager, WorkflowStepType::LineReview,
            WorkflowStepType::AmCmcToScrutiny, WorkflowStepType::AmCmcToDgm,
            WorkflowStepType::CmcAssignment, WorkflowStepType::CmcVerification,
            WorkflowStepType::CmcAssessment, WorkflowStepType::DgmApproval,
        ] as $stage) {
            $memo = $this->memo('2026-12-04 12:00:00', SdmType::Ticketing);
            $this->step($memo, $stage);
            $this->step($memo, WorkflowStepType::DgmApproval, 'pending', current: false);
        }
        $processed = $this->memo('2026-12-03 12:00:00', SdmType::Ticketing);
        $this->step($processed, WorkflowStepType::DgmApproval, 'returned', current: false);
        $this->step($processed, WorkflowStepType::DgmApproval, 'approved', current: false);
        $this->step($processed, WorkflowStepType::CmcAssessment);
        $inspection = $this->memo('2026-12-05 12:00:00', SdmType::Ticketing);
        $this->step($inspection, WorkflowStepType::DgmCmcToReview, 'forwarded', current: false);
        $this->step($inspection, WorkflowStepType::AmCmcToScrutiny);
        $cancelled = $this->memo('2026-12-05 12:00:00', SdmType::Ticketing, MemoStatus::Cancelled);
        $this->step($cancelled, WorkflowStepType::DgmApproval, 'cancelled', current: false);

        $summary = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('dashboard'))
            ->assertOk()->viewData('cmcSdmSummary');

        $row = $summary['rows'][0];
        $this->assertSame([
            'station_controller' => 0, 'station_manager' => 1, 'line_manager' => 1,
            'cmc_manager' => 2, 'cmc_sm' => 2, 'cmc_staff' => 1, 'dgm_cmc' => 1,
        ], $row['pending']);
        $this->assertSame(3, $row['processed']);
        $this->assertSame(11, $row['total']);
    }

    public function test_legacy_approvals_and_pending_stages_are_supported_without_counting_skipped_steps(): void
    {
        foreach (WorkflowStage::cases() as $stage) {
            $memo = $this->memo('2026-12-04 12:00:00', SdmType::Cfs);
            $memo->update(['workflow_version' => 1, 'current_stage' => $stage->value]);
        }
        $acted = $this->memo('2026-12-04 12:00:00', SdmType::Cfs);
        $acted->update(['workflow_version' => 1, 'current_stage' => WorkflowStage::StationManager->value]);
        MemoApproval::query()->create([
            'memo_id' => $acted->id, 'role' => WorkflowStage::DeputyGeneralManager->value,
            'decision' => 'rejected', 'acted_at' => now(),
        ]);
        $skipped = $this->memo('2026-12-04 12:00:00', SdmType::Cfs);
        $this->step($skipped, WorkflowStepType::DgmApproval, 'skipped', current: false);
        $this->step($skipped, WorkflowStepType::LineReview);

        $summary = $this->actingAs($this->user(UserRole::CmcTeamLead))->get(route('dashboard'))
            ->assertOk()->viewData('cmcSdmSummary');

        $this->assertSame(1, $summary['totals']['processed']);
        $this->assertSame(6, $summary['totals']['total']);
        $this->assertSame(2, $summary['totals']['pending']['line_manager']);
    }

    public function test_cancellations_before_dgm_action_are_identified_and_aft_pending_is_not_lost(): void
    {
        $this->memo('2026-12-03 12:00:00', SdmType::Ticketing, MemoStatus::Cancelled);
        $aft = $this->memo('2026-12-03 12:00:00', SdmType::Ticketing, MemoStatus::DgmAftReview);
        $this->step($aft, WorkflowStepType::DgmAftReview);

        $summary = $this->actingAs($this->user(UserRole::ManagerOperations))->get(route('dashboard'))
            ->assertOk()->assertDontSee('Cancelled before Dy. HOD/CMC action')->viewData('cmcSdmSummary');

        $this->assertSame(1, $summary['totals']['excluded_cancelled']);
        $this->assertSame(1, $summary['totals']['pending']['dgm_aft']);
        $this->assertSame(1, $summary['totals']['total']);
    }

    public function test_empty_month_has_no_invented_sdm_types(): void
    {
        $summary = $this->actingAs($this->user(UserRole::DeputyGeneralManager))->get(route('dashboard'))
            ->assertOk()->assertSee('Dec-26')->assertSee('No SDMs for the selected types.')->viewData('cmcSdmSummary');

        $this->assertSame([], $summary['rows']);
        $this->assertSame(0, $summary['totals']['total']);
    }

    public function test_every_selected_month_is_visible_even_when_it_has_no_matching_sdms(): void
    {
        $this->memo('2026-12-03 12:00:00', SdmType::Ticketing);

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('dashboard', [
            'summary_months' => ['2025-11', '2026-12', '2027-01'],
        ]))->assertOk()->assertSeeInOrder(['Nov-25', 'Dec-26', 'Jan-27'])
            ->assertSee('No SDMs for the selected types.');

        $summary = $response->viewData('cmcSdmSummary');
        $this->assertSame(['2025-11', '2026-12', '2027-01'], array_column($summary['periods'], 'month'));
        $this->assertSame([0, 1, 0], array_map(fn (array $period): int => count($period['rows']), $summary['periods']));
        $this->assertSame(1, $summary['totals']['total']);
    }

    public function test_summary_type_selection_filters_rows_and_totals_and_is_preserved_in_report_links(): void
    {
        $this->memo('2026-11-03 12:00:00', SdmType::Ticketing);
        $this->memo('2026-12-03 12:00:00', SdmType::Cfs);
        $this->memo('2026-12-04 12:00:00', SdmType::WandW);

        $response = $this->actingAs($this->user(UserRole::CmcTeamLead))->get(route('dashboard', [
            'summary_months' => ['2026-11', '2026-12'],
            'summary_types' => [SdmType::Ticketing->value, SdmType::WandW->value],
            'service_type' => SdmType::Cfs->value,
        ]))->assertOk()->assertSee('Filter SDM types');
        $summary = $response->viewData('cmcSdmSummary');

        $this->assertSame(['TVS', 'W&W'], array_column($summary['rows'], 'type'));
        $this->assertSame(2, $summary['totals']['total']);
        $this->assertSame([SdmType::Ticketing->value, SdmType::WandW->value], $summary['types']);
        $response->assertSee(route('dashboard.sdm-summary.download', [
            'summary_months' => ['2026-11', '2026-12'], 'summary_types' => $summary['types'],
        ]));
    }

    public function test_print_and_xlsx_apply_type_filters_and_keep_empty_selected_months(): void
    {
        $this->memo('2026-11-03 12:00:00', SdmType::Ticketing);
        $this->memo('2026-11-04 12:00:00', SdmType::Cfs);
        $query = ['summary_months' => ['2026-11', '2026-12'], 'summary_types' => [SdmType::Ticketing->value]];
        $user = $this->user(UserRole::ManagerOperations);

        $this->actingAs($user)->get(route('dashboard.sdm-summary.print', $query))->assertOk()
            ->assertSee('Nov-26')->assertSee('Dec-26')->assertSee('TVS')->assertDontSee('CFA')
            ->assertSee('No SDMs for the selected types.');
        $response = $this->get(route('dashboard.sdm-summary.download', $query))->assertOk()->assertDownload('cmc-sdm-summary.xlsx');
        $file = tempnam(sys_get_temp_dir(), 'cmc-summary-');
        try {
            file_put_contents($file, $response->streamedContent());
            $book = IOFactory::load($file);
            $sheet = $book->getActiveSheet();
            $this->assertSame('TVS', $sheet->getCell('B6')->getValue());
            $this->assertSame('Dec-26', $sheet->getCell('A7')->getValue());
            $this->assertSame('No SDMs for the selected types.', $sheet->getCell('B7')->getValue());
            $this->assertSame(1, $sheet->getCell('K8')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->id, 'event' => 'cmc.sdm_summary.exported',
        ]);
        $this->assertSame([SdmType::Ticketing->value], AuditLog::query()->where('event', 'cmc.sdm_summary.exported')->sole()->after_values['types']);
    }

    public function test_empty_and_invalid_type_filters_are_rejected_instead_of_silently_selecting_all_types(): void
    {
        $this->actingAs($this->user(UserRole::CmcStaff));
        $this->get(route('dashboard', ['summary_types' => ['', 'invalid_type']]))
            ->assertRedirect()->assertSessionHasErrors('summary_types.0');
        $this->get(route('dashboard.sdm-summary.download', ['summary_types' => ['']]))
            ->assertRedirect()->assertSessionHasErrors(['summary_types' => 'Select at least one SDM type.']);
    }

    public static function invalidMonths(): array
    {
        return [
            'scalar' => ['2026-12', 'summary_months'],
            'empty' => [[], 'summary_months'],
            'invalid month' => [['2026-13'], 'summary_months.0'],
            'missing year' => [['12'], 'summary_months.0'],
            'full date' => [['2026-12-01'], 'summary_months.0'],
            'nested input' => [[['2026-12']], 'summary_months.0'],
        ];
    }

    #[DataProvider('invalidMonths')]
    public function test_invalid_month_selections_return_validation_errors(mixed $months, string $field): void
    {
        $this->actingAs($this->user(UserRole::CmcStaff))->call('GET', route('dashboard'), ['summary_months' => $months], server: ['HTTP_ACCEPT' => 'application/json'])
            ->assertRedirect()->assertSessionHasErrors($field);
    }

    public function test_export_and_print_require_authenticated_cmc_role(): void
    {
        foreach (['dashboard.sdm-summary.download', 'dashboard.sdm-summary.print'] as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        foreach ([UserRole::StationManager, UserRole::DgmAft] as $role) {
            $user = $this->user($role);
            $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertDontSee('Summary of SDM');
            foreach (['dashboard.sdm-summary.download', 'dashboard.sdm-summary.print'] as $route) {
                $this->get(route($route))->assertForbidden();
            }
        }
    }

    public function test_xlsx_and_print_include_the_selected_months_counts_and_audit_events(): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $this->memo('2026-11-10 12:00:00', SdmType::Ticketing);
        $this->memo('2026-12-10 12:00:00', SdmType::Cfs);
        $query = ['summary_months' => ['2026-11']];

        $response = $this->actingAs($user)->get(route('dashboard.sdm-summary.download', $query))
            ->assertOk()->assertDownload('cmc-sdm-summary.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tempnam(sys_get_temp_dir(), 'cmc-summary-');
        try {
            file_put_contents($file, $response->streamedContent());
            $book = IOFactory::load($file);
            $sheet = $book->getActiveSheet();
            $this->assertSame('SDM raised in month', $sheet->getCell('A4')->getValue());
            $this->assertSame('Pending', $sheet->getCell('C4')->getValue());
            $this->assertSame(['Nov-26', 'TVS', 0, 1, 0, 0, 0, 0, 0, 0, 1], $sheet->rangeToArray('A6:K6', formatData: false)[0]);
            $this->assertSame('landscape', $sheet->getPageSetup()->getOrientation());
            $this->assertSame(1, $sheet->getPageSetup()->getFitToWidth());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }

        $this->get(route('dashboard.sdm-summary.print', $query))->assertOk()
            ->assertSee('Summary of SDM')->assertSee('Nov-26')->assertSee('TVS')->assertDontSee('Dec-26')
            ->assertDontSee('Pending and processed SDMs by month and type')
            ->assertDontSee('x-ref="summaryChart"', false)
            ->assertSee('window.print()', false);
        foreach (['cmc.sdm_summary.exported', 'cmc.sdm_summary.printed'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['actor_id' => $user->id, 'event' => $event]);
        }
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function memo(?string $submittedAt, SdmType $type, MemoStatus $status = MemoStatus::AwaitingStationManager): ServiceDeficiencyMemo
    {
        return ServiceDeficiencyMemo::factory()->create([
            'service_type' => $type->value, 'status' => $status->value,
            'submitted_at' => $submittedAt, 'workflow_version' => 2,
        ]);
    }

    private function step(ServiceDeficiencyMemo $memo, WorkflowStepType $stage, string $decision = 'pending', bool $current = true): void
    {
        $step = MemoWorkflowStep::query()->create([
            'memo_id' => $memo->id, 'round' => 1, 'sequence' => $memo->workflowSteps()->count() + 1,
            'stage' => $stage->value, 'role' => $stage->role()->value, 'decision' => $decision, 'assigned_name' => 'Reviewer',
            'acted_at' => $decision === 'pending' ? null : now(),
        ]);
        if ($current) {
            $memo->update(['current_workflow_step_id' => $step->id]);
        }
    }
}
