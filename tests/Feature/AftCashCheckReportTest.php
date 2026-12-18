<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\AftCashCheckReport;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\OutsourcedStaff;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AftCashCheckReportTest extends TestCase
{
    use RefreshDatabase;

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function station(): Station
    {
        $line = Line::query()->create(['code' => '7', 'name' => 'Pink Line', 'is_active' => true]);

        return Station::query()->create(['code' => 'VNnR', 'name' => 'Vinobapuri', 'line_id' => $line->id, 'is_active' => true]);
    }

    private function row(Station $station, array $overrides = []): array
    {
        return [
            'check_date' => '2026-10-15', 'line_id' => $station->line_id, 'station_id' => $station->id, 'check_type' => 'SURP',
            'tom_number' => '81', 'check_time' => '17:01', 'operator_name' => 'SARTAJ AHAMAD',
            'employee_number' => '200165', 'employer' => 'DMRC', 'eos_number' => '3721',
            'cash_as_per_eos' => '500', 'actual_cash' => '500', 'hidden_amount' => '0',
            'cash_deposit_at_station' => '0',
            ...$overrides,
        ];
    }

    private function reviewers(): array
    {
        return [
            'dgm_aft' => $this->user(UserRole::DgmAft),
            'dgm' => $this->user(UserRole::DeputyGeneralManager),
            'am' => $this->user(UserRole::ManagerOperations),
            'sm' => $this->user(UserRole::CmcTeamLead),
            'staff' => $this->user(UserRole::CmcStaff),
        ];
    }

    private function submit(User $aft, Station $station): AftCashCheckReport
    {
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => 'submit', 'entries' => [$this->row($station)],
        ])->assertSessionHasNoErrors()->assertRedirect();

        return AftCashCheckReport::query()->sole();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_dgm_aft_dashboard_shows_submitted_cash_reports_without_sdms(): void
    {
        $aft = $this->user(UserRole::Aft);
        $reviewers = $this->reviewers();
        $report = $this->submit($aft, $this->station());
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => 'save', 'entries' => [['operator_name' => 'Unsubmitted operator']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($reviewers['dgm_aft'])->withSession(['pending_sdm_summary' => ['total' => 1, 'urgent' => 1]])
            ->get(route('dashboard'))
            ->assertOk()->assertSee('Dy. HOD/AFT Dashboard')->assertSee($report->report_number)
            ->assertSee('Pending with me')->assertSee('AFT cash checks')
            ->assertDontSee('Service Deficiency Memo (SDM)')
            ->assertDontSee('Current workflow status')
            ->assertDontSee('Pending SDMs awaiting your action')
            ->assertDontSee('Unsubmitted operator')
            ->assertViewHas('reports', fn ($reports) => $reports->getCollection()->modelKeys() === [$report->id]);

        $otherDgmAft = $this->user(UserRole::DgmAft);
        $this->actingAs($otherDgmAft)->get(route('dashboard'))
            ->assertOk()->assertDontSee($report->report_number);
        $this->get(route('aft-cash-check-reports.show', $report))->assertForbidden();
    }

    public function test_dgm_aft_cannot_view_sdms_or_fetch_sdm_chart_data(): void
    {
        $dgmAft = $this->user(UserRole::DgmAft);
        $memo = ServiceDeficiencyMemo::factory()->create();

        $this->actingAs($dgmAft)->get(route('sdm-memos.index'))->assertForbidden();
        $this->get(route('sdm-memos.show', $memo))->assertForbidden();
        $this->getJson(route('dashboard.chart-sdms'))->assertForbidden();
    }

    public function test_dgm_aft_login_does_not_show_the_pending_sdm_popup(): void
    {
        $user = $this->user(UserRole::DgmAft);

        $this->withSession(['pending_sdm_summary' => ['total' => 1, 'urgent' => 1]])
            ->post(route('login'), ['username' => $user->name, 'password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionMissing('pending_sdm_summary');

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login', 'actor_id' => $user->id]);
    }

    public function test_dgm_aft_can_check_and_forward_an_aft_cash_report_to_dgm_cmc(): void
    {
        $aft = $this->user(UserRole::Aft);
        $reviewers = $this->reviewers();
        $report = $this->submit($aft, $this->station());

        $this->actingAs($reviewers['dgm_aft'])->get(route('aft-cash-check-reports.show', $report))
            ->assertOk()->assertSee('SARTAJ AHAMAD')->assertSee('Forward to Dy. HOD/CMC')
            ->assertDontSee('Service Deficiency Memo (SDM)');
        $this->post(route('aft-cash-check-reports.workflow', $report), [
            'action' => 'forward', 'remarks' => 'Cash-check report checked.',
        ])->assertSessionHasNoErrors()->assertRedirect(route('aft-cash-check-reports.show', $report));

        $this->assertSame($reviewers['dgm']->id, $report->fresh()->currentStep->assigned_to);
        $this->assertSame(WorkflowStepType::DgmCmcToReview, $report->fresh()->currentStep->stage);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'aft_cash_check.workflow.forward', 'auditable_id' => $report->id,
            'actor_id' => $reviewers['dgm_aft']->id,
        ]);
        $this->get(route('dashboard'))->assertOk()->assertDontSee($report->report_number);
        $this->get(route('aft-cash-check-reports.index'))->assertOk()->assertSee($report->report_number);
        $this->actingAs($reviewers['dgm'])->get(route('aft-cash-check-reports.index', ['pending' => 1]))
            ->assertOk()->assertSee($report->report_number);
        $this->get(route('aft-cash-check-reports.show', $report))->assertOk()->assertSee('SARTAJ AHAMAD')->assertSeeText('L-7');
    }

    public function test_aft_can_open_the_digital_format_and_save_an_incomplete_multi_row_draft(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->actingAs($aft)->get(route('aft-cash-check-reports.create'))->assertOk()
            ->assertSee('AFT Cash Check Report')->assertSee('Cash as per EOS')
            ->assertDontSee('type="time"', false)
            ->assertDontSee('Previous history')->assertDontSee('name="entries[0][remarks]"', false)->assertSee('Add cash check');
        $this->post(route('aft-cash-check-reports.store'), [
            'action' => 'save', 'entries' => [['station_id' => $station->id, 'tom_number' => '81'], ['tom_number' => 'TVM']],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $report = AftCashCheckReport::query()->sole();
        $this->assertSame('draft', $report->status);
        $this->assertCount(2, $report->entries);
        $this->assertNull($report->submitted_at);
        $this->assertDatabaseCount('aft_cash_check_report_steps', 0);
        $this->get(route('aft-cash-check-reports.edit', $report))->assertOk()->assertSee('81');
        $this->assertDatabaseHas('audit_logs', ['event' => 'aft_cash_check.created', 'actor_id' => $aft->id, 'auditable_id' => $report->id]);
    }

    public function test_cash_check_date_picker_is_limited_to_today_when_creating_and_editing(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(0, 15));
        $aft = $this->user(UserRole::Aft);

        $this->actingAs($aft)->get(route('aft-cash-check-reports.create'))->assertOk()
            ->assertSee('type="date"', false)
            ->assertSee('max="2026-12-07"', false);
        $this->post(route('aft-cash-check-reports.store'), [
            'action' => 'save', 'entries' => [['check_date' => '2026-12-07']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->get(route('aft-cash-check-reports.edit', AftCashCheckReport::query()->sole()))->assertOk()
            ->assertSee('type="date"', false)
            ->assertSee('max="2026-12-07"', false);
    }

    public function test_aft_form_offers_optional_overcharge_and_remarks_with_a_character_counter(): void
    {
        $this->actingAs($this->user(UserRole::Aft))->get(route('aft-cash-check-reports.create'))
            ->assertOk()->assertSee('Overcharge amount')->assertSee('AFT remarks')
            ->assertSee('x-model="row.overcharge_amount"', false)
            ->assertSee('x-model="row.aft_remarks"', false)
            ->assertSee('maxlength="5000"', false)
            ->assertSee('Maximum 5,000 characters.')->assertSee('5,000 characters left');
    }

    public function test_aft_overcharge_and_remarks_are_saved_restored_updated_submitted_and_audited(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->reviewers();
        $remarks = "Cash checked.\n<script>alert('aft')</script>";
        $row = $this->row($station, ['overcharge_amount' => '125', 'aft_remarks' => $remarks]);

        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), ['action' => 'save', 'entries' => [$row]])
            ->assertSessionHasNoErrors()->assertRedirect();

        $report = AftCashCheckReport::query()->sole();
        $this->assertSame(125, $report->entries->sole()->overcharge_amount);
        $this->assertSame($remarks, $report->entries->sole()->aft_remarks);
        $this->assertNull($report->entries->sole()->remarks);
        $audit = AuditLog::query()->where('event', 'aft_cash_check.created')->sole();
        $this->assertSame(125, $audit->after_values['entries'][0]['overcharge_amount']);
        $this->assertSame($remarks, $audit->after_values['entries'][0]['aft_remarks']);
        $response = $this->get(route('aft-cash-check-reports.edit', $report))->assertOk();
        preg_match('/data-entries="([^"]*)"/', $response->getContent(), $matches);
        $entries = json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(125, $entries[0]['overcharge_amount']);
        $this->assertSame($remarks, $entries[0]['aft_remarks']);

        $row['overcharge_amount'] = '250';
        $row['aft_remarks'] = "Updated.\n".$remarks;
        $this->put(route('aft-cash-check-reports.update', $report), ['action' => 'save', 'entries' => [$row]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $audit = AuditLog::query()->where('event', 'aft_cash_check.updated')->sole();
        $this->assertSame(125, $audit->before_values['entries'][0]['overcharge_amount']);
        $this->assertSame(250, $audit->after_values['entries'][0]['overcharge_amount']);
        $this->assertSame($remarks, $audit->before_values['entries'][0]['aft_remarks']);
        $this->assertSame($row['aft_remarks'], $audit->after_values['entries'][0]['aft_remarks']);

        $this->post(route('aft-cash-check-reports.submit', $report), ['entries' => [$row]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(250, $report->fresh()->entries->sole()->overcharge_amount);
        $this->assertSame($row['aft_remarks'], $report->fresh()->entries->sole()->aft_remarks);
        $this->get(route('aft-cash-check-reports.show', $report))->assertOk()
            ->assertSee('Overcharge amount')->assertSee('AFT remarks')->assertSee('CMC remarks')
            ->assertSee('>250</td>', false)->assertSee(e($row['aft_remarks']), false)->assertDontSee($remarks, false);
        $audit = AuditLog::query()->where('event', 'aft_cash_check.submitted')->sole();
        $this->assertSame(250, $audit->after_values['entries'][0]['overcharge_amount']);
        $this->assertSame($row['aft_remarks'], $audit->after_values['entries'][0]['aft_remarks']);
    }

    #[TestWith(['save'])]
    #[TestWith(['submit'])]
    public function test_optional_aft_fields_accept_blank_zero_and_maximum_values(string $action): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->reviewers();
        $remarks = str_repeat('अ', 5000);
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => $action, 'entries' => [
                $this->row($station),
                $this->row($station, ['overcharge_amount' => '', 'aft_remarks' => '']),
                $this->row($station, ['overcharge_amount' => '0', 'aft_remarks' => null]),
                $this->row($station, ['overcharge_amount' => '999999999999', 'aft_remarks' => $remarks]),
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $entries = AftCashCheckReport::query()->sole()->entries;
        $this->assertSame([null, null, 0, 999999999999], $entries->pluck('overcharge_amount')->all());
        $this->assertSame([null, null, null, $remarks], $entries->pluck('aft_remarks')->all());
    }

    #[TestWith(['save', '1.5'])]
    #[TestWith(['submit', '1.5'])]
    #[TestWith(['save', '12.00'])]
    #[TestWith(['save', '-1'])]
    #[TestWith(['save', '1e3'])]
    #[TestWith(['save', '1000000000000'])]
    #[TestWith(['save', 'not cash'])]
    public function test_invalid_aft_overcharge_is_rejected_for_every_row(string $action, string $amount): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => $action, 'entries' => [$this->row($station), $this->row($station, ['overcharge_amount' => $amount])],
        ])->assertSessionHasErrors('entries.1.overcharge_amount');
        $this->assertDatabaseCount('aft_cash_check_reports', 0);
    }

    #[TestWith(['save'])]
    #[TestWith(['submit'])]
    public function test_aft_remarks_reject_more_than_5000_characters(string $action): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => $action, 'entries' => [$this->row($station, ['aft_remarks' => str_repeat('अ', 5001)])],
        ])->assertSessionHasErrors(['entries.0.aft_remarks' => 'AFT remarks must not exceed 5,000 characters.']);
        $this->assertDatabaseCount('aft_cash_check_reports', 0);
    }

    public function test_aft_remarks_reject_non_text_input(): void
    {
        $this->actingAs($this->user(UserRole::Aft))->post(route('aft-cash-check-reports.store'), [
            'action' => 'save', 'entries' => [['aft_remarks' => ['not text']]],
        ])->assertSessionHasErrors('entries.0.aft_remarks');
        $this->assertDatabaseCount('aft_cash_check_reports', 0);
    }

    #[TestWith(['save'])]
    #[TestWith(['submit'])]
    public function test_cash_check_dates_accept_today_and_the_past(string $action): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(0, 15));
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->reviewers();

        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => $action, 'entries' => [
                $this->row($station, ['check_date' => '2026-12-06']),
                $this->row($station, ['check_date' => '2026-12-07']),
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $report = AftCashCheckReport::query()->sole();
        $this->assertSame($action === 'save' ? 'draft' : 'submitted', $report->status);
        $this->assertSame(['2026-12-06', '2026-12-07'], $report->entries->map(fn ($entry) => $entry->check_date->toDateString())->all());
    }

    #[TestWith(['save', '2026-12-08'])]
    #[TestWith(['submit', '2026-12-08'])]
    #[TestWith(['save', '08-12-2026'])]
    #[TestWith(['submit', '08-12-2026'])]
    public function test_future_cash_check_dates_are_rejected_for_every_row(string $action, string $date): void
    {
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(0, 15));
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->reviewers();

        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => $action, 'entries' => [
                $this->row($station, ['check_date' => '2026-12-07']),
                $this->row($station, ['check_date' => $date]),
            ],
        ])->assertSessionHasErrors(['entries.1.check_date' => 'The check date must be today or earlier.']);

        $this->assertDatabaseCount('aft_cash_check_reports', 0);
        $this->assertDatabaseCount('aft_cash_check_entries', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'aft_cash_check.created']);
    }

    public function test_submission_snapshots_the_format_and_calculates_exact_cash_differences_on_the_server(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $reviewers = $this->reviewers();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => 'submit', 'entries' => [
                $this->row($station, ['cash_as_per_eos' => '1490', 'actual_cash' => '1486', 'difference_amount' => 999, 'cash_status' => 'OK', 'cash_deposit_at_station' => '999']),
                $this->row($station, ['cash_as_per_eos' => '6581', 'actual_cash' => '6585', 'cash_deposit_at_station' => '999']),
                $this->row($station),
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $report = AftCashCheckReport::query()->sole();
        $this->assertSame('submitted', $report->status);
        $this->assertSame($reviewers['dgm_aft']->id, $report->currentStep->assigned_to);
        $this->assertSame(WorkflowStepType::DgmAftReview, $report->currentStep->stage);
        $this->assertSame(['-4.00', '4.00', '0.00'], $report->entries->pluck('difference_amount')->all());
        $this->assertSame(['SHORT', 'EXCESS', 'OK'], $report->entries->pluck('cash_status')->all());
        $this->assertSame(['0.00', '4.00', '0.00'], $report->entries->pluck('cash_deposit_at_station')->all());
        $this->assertSame([1, 2, 3], $report->entries->pluck('sequence')->all());
        $this->assertSame('7', $report->entries->first()->line_code);
        $this->assertSame('VNnR', $report->entries->first()->station_code);
        $this->assertNull($report->entries->first()->penalty_amount);
        $this->assertNull($report->entries->first()->cumulative_negative_points);
        $this->assertNull($report->entries->first()->remarks);
        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->actingAs($reviewers['dgm_aft'])->get(route('aft-cash-check-reports.index', ['pending' => 1]))
            ->assertOk()->assertSee($report->report_number);
        $this->get(route('aft-cash-check-reports.show', $report))->assertOk()
            ->assertSee('SARTAJ AHAMAD')
            ->assertSee('dark:text-yellow-100">Short</td>', false)
            ->assertSee('dark:text-red-100">Excess</td>', false)
            ->assertSee('dark:text-emerald-100">OK</td>', false);
        $this->assertDatabaseHas('audit_logs', ['event' => 'aft_cash_check.submitted', 'auditable_id' => $report->id, 'actor_id' => $aft->id]);
    }

    public function test_submission_accepts_display_date_and_omitted_optional_fields_and_manual_operator(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->reviewers();
        $agency = Contractor::factory()->create(['name' => 'Active Agency']);
        $row = $this->row($station, ['check_date' => '15-10-2026', 'employee_number' => 'UNKNOWN-001', 'operator_name' => 'Manual Operator', 'employer' => $agency->name]);
        unset($row['check_time'], $row['eos_number'], $row['hidden_amount'], $row['cash_deposit_at_station']);

        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), ['action' => 'submit', 'entries' => [$row]])
            ->assertSessionHasNoErrors()->assertRedirect();

        $entry = AftCashCheckReport::query()->sole()->entries->sole();
        $this->assertSame('2026-10-15', $entry->check_date->toDateString());
        $this->assertSame('UNKNOWN-001', $entry->employee_number);
        $this->assertSame('Manual Operator', $entry->operator_name);
        $this->assertSame($agency->name, $entry->employer);
        $this->assertNull($entry->eos_number);
        $this->assertNull($entry->hidden_amount);
    }

    public function test_station_must_belong_to_selected_line_and_inactive_agencies_are_rejected(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $otherLine = Line::query()->create(['code' => '2', 'name' => 'Yellow', 'is_active' => true]);
        $agency = Contractor::factory()->create(['is_active' => false]);

        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => 'save', 'entries' => [$this->row($station, ['line_id' => $otherLine->id, 'employer' => $agency->name])],
        ])->assertSessionHasErrors(['entries.0.station_id', 'entries.0.employer']);

        $this->assertDatabaseCount('aft_cash_check_reports', 0);
    }

    public function test_line_only_draft_is_preserved_and_editor_offers_only_active_master_data(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $inactiveLine = Line::query()->create(['code' => '99', 'name' => 'Inactive', 'is_active' => false]);
        $agency = Contractor::factory()->create();
        Contractor::factory()->create(['is_active' => false]);

        $this->actingAs($aft)->get(route('aft-cash-check-reports.create'))->assertOk()
            ->assertViewHas('lines', fn ($lines) => $lines->modelKeys() === [$station->line_id])
            ->assertViewHas('contractors', fn ($contractors) => $contractors->modelKeys() === [$agency->id]);
        $this->post(route('aft-cash-check-reports.store'), ['action' => 'save', 'entries' => [['line_id' => $station->line_id]]])
            ->assertSessionHasNoErrors();

        $report = AftCashCheckReport::query()->sole();
        $this->assertSame('7', $report->entries->sole()->line_code);
        $this->get(route('aft-cash-check-reports.edit', $report))->assertOk();
        $this->post(route('aft-cash-check-reports.store'), ['action' => 'save', 'entries' => [['line_id' => $inactiveLine->id]]])
            ->assertSessionHasErrors('entries.0.line_id');
    }

    public function test_station_suggestions_omit_the_bracketed_line_number(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();

        $response = $this->actingAs($aft)->get(route('aft-cash-check-reports.create'))->assertOk();
        $options = $this->stationSuggestions($response->getContent());

        $this->assertSame('VNnR · Vinobapuri', $options[0]['label']);
        $this->assertSame($station->id, $options[0]['id']);
    }

    public function test_station_suggestions_follow_each_lines_numeric_sequence_with_unsequenced_stations_last(): void
    {
        $aft = $this->user(UserRole::Aft);
        $expected = [];
        foreach (['7', '2'] as $code) {
            $line = Line::query()->create(['code' => $code, 'name' => 'Line '.$code, 'is_active' => true]);
            $stations = [];
            foreach (['A Unsequenced' => null, 'B Tenth' => 10, 'C Second' => 2, 'D First' => 1] as $name => $sequence) {
                $stations[$name] = Station::query()->create([
                    'code' => $code.'-'.$name, 'name' => $name, 'line_id' => $line->id,
                    'sequence_no' => $sequence, 'is_active' => true,
                ]);
            }
            $expected[$line->id] = [$stations['D First']->id, $stations['C Second']->id, $stations['B Tenth']->id, $stations['A Unsequenced']->id];
        }

        $response = $this->actingAs($aft)->get(route('aft-cash-check-reports.create'))->assertOk();
        $options = collect($this->stationSuggestions($response->getContent()));

        foreach ($expected as $lineId => $stationIds) {
            $this->assertSame($stationIds, $options->where('line_id', $lineId)->pluck('id')->all());
        }
    }

    private function stationSuggestions(string $html): array
    {
        preg_match('/data-stations="([^"]*)"/', $html, $matches);

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_employee_suggestions_search_system_users_and_outsourced_staff_without_exposing_private_fields(): void
    {
        $aft = $this->user(UserRole::Aft);
        User::factory()->create(['employee_number' => 'EMP-001', 'name' => 'DMRC Operator']);
        $staff = OutsourcedStaff::factory()->create(['employee_id' => 'EMP-002', 'name' => 'Contract Operator']);
        OutsourcedStaff::factory()->create(['employee_id' => 'OTHER-001']);

        $this->actingAs($aft)->getJson(route('aft-cash-check-reports.operator-suggestions', ['term' => 'EMP-']))
            ->assertOk()->assertExactJson(['operators' => [
                ['employee_number' => 'EMP-001', 'operator_name' => 'DMRC Operator', 'employer' => 'DMRC'],
                ['employee_number' => 'EMP-002', 'operator_name' => 'Contract Operator', 'employer' => $staff->contractor->name],
            ]]);
        $this->getJson(route('aft-cash-check-reports.operator-suggestions', ['term' => '%']))->assertOk()->assertExactJson(['operators' => []]);
        $this->getJson(route('aft-cash-check-reports.operator-suggestions', ['term' => 'missing']))->assertOk()->assertExactJson(['operators' => []]);
        $this->getJson(route('aft-cash-check-reports.operator-suggestions', ['term' => str_repeat('x', 101)]))->assertUnprocessable();
        $this->actingAs($this->user(UserRole::Station))->getJson(route('aft-cash-check-reports.operator-suggestions', ['term' => 'EMP']))->assertForbidden();
        auth()->logout();
        $this->getJson(route('aft-cash-check-reports.operator-suggestions', ['term' => 'EMP']))->assertUnauthorized();
    }

    public function test_only_aft_can_create_and_only_the_owner_can_edit_a_draft(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), ['action' => 'save', 'entries' => [$this->row($station)]])
            ->assertSessionHasNoErrors();
        $report = AftCashCheckReport::query()->sole();
        $this->actingAs($this->user(UserRole::Aft))->get(route('aft-cash-check-reports.show', $report))->assertForbidden();
        $this->put(route('aft-cash-check-reports.update', $report), ['action' => 'save', 'entries' => []])->assertForbidden();
        foreach ([UserRole::Station, UserRole::StationManager, UserRole::DgmAft, UserRole::CmcStaff] as $role) {
            $this->actingAs($this->user($role))->get(route('aft-cash-check-reports.create'))->assertForbidden();
        }
        $this->actingAs($aft)->put(route('aft-cash-check-reports.update', $report), ['action' => 'save', 'entries' => [$this->row($station, ['operator_name' => 'Updated Operator'])]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Updated Operator', $report->fresh()->entries->sole()->operator_name);
        $this->assertDatabaseHas('audit_logs', ['event' => 'aft_cash_check.updated', 'actor_id' => $aft->id]);
    }

    #[TestWith(['actual_cash', '-1'])]
    #[TestWith(['actual_cash', '12.345'])]
    #[TestWith(['actual_cash', '12.50'])]
    #[TestWith(['cash_as_per_eos', '12.00'])]
    #[TestWith(['hidden_amount', '1.5'])]
    #[TestWith(['check_type', 'OTHER'])]
    #[TestWith(['employer', 'Unknown agency'])]
    #[TestWith(['line_id', ''])]
    #[TestWith(['cash_as_per_eos', 'not cash'])]
    #[TestWith(['check_time', '25:00'])]
    #[TestWith(['operator_name', ''])]
    #[TestWith(['employee_number', ''])]
    public function test_invalid_row_cannot_be_submitted(string $field, mixed $value): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => 'submit', 'entries' => [$this->row($station, [$field => $value])],
        ])->assertSessionHasErrors('entries.0.'.$field);
        $this->assertDatabaseCount('aft_cash_check_reports', 0);
    }

    public function test_submission_requires_an_enabled_unambiguous_review_chain_and_active_station_line(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), ['action' => 'submit', 'entries' => [$this->row($station)]])
            ->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('aft_cash_check_reports', 0);
        $this->reviewers();
        $station->metroLine->update(['is_active' => false]);
        $this->post(route('aft-cash-check-reports.store'), ['action' => 'submit', 'entries' => [$this->row($station)]])
            ->assertSessionHasErrors('entries.0.station_id');
    }

    public function test_submitted_report_is_locked_cannot_be_duplicated_or_actioned_out_of_turn(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $reviewers = $this->reviewers();
        $report = $this->submit($aft, $station);
        $this->actingAs($aft)->put(route('aft-cash-check-reports.update', $report), ['action' => 'save', 'entries' => [$this->row($station)]])->assertForbidden();
        $this->post(route('aft-cash-check-reports.submit', $report))->assertForbidden();
        $this->actingAs($reviewers['dgm'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward'])->assertForbidden();
        $this->actingAs($reviewers['dgm_aft'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'approve'])->assertSessionHasErrors('action');
        $this->assertDatabaseCount('aft_cash_check_reports', 1);
        $this->assertDatabaseCount('aft_cash_check_report_steps', 8);
    }

    #[TestWith(['remarks', 'Entered by AFT'])]
    #[TestWith(['cumulative_negative_points', 5])]
    #[TestWith(['penalty_amount', '100'])]
    public function test_aft_cannot_fill_cmc_review_fields(string $field, mixed $value): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => 'save', 'entries' => [$this->row($station, [$field => $value])],
        ])->assertSessionHasErrors('entries.0.'.$field);
        $this->assertDatabaseCount('aft_cash_check_reports', 0);
    }

    public function test_cash_report_follows_the_aft_review_chain_without_changing_sdm_workflows(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $users = $this->reviewers();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), [
            'action' => 'submit', 'entries' => [$this->row($station, [
                'overcharge_amount' => '125', 'aft_remarks' => 'Recorded by AFT.',
            ])],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $report = AftCashCheckReport::query()->sole();
        foreach (['dgm_aft', 'dgm', 'am'] as $role) {
            $this->actingAs($users[$role])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward'])->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->actingAs($users['sm'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'assign', 'cmc_staff_id' => $users['staff']->id])->assertSessionHasNoErrors()->assertRedirect();
        foreach (['staff', 'sm', 'am'] as $role) {
            $this->actingAs($users[$role])->post(route('aft-cash-check-reports.workflow', $report), [
                'action' => 'forward',
                ...($role === 'staff' ? ['reviews' => [[
                    'entry_id' => $report->entries->sole()->id, 'remarks' => 'Checked by CMC staff.',
                    'cumulative_negative_points' => 5, 'penalty_amount' => '100',
                ]]] : []),
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->actingAs($users['dgm'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'approve'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('approved', $report->fresh()->status);
        $this->assertNull($report->fresh()->current_step_id);
        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertSame('100.00', $report->fresh()->entries->sole()->penalty_amount);
        $this->assertSame('Checked by CMC staff.', $report->fresh()->entries->sole()->remarks);
        $this->assertSame('Recorded by AFT.', $report->fresh()->entries->sole()->aft_remarks);
        $this->assertSame(125, $report->fresh()->entries->sole()->overcharge_amount);
        $this->assertDatabaseHas('audit_logs', ['event' => 'aft_cash_check.workflow.approve', 'actor_id' => $users['dgm']->id]);
    }

    public function test_cmc_review_is_required_for_every_row_and_only_cmc_staff_can_enter_it(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $users = $this->reviewers();
        $report = $this->submit($aft, $station);
        $entry = $report->entries->sole();
        $review = ['entry_id' => $entry->id, 'remarks' => '<script>alert(1)</script>', 'cumulative_negative_points' => 2, 'penalty_amount' => '10'];
        $this->actingAs($users['dgm_aft'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward', 'reviews' => [$review]])
            ->assertSessionHasErrors('reviews');
        foreach (['dgm_aft', 'dgm', 'am'] as $role) {
            $this->actingAs($users[$role])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward'])->assertSessionHasNoErrors();
        }
        $this->actingAs($users['sm'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'assign', 'cmc_staff_id' => $users['dgm']->id])
            ->assertSessionHasErrors('cmc_staff_id');
        $this->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'assign', 'cmc_staff_id' => $users['staff']->id])->assertSessionHasNoErrors();
        $entry->update(['penalty_amount' => '1250.50']);
        $this->actingAs($users['staff'])->get(route('aft-cash-check-reports.show', $report))
            ->assertOk()
            ->assertSee('>1,251</td>', false)
            ->assertSee('name="reviews[0][penalty_amount]" value="1251" type="number" min="0" max="999999999999" step="1"', false)
            ->assertDontSee('1250.50')
            ->assertSee('500.00');
        $this->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward'])->assertSessionHasErrors('reviews');
        $this->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward', 'reviews' => [[...$review, 'entry_id' => 99999]]])->assertSessionHasErrors('reviews.0.entry_id');
        $this->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward', 'reviews' => [[...$review, 'penalty_amount' => '-1', 'cumulative_negative_points' => -1]]])
            ->assertSessionHasErrors(['reviews.0.penalty_amount', 'reviews.0.cumulative_negative_points']);
        $this->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward', 'reviews' => [[...$review, 'penalty_amount' => '10.20']]])
            ->assertSessionHasErrors(['reviews.0.penalty_amount' => 'Enter the penalty amount in whole rupees.']);
        $this->assertSame('1250.50', $entry->fresh()->penalty_amount);

        $this->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward', 'reviews' => [$review]])->assertSessionHasNoErrors();
        $this->actingAs($aft)->get(route('aft-cash-check-reports.show', $report))->assertOk()->assertSee(e($review['remarks']), false)->assertDontSee($review['remarks'], false);
        $this->assertDatabaseHas('audit_logs', ['event' => 'aft_cash_check.entry.reviewed', 'actor_id' => $users['staff']->id]);
    }

    public function test_a_pending_cash_check_reviewer_cannot_be_disabled_and_used_stations_cannot_be_deleted(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $users = $this->reviewers();
        $this->submit($aft, $station);
        $admin = $this->user(UserRole::Administrator);
        $this->actingAs($admin)->patch(route('users.status', $users['dgm_aft']), ['is_enabled' => false])->assertSessionHasErrors('user');
        $this->assertTrue($users['dgm_aft']->fresh()->is_enabled);
        $this->delete(route('stations.destroy', $station))->assertSessionHasErrors('station');
        $this->assertDatabaseHas('stations', ['id' => $station->id]);
    }

    public function test_new_cash_check_tables_can_be_rolled_back_and_recreated(): void
    {
        $migration = require database_path('migrations/2026_11_10_124214_create_aft_cash_check_report_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('aft_cash_check_reports'));
        $migration->up();
        $this->assertDatabaseCount('aft_cash_check_reports', 0);
        $this->assertDatabaseCount('aft_cash_check_entries', 0);
        $this->assertDatabaseCount('aft_cash_check_report_steps', 0);
    }

    public function test_aft_input_columns_can_be_rolled_back_and_recreated_without_removing_existing_entries(): void
    {
        $this->actingAs($this->user(UserRole::Aft))->post(route('aft-cash-check-reports.store'), [
            'action' => 'save', 'entries' => [['operator_name' => 'Existing operator']],
        ])->assertSessionHasNoErrors();
        $migration = require database_path('migrations/2026_12_09_152042_add_aft_input_fields_to_aft_cash_check_entries_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('aft_cash_check_entries', 'overcharge_amount'));
        $this->assertFalse(Schema::hasColumn('aft_cash_check_entries', 'aft_remarks'));
        $migration->up();

        $entry = AftCashCheckReport::query()->sole()->entries->sole();
        $this->assertSame('Existing operator', $entry->operator_name);
        $this->assertNull($entry->overcharge_amount);
        $this->assertNull($entry->aft_remarks);
    }

    public function test_saved_draft_can_be_completed_and_submitted_once(): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $this->reviewers();
        $this->actingAs($aft)->post(route('aft-cash-check-reports.store'), ['action' => 'save', 'entries' => [['tom_number' => 'TVM']]])->assertSessionHasNoErrors();
        $report = AftCashCheckReport::query()->sole();
        $number = $report->report_number;
        $this->post(route('aft-cash-check-reports.submit', $report), ['entries' => [$this->row($station)]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($number, $report->fresh()->report_number);
        $this->assertSame('submitted', $report->fresh()->status);
        $this->assertDatabaseCount('aft_cash_check_reports', 1);
        $this->assertDatabaseCount('aft_cash_check_entries', 1);
    }

    #[TestWith(['sm', 'return', 'cmc_assessment'])]
    #[TestWith(['am', 'return', 'cmc_verification'])]
    #[TestWith(['dgm', 'return', 'cmc_assessment'])]
    #[TestWith(['dgm', 'cancel', null])]
    public function test_review_returns_preserve_inspection_data_and_cancellation_is_audited(string $reviewer, string $action, ?string $expectedStage): void
    {
        $aft = $this->user(UserRole::Aft);
        $station = $this->station();
        $users = $this->reviewers();
        $report = $this->submit($aft, $station);
        foreach (['dgm_aft', 'dgm', 'am'] as $role) {
            $this->actingAs($users[$role])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward'])->assertSessionHasNoErrors();
        }
        $this->actingAs($users['sm'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'assign', 'cmc_staff_id' => $users['staff']->id])->assertSessionHasNoErrors();
        $this->actingAs($users['staff'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward', 'reviews' => [[
            'entry_id' => $report->entries->sole()->id, 'remarks' => 'Initial CMC review.', 'cumulative_negative_points' => 2, 'penalty_amount' => '10.00',
        ]]])->assertSessionHasNoErrors();
        if ($reviewer !== 'sm') {
            $this->actingAs($users['sm'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward'])->assertSessionHasNoErrors();
        }
        if ($reviewer === 'dgm') {
            $this->actingAs($users['am'])->post(route('aft-cash-check-reports.workflow', $report), ['action' => 'forward'])->assertSessionHasNoErrors();
        }
        $this->actingAs($users[$reviewer])->post(route('aft-cash-check-reports.workflow', $report), ['action' => $action])->assertSessionHasErrors('remarks');
        $this->post(route('aft-cash-check-reports.workflow', $report), ['action' => $action, 'remarks' => 'Check the supporting record again.'])->assertSessionHasNoErrors();
        $this->assertSame($expectedStage, $report->fresh()->currentStep?->stage->value);
        $this->assertSame('500.00', $report->fresh()->entries->sole()->actual_cash);
        $this->assertSame('Initial CMC review.', $report->fresh()->entries->sole()->remarks);
        $this->assertDatabaseHas('audit_logs', ['event' => 'aft_cash_check.workflow.'.$action, 'actor_id' => $users[$reviewer]->id]);
        if ($action === 'cancel') {
            $this->assertSame('cancelled', $report->fresh()->status);
        } else {
            $this->assertSame(2, $report->fresh()->currentStep->round);
        }
    }
}
