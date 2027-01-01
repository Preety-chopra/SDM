<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\HistoricalSdm;
use App\Models\HistoricalSdmImport;
use App\Models\Line;
use App\Models\OutsourcedStaff;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public static function roles(): array
    {
        return array_map(fn (UserRole $role): array => [$role, in_array($role, [
            UserRole::ManagerOperations, UserRole::CmcTeamLead,
            UserRole::CmcStaff, UserRole::DeputyGeneralManager,
        ], true)], UserRole::cases());
    }

    #[DataProvider('roles')]
    public function test_only_the_four_cmc_roles_can_access_employee_history(UserRole $role, bool $allowed): void
    {
        $viewer = $this->user($role);

        $this->assertSame($allowed, $viewer->can('viewEmployeeHistory', ServiceDeficiencyMemo::class));
    }

    public function test_history_requires_authentication_and_rejects_other_roles_at_both_urls(): void
    {
        $memo = $this->memo();
        $this->get('/employee-history')->assertRedirect(route('login'));
        $this->get('/sdm-memos/'.$memo->id.'/employee-history')->assertRedirect(route('login'));

        $this->actingAs($this->user(UserRole::Administrator));
        $this->get('/employee-history')->assertForbidden();
        $this->get('/sdm-memos/'.$memo->id.'/employee-history')->assertForbidden();
    }

    public function test_disabled_cmc_members_cannot_access_history(): void
    {
        $viewer = $this->user(UserRole::CmcStaff);
        $viewer->update(['is_enabled' => false]);

        $this->assertFalse($viewer->can('viewEmployeeHistory', ServiceDeficiencyMemo::class));
        $this->actingAs($viewer)->get('/employee-history')->assertRedirect(route('login'));
    }

    public static function cmcRoles(): array
    {
        return [
            'SM CMC' => [UserRole::CmcTeamLead],
            'AM CMC' => [UserRole::ManagerOperations],
            'CMC Staff' => [UserRole::CmcStaff],
            'Dy. HOD/CMC' => [UserRole::DeputyGeneralManager],
        ];
    }

    #[DataProvider('cmcRoles')]
    public function test_cmc_members_get_history_links_on_the_sdm_view_and_navigation(UserRole $role): void
    {
        $memo = $this->memo();

        $this->actingAs($this->user($role))
            ->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('View employee history')
            ->assertSee(route('sdm-memos.employee-history', $memo), false)
            ->assertSee(route('employee-history.index'), false);
    }

    public function test_line_managers_do_not_get_employee_history_links(): void
    {
        $memo = $this->memo();

        $this->actingAs($this->user(UserRole::AssistantManager))
            ->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee('View employee history')
            ->assertDontSee('Previous approved cases for this staff member')
            ->assertDontSee('Cumulative Negative Points')
            ->assertDontSee('Previous Final Warnings')
            ->assertDontSee('href="'.route('employee-history.index').'"', false);
    }

    public function test_history_line_columns_prefix_numeric_codes_for_live_and_imported_memos(): void
    {
        $contractor = Contractor::factory()->create();
        $this->memo(['contractor_id' => $contractor->id, 'serial_number' => 'LIVE-LINE', 'line_code' => '2']);
        $this->historical($contractor, ['memo_number' => 'IMPORTED-LINE', 'source_line' => '6N']);

        $this->actingAs($this->user(UserRole::CmcTeamLead))->get('/employee-history?'.http_build_query([
            'contractor_id' => $contractor->id, 'employee_number' => '009001',
        ]))->assertOk()->assertViewHas('report', fn ($report): bool => $report->rows->pluck('line')->all() === ['L-6N', 'L-2']);
    }

    #[DataProvider('cmcRoles')]
    public function test_search_shows_live_and_imported_records_for_the_exact_employee_and_contractor(UserRole $role): void
    {
        $contractor = Contractor::factory()->create();
        $this->memo(['contractor_id' => $contractor->id, 'serial_number' => 'OLDER-SDM', 'incident_date' => '2026-02-01', 'incident_time' => '14:35:00']);
        $this->memo(['contractor_id' => $contractor->id, 'serial_number' => 'NEWER-SDM', 'incident_date' => '2026-03-01', 'status' => MemoStatus::Cancelled]);
        $this->memo(['contractor_id' => $contractor->id, 'serial_number' => 'PRIVATE-DRAFT', 'status' => MemoStatus::Draft]);
        $this->memo(['serial_number' => 'OTHER-CONTRACTOR']);
        $this->memo(['contractor_id' => $contractor->id, 'serial_number' => 'OTHER-EMPLOYEE', 'employee_number' => '9001']);
        $this->historical($contractor, ['memo_number' => 'IMPORTED-SDM', 'discrepancies' => '<script>history()</script>', 'aadhaar_number' => '123456789012']);
        $this->historical(Contractor::factory()->create(), ['memo_number' => 'UNRELATED-IMPORT']);
        $this->historical($contractor, ['memo_number' => 'OTHER-IMPORTED-EMPLOYEE', 'employee_number' => '9001']);

        $this->actingAs($this->user($role))->get('/employee-history?'.http_build_query([
            'contractor_id' => $contractor->id, 'employee_number' => '009001',
        ]))->assertOk()->assertViewHas('report', fn ($report) => $report->rows->pluck('memo')->all() === ['IMPORTED-SDM', 'OLDER-SDM', 'NEWER-SDM'])->assertSee('Cancelled')
            ->assertSee('<script>history()</script>')->assertDontSee('<script>history()</script>', false)
            ->assertSee('01-Feb-26 14:35')
            ->assertSee('123456789012')->assertDontSee('XXXX XXXX 9012')->assertDontSee('PRIVATE-DRAFT')
            ->assertDontSee('OTHER-CONTRACTOR')->assertDontSee('OTHER-EMPLOYEE')
            ->assertDontSee('UNRELATED-IMPORT')->assertDontSee('OTHER-IMPORTED-EMPLOYEE');
    }

    public function test_working_record_uses_the_reference_heading_columns_and_running_awarded_points(): void
    {
        $agency = Contractor::factory()->create(['name' => 'M/s Transit Services', 'is_active' => false]);
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '009001', 'name' => 'Ravi Singh', 'aadhaar_number' => '012345678901']);
        $this->contract($agency, 'DMRC/TVS-01/2024');
        $this->contract($agency, 'PRIVATE-DRAFT', 'draft');
        $this->contract(Contractor::factory()->create(), 'OTHER-AGENCY');
        $this->historical($agency, [
            'memo_number' => '00047', 'source_line' => '2S', 'source_station' => 'HCC',
            'employee_name' => 'Ravi Singh', 'discrepancies' => 'Left post early', 'aadhaar_number' => '012345678901',
            'contractor_penalty' => '200', 'negative_points' => '2.50',
        ]);
        $memo = $this->memo(['contractor_id' => $agency->id, 'serial_number' => 'MEMO-2', 'staff_name' => 'Ravi Singh']);
        $attributes = ['round' => 1, 'source_stage' => 'cmc_assessment', 'proposed_by' => $memo->created_by, 'staff_action' => 'warning'];
        $memo->assessments()->create([...$attributes, 'version' => 1, 'negative_points' => 3, 'status' => 'approved', 'proposed_total' => 300]);
        $memo->assessments()->create([...$attributes, 'version' => 2, 'negative_points' => 9, 'status' => 'proposed', 'proposed_total' => 900]);
        $this->historical($agency, ['memo_number' => 'UNDATED', 'incident_date' => null, 'source_date' => 'May 2026', 'negative_points' => 0]);

        $filters = ['contractor_id' => $agency->id, 'employee_number' => '009001'];
        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', $filters))
            ->assertOk()->assertSee('Previous working record')->assertSee('Ravi Singh')->assertSee('009001')
            ->assertSee('Outsourced staff Name:')->assertSee('Outsourced staff Emp. No:')->assertSee('Aadhaar:')
            ->assertSee('Contractor Name:')->assertSee('M/s Transit Services')->assertSee('Contract no:')->assertSee('DMRC/TVS-01/2024')
            ->assertDontSee('PRIVATE-DRAFT')->assertDontSee('OTHER-AGENCY')
            ->assertSee(route('employee-history.download', $filters))->assertSee('Download Excel')
            ->assertSeeInOrder(['Download Excel', 'Print'])->assertSee(route('employee-history.print', $filters))
            ->assertDontSee('Download Word')
            ->assertDontSee(route('employee-history.assessments', $filters))->assertDontSee('Assessment details')
            ->assertSee('012345678901')->assertDontSee('XXXX XXXX 8901');
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $cells = fn (string $query) => array_map(fn ($cell) => trim($cell->nodeName === 'th' ? $xpath->evaluate('string(.//button[@popovertarget]/span[1] | ./text()[normalize-space()])', $cell) : $cell->textContent), iterator_to_array($xpath->query($query)));

        $this->assertSame(['Sr.No.', 'SDM serial number', 'Incident Date', 'Line', 'Station', 'Discrepancies', 'Proposed Action on outsourced Staff', 'Proposed Penalty Amount on Contractor', 'Proposed Negative Points on Outsourced staff', 'Cumulative Negative Points on staff'], $cells('//table/thead/tr[last()]/th'));
        $this->assertSame(['1', '00047', '01-Jan-25', 'L-2S', 'HCC', 'Left post early', 'Warning', '200', '2.5', '2.5'], $cells('//table/tbody/tr[1]/td'));
        $this->assertSame(['Warning', '300', '3', '5.5'], array_slice($cells('//table/tbody/tr[2]/td'), 6));
        $this->assertSame(['3', 'UNDATED', 'May 2026'], array_slice($cells('//table/tbody/tr[3]/td'), 0, 3));
        $this->assertSame('5.5', $cells('//table/tbody/tr[3]/td[last()]')[0]);
    }

    public static function proposedPoints(): array
    {
        return ['positive proposal' => [7], 'zero proposal' => [0]];
    }

    #[DataProvider('proposedPoints')]
    public function test_pending_sdms_show_proposed_points_in_yellow_without_increasing_awarded_totals(int $points): void
    {
        $agency = Contractor::factory()->create();
        $this->historical($agency, ['negative_points' => 2]);
        $memo = $this->memo(['contractor_id' => $agency->id, 'status' => MemoStatus::CmcScrutiny, 'serial_number' => 'PENDING']);
        $memo->deficiencies()->create(['type' => DeficiencyType::Overcharging]);
        $memo->assessments()->create(['round' => 1, 'version' => 1, 'source_stage' => 'cmc_assessment',
            'proposed_by' => $memo->created_by, 'negative_points' => 3, 'staff_action' => 'warning', 'status' => 'proposed']);
        $memo->assessments()->create(['round' => 1, 'version' => 2, 'source_stage' => 'cmc_assessment',
            'proposed_by' => $memo->created_by, 'negative_points' => $points, 'staff_action' => 'recall', 'status' => 'proposed']);
        $this->memo(['contractor_id' => $agency->id, 'status' => MemoStatus::Cancelled, 'serial_number' => 'CANCELLED']);
        $this->memo(['contractor_id' => $agency->id, 'status' => MemoStatus::Draft, 'serial_number' => 'PRIVATE-DRAFT']);
        $filters = ['contractor_id' => $agency->id, 'employee_number' => '009001'];

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', $filters))
            ->assertOk()->assertSee('Under Process/scrutiny')->assertDontSee('PRIVATE-DRAFT');

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $pending = $xpath->query('//table/tbody/tr[td[2]="PENDING"]')->item(0);
        $this->assertStringContainsString('bg-yellow-100', $pending->getAttribute('class'));
        $this->assertSame('Under Process/scrutiny', trim($xpath->evaluate('string(td[7])', $pending)));
        $this->assertSame((string) $points, trim($xpath->evaluate('string(td[9])', $pending)));
        $this->assertSame('2', trim($xpath->evaluate('string(td[10])', $pending)));
        $this->assertSame(1, $xpath->query('//table/tbody/tr[contains(@class,"bg-yellow-100")]')->length);

        $download = $this->get(route('employee-history.download', $filters))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'pending-history');
        try {
            file_put_contents($path, $download->streamedContent());
            $sheet = IOFactory::load($path)->getActiveSheet();
            $this->assertSame('Under Process/scrutiny', $sheet->getCell('F8')->getValue());
            $this->assertSame($points, $sheet->getCell('H8')->getValue());
            $this->assertSame(2.0, (float) $sheet->getCell('I8')->getCalculatedValue());
            $this->assertSame('FEF9C3', $sheet->getStyle('A8')->getFill()->getStartColor()->getRGB());
        } finally {
            unlink($path);
        }
    }

    public static function discrepancyPoints(): array
    {
        return [
            'public complaint' => [DeficiencyType::PublicComplaint, 5, null],
            'zero point discrepancy' => [DeficiencyType::DressCode, 0, null],
            'unmapped discrepancy' => [DeficiencyType::Other, null, null],
            'hidden cash' => [DeficiencyType::CashCheck, 10, ['difference_amount' => 0, 'hidden_cash_amount' => 100]],
        ];
    }

    #[DataProvider('discrepancyPoints')]
    public function test_raised_sdms_without_an_assessment_use_the_discrepancy_points(DeficiencyType $type, ?int $points, ?array $cash): void
    {
        $memo = $this->memo(['status' => MemoStatus::Submitted]);
        $memo->deficiencies()->create(['type' => $type]);
        if ($cash !== null) {
            $memo->cashCheck()->create($cash);
        }

        $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', [
            'contractor_id' => $memo->contractor_id, 'employee_number' => '009001',
        ]))->assertOk()->assertViewHas('report', fn ($report) => $report->rows->sole()['points'] === $points
            && $report->rows->sole()['cumulative'] === 0.0)->assertSee('Under Process/scrutiny');
    }

    #[DataProvider('cmcRoles')]
    public function test_print_contains_all_matching_records_without_pagination_and_audits_access(UserRole $role): void
    {
        $agency = Contractor::factory()->create();
        for ($i = 1; $i <= 26; $i++) {
            $this->historical($agency, ['memo_number' => 'PRINT-'.$i]);
        }
        $this->historical($agency, ['employee_number' => 'OTHER', 'memo_number' => 'UNRELATED']);
        $viewer = $this->user($role);

        $response = $this->actingAs($viewer)->get('/employee-history/print?'.http_build_query([
            'contractor_id' => $agency->id, 'employee_number' => '009001', 'page' => 2,
        ]))->assertOk()->assertSee('Previous working record')->assertSee('PRINT-1')->assertSee('PRINT-26')
            ->assertDontSee('UNRELATED')->assertDontSee('Download Excel')->assertDontSee('Search SDM serial number')
            ->assertHeader('Cache-Control', 'no-store, private');

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame(26, (new \DOMXPath($document))->query('//table/tbody/tr')->length);
        $audit = AuditLog::query()->where('event', 'employee_history.print_requested')->sole();
        $this->assertSame($viewer->id, $audit->actor_id);
        $this->assertSame(26, $audit->after_values['record_count']);
    }

    public function test_print_requires_authorization_and_an_exact_employee_search(): void
    {
        $agency = Contractor::factory()->create();
        $url = '/employee-history/print';
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->user(UserRole::AssistantManager))->get($url)->assertForbidden();
        $this->actingAs($this->user(UserRole::CmcStaff))->get($url)->assertSessionHasErrors(['contractor_id', 'employee_number']);
        $this->get($url.'?contractor_id='.$agency->id.'&employee_number=ABSENT')->assertNotFound();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'employee_history.print_requested']);
    }

    #[DataProvider('cmcRoles')]
    public function test_excel_download_includes_the_complete_record_with_typed_cells_and_the_same_heading(UserRole $role): void
    {
        $agency = Contractor::factory()->create(['name' => 'NCES (Transit Services)', 'code' => 'NCES']);
        $this->contract($agency, 'DMRC/TVS-01/2024');
        for ($i = 1; $i <= 26; $i++) {
            $this->historical($agency, ['memo_number' => sprintf('%04d', $i), 'employee_name' => 'Meera Rao',
                'aadhaar_number' => '012345678901', 'discrepancies' => '=1+1', 'negative_points' => '1.25']);
        }
        $this->historical($agency, ['employee_number' => '9001', 'employee_name' => 'Unrelated']);
        $filters = ['contractor_id' => $agency->id, 'employee_number' => '009001', 'per_page' => 25, 'page' => 2];
        $viewer = $this->user($role);
        $this->actingAs($viewer)->get(route('employee-history.index', $filters))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->pluck('sequence')->all() === [26])->assertSee('32.5');

        $response = $this->get('/employee-history/download?'.http_build_query($filters))->assertOk()
            ->assertDownload('employee-history-009001.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'employee-xlsx');
        try {
            file_put_contents($path, $response->streamedContent());
            $sheet = IOFactory::load($path)->getActiveSheet();
            $this->assertSame('Previous working record', $sheet->getCell('A1')->getValue());
            $this->assertSame('Meera Rao', $sheet->getCell('D2')->getValue());
            $this->assertSame('009001', $sheet->getCell('D3')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('D3')->getDataType());
            $this->assertSame('012345678901', $sheet->getCell('D4')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('D4')->getDataType());
            $this->assertSame('M/s NCES', $sheet->getCell('H2')->getValue());
            $this->assertSame('DMRC/TVS-01/2024', $sheet->getCell('H3')->getValue());
            $this->assertSame('Cumulative Negative Points on staff', $sheet->getCell('I6')->getValue());
            $this->assertSame('01-Jan-25', $sheet->getCell('B7')->getFormattedValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('B7')->getDataType());
            $this->assertSame('=1+1', $sheet->getCell('E7')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('E7')->getDataType());
            $this->assertSame(1.25, $sheet->getCell('H7')->getValue());
            $this->assertSame(32, $sheet->getHighestDataRow());
            $this->assertSame(26, $sheet->getCell('A32')->getValue());
            $this->assertSame(32.5, $sheet->getCell('I32')->getCalculatedValue());
            $audit = AuditLog::query()->where('event', 'employee_history.export_requested')->sole();
            $this->assertSame($viewer->id, $audit->actor_id);
            $this->assertSame(['contractor_id' => $agency->id, 'employee_number' => '009001', 'record_count' => 26], $audit->after_values);
        } finally {
            unlink($path);
        }
    }

    public function test_excel_download_requires_authorization_and_an_exact_employee_search(): void
    {
        $agency = Contractor::factory()->create();
        $url = '/employee-history/download';
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->user(UserRole::AssistantManager))->get($url)->assertForbidden();
        $this->actingAs($this->user(UserRole::CmcStaff))->get($url)->assertSessionHasErrors(['contractor_id', 'employee_number']);
        $this->get($url.'?contractor_id='.$agency->id.'&employee_number=ABSENT')->assertNotFound();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'employee_history.export_requested']);
    }

    public function test_sdm_history_uses_the_memo_identity_excludes_the_current_memo_and_ignores_query_overrides(): void
    {
        $memo = $this->memo(['serial_number' => 'CURRENT-SDM']);
        $prior = $this->memo([
            'contractor_id' => $memo->contractor_id,
            'serial_number' => 'PRIOR-SDM',
            'incident_date' => '2026-02-15',
            'line_code' => 'PAST-LINE',
            'station_name' => 'Previous Station',
        ]);
        $other = $this->memo(['serial_number' => 'UNRELATED-SDM']);

        $response = $this->actingAs($this->user(UserRole::ManagerOperations))
            ->get('/sdm-memos/'.$memo->id.'/employee-history?contractor_id='.$other->contractor_id.'&employee_number=9001')
            ->assertOk()->assertSee('PRIOR-SDM')->assertDontSee('UNRELATED-SDM');

        $this->assertSame([$prior->id], $response->viewData('memos')->pluck('id')->all());

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $table = '//table[caption="SDM records, most recent incident first"]';
        $cellText = fn (\DOMNode $cell): string => trim($cell->textContent);

        $this->assertSame(
            ['Line', 'Station', 'Incident Date'],
            array_map($cellText, iterator_to_array($xpath->query($table.'/thead/tr/th[position() >= 5 and position() <= 7]'))),
        );
        $this->assertSame(
            ['PAST-LINE', 'Previous Station', '15 Feb 2026'],
            array_map($cellText, iterator_to_array($xpath->query($table.'/tbody/tr/td[position() >= 5 and position() <= 7]'))),
        );
    }

    public function test_sdm_history_displays_imported_records_in_cmc_table_column_order(): void
    {
        $memo = $this->memo();
        $this->historical($memo->contractor, [
            'source_row' => 42,
            'memo_number' => 'HISTORY-42',
            'source_line' => '8 E',
            'source_station' => 'TEST STATION',
            'employee_name' => 'Workbook Staff',
            'aadhaar_number' => '1234-5678-9012',
            'discrepancies' => 'Reported late',
            'recommended_action' => 'Written warning',
            'contractor_penalty' => '1234.50',
            'cp_number' => 'CP/42',
            'negative_points' => '2.50',
        ]);
        $this->historical($memo->contractor, [
            'memo_number' => 'HISTORY-43',
            'incident_date' => null,
            'source_date' => 'Unclear date',
            'aadhaar_number' => 'Invalid Aadhaar text',
            'recommended_action' => null,
            'contractor_penalty' => 0,
            'negative_points' => 0,
        ]);

        $response = $this->actingAs($this->user(UserRole::CmcTeamLead))
            ->get(route('sdm-memos.employee-history', $memo))
            ->assertOk()
            ->assertDontSee('1234-5678-9012')
            ->assertDontSee('Invalid Aadhaar text');

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $table = '//table[caption="Imported employee records, most recent incident first"]';
        $cellText = fn (\DOMNode $cell): string => trim($cell->textContent);

        $this->assertSame([
            'S. No.', 'SDM Serial Number', 'SDM Type', 'SDM Deficiency', 'Line', 'Station', 'Incident Date', 'Proposed Penalty Amount',
            'Cumulative Negative Points', 'Proposed Negative Points', 'Proposed Action', 'SNO', 'ON DUTY STAFF', 'FILE NO', 'Aadhar Number', 'C&P No',
        ], array_map(fn (\DOMNode $cell): string => trim($xpath->evaluate('string(.//button[@popovertarget]/span[1] | ./text()[normalize-space()])', $cell)), iterator_to_array($xpath->query($table.'/thead/tr/th'))));
        $this->assertSame([
            '1', 'HISTORY-42', '—', 'Reported late', 'L-8 E', 'TEST STATION', '01 Jan 2025', '₹1,235', '0', '2.5', 'Written warning',
            '1', 'Workbook Staff', '009001', 'XXXX XXXX 9012', 'CP/42',
        ], array_map($cellText, iterator_to_array($xpath->query($table.'/tbody/tr[1]/td'))));
        $this->assertSame([
            '2', 'HISTORY-43', '—', '—', '—', '—', 'Unclear date', '₹0', '—', '0', '—',
            '2', 'History Employee', '009001', '—', '—',
        ], array_map($cellText, iterator_to_array($xpath->query($table.'/tbody/tr[2]/td'))));
    }

    public function test_sdm_history_cannot_bypass_access_to_a_draft(): void
    {
        $memo = $this->memo(['status' => MemoStatus::Draft]);

        $this->actingAs($this->user(UserRole::CmcTeamLead))
            ->get('/sdm-memos/'.$memo->id.'/employee-history')->assertForbidden();
    }

    public function test_missing_identity_and_no_matching_records_have_clear_empty_states(): void
    {
        $this->actingAs($this->user(UserRole::DeputyGeneralManager));
        $this->get('/employee-history')->assertOk()->assertSee('Select a contractor or enter an employee number');
        $memo = $this->memo(['employee_number' => null]);
        $this->get('/sdm-memos/'.$memo->id.'/employee-history')->assertOk()
            ->assertSee('This SDM has no contractor or employee number');
        $response = $this->get('/employee-history?'.http_build_query(['contractor_id' => $memo->contractor_id, 'employee_number' => 'ABSENT']))
            ->assertOk()->assertSee('No working records found');

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//*[self::a or self::button][not(ancestor::template)][normalize-space(.)="Download Excel"]')->length);
    }

    public function test_search_requires_at_least_one_filter_and_validates_contractor_and_employee_number(): void
    {
        $this->actingAs($this->user(UserRole::CmcStaff));
        $this->get('/employee-history?contractor_id=&employee_number=')->assertSessionHasErrors(['contractor_id', 'employee_number']);
        $contractor = Contractor::factory()->create();
        $this->get('/employee-history?contractor_id=999999&employee_number=009001')->assertSessionHasErrors('contractor_id');
        $this->get('/employee-history?contractor_id='.$contractor->id.'&employee_number='.str_repeat('a', 101))->assertSessionHasErrors('employee_number');
    }

    public function test_contractor_only_search_includes_all_its_employees_and_preserves_pagination(): void
    {
        $agency = Contractor::factory()->create(['name' => 'Selected Agency']);
        for ($i = 1; $i <= 21; $i++) {
            $this->memo(['contractor_id' => $agency->id, 'employee_number' => 'EMP-'.$i, 'serial_number' => 'AGENCY-'.$i]);
            $this->historical($agency, ['employee_number' => 'EMP-'.$i, 'memo_number' => 'IMPORT-'.$i]);
        }
        $this->memo(['contractor_id' => $agency->id, 'serial_number' => 'PRIVATE-DRAFT', 'status' => MemoStatus::Draft]);
        $this->memo(['serial_number' => 'OTHER-AGENCY']);
        $this->historical(Contractor::factory()->create(), ['memo_number' => 'OTHER-IMPORT']);

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', [
            'contractor_id' => $agency->id, 'memos_page' => 3, 'historical_page' => 3,
        ]))->assertOk()->assertSee('AGENCY-1')->assertSee('IMPORT-1')->assertSee('Selected Agency')
            ->assertDontSee('AGENCY-21')->assertDontSee('IMPORT-21')->assertDontSee('PRIVATE-DRAFT')
            ->assertDontSee('OTHER-AGENCY')->assertDontSee('OTHER-IMPORT');

        $this->assertSame(21, $response->viewData('memos')->total());
        $this->assertSame(21, $response->viewData('historicalRecords')->total());
        $this->assertStringContainsString('contractor_id='.$agency->id, $response->viewData('memos')->url(1));
    }

    public function test_employee_only_search_matches_the_exact_number_across_agencies(): void
    {
        $first = Contractor::factory()->create(['name' => 'First Agency']);
        $second = Contractor::factory()->create(['name' => 'Second Agency']);
        $this->memo(['contractor_id' => $first->id, 'serial_number' => 'FIRST-LIVE']);
        $this->memo(['contractor_id' => $second->id, 'serial_number' => 'SECOND-LIVE']);
        $this->historical($first, ['memo_number' => 'FIRST-IMPORT']);
        $this->historical($second, ['memo_number' => 'SECOND-IMPORT']);
        $this->memo(['serial_number' => 'DIFFERENT-EMPLOYEE', 'employee_number' => '9001']);
        $this->historical($first, ['memo_number' => 'DIFFERENT-IMPORT', 'employee_number' => '0090010']);

        $this->actingAs($this->user(UserRole::CmcStaff))->get('/employee-history?employee_number=009001')
            ->assertOk()->assertSee('FIRST-LIVE')->assertSee('SECOND-LIVE')->assertSee('FIRST-IMPORT')
            ->assertSee('SECOND-IMPORT')->assertSee('First Agency')->assertSee('Second Agency')
            ->assertDontSee('DIFFERENT-EMPLOYEE')->assertDontSee('DIFFERENT-IMPORT');
    }

    public function test_employee_number_resolves_aadhaar_and_combines_previous_numbers_in_one_table(): void
    {
        $agency = Contractor::factory()->create();
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '009001', 'aadhaar_number' => '123456789012']);
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => 'OLD-001', 'aadhaar_number' => '123456789012']);
        $this->memo(['contractor_id' => $agency->id, 'serial_number' => 'CURRENT-LIVE']);
        $this->memo(['contractor_id' => $agency->id, 'employee_number' => 'OLD-001', 'serial_number' => 'PREVIOUS-LIVE']);
        $this->memo(['contractor_id' => $agency->id, 'employee_number' => 'OLD-001', 'serial_number' => 'PRIVATE-DRAFT', 'status' => MemoStatus::Draft]);
        $this->historical($agency, ['employee_number' => 'OLDER-002', 'memo_number' => 'PREVIOUS-IMPORT', 'aadhaar_number' => '1234-5678-9012']);
        $this->historical($agency, ['memo_number' => 'REUSED-NUMBER', 'aadhaar_number' => '999988887777']);
        $this->historical(Contractor::factory()->create(), ['memo_number' => 'OTHER-AGENCY', 'aadhaar_number' => '123456789012']);

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', [
            'contractor_id' => $agency->id, 'employee_number' => '009001',
        ]))->assertOk()->assertSee('CURRENT-LIVE')->assertSee('PREVIOUS-LIVE')->assertSee('PREVIOUS-IMPORT')
            ->assertDontSee('REUSED-NUMBER')->assertDontSee('PRIVATE-DRAFT')->assertDontSee('OTHER-AGENCY');

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame(1, (new \DOMXPath($document))->query('//table')->length);
    }

    public function test_employee_only_aadhaar_search_finds_previous_records_across_agencies(): void
    {
        $agency = Contractor::factory()->create();
        $previousAgency = Contractor::factory()->create();
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '009001', 'aadhaar_number' => '123456789012']);
        OutsourcedStaff::factory()->for($previousAgency)->create(['employee_id' => 'PREVIOUS', 'aadhaar_number' => '123456789012']);
        $this->memo(['contractor_id' => $agency->id, 'serial_number' => 'CURRENT-LIVE']);
        $this->memo(['contractor_id' => $previousAgency->id, 'employee_number' => 'PREVIOUS', 'serial_number' => 'PREVIOUS-LIVE']);
        $this->historical($previousAgency, ['employee_number' => 'OLDER', 'memo_number' => 'PREVIOUS-IMPORT', 'aadhaar_number' => '123456789012']);
        $unrelated = Contractor::factory()->create();
        $this->memo(['contractor_id' => $unrelated->id, 'serial_number' => 'REUSED-LIVE-NUMBER']);
        $this->historical($unrelated, ['memo_number' => 'REUSED-IMPORT-NUMBER', 'aadhaar_number' => '999988887777']);

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', ['employee_number' => '009001']))
            ->assertOk()->assertSee('Previous working record')->assertSee('CURRENT-LIVE')->assertSee('PREVIOUS-LIVE')->assertSee('PREVIOUS-IMPORT')
            ->assertDontSee('REUSED-LIVE-NUMBER')->assertDontSee('REUSED-IMPORT-NUMBER');

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame(1, (new \DOMXPath($document))->query('//table')->length);
    }

    public function test_employee_only_search_without_an_aadhaar_mapping_still_uses_one_table(): void
    {
        $agency = Contractor::factory()->create();
        $this->memo(['contractor_id' => $agency->id, 'serial_number' => 'LIVE-WITHOUT-AADHAAR']);
        $this->historical($agency, ['memo_number' => 'IMPORT-WITHOUT-AADHAAR']);

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', ['employee_number' => '009001']))
            ->assertOk()->assertSee('LIVE-WITHOUT-AADHAAR')->assertSee('IMPORT-WITHOUT-AADHAAR');

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame(1, (new \DOMXPath($document))->query('//table')->length);
    }

    public function test_employee_aadhaar_can_be_resolved_from_imports_when_no_staff_mapping_exists(): void
    {
        $agency = Contractor::factory()->create();
        $this->historical($agency, ['memo_number' => 'IDENTITY-IMPORT', 'aadhaar_number' => '1234 5678 9012']);
        $this->historical($agency, ['memo_number' => 'OLDER-IMPORT', 'employee_number' => 'OLD', 'aadhaar_number' => '123456789012']);
        $this->historical($agency, ['memo_number' => 'OTHER-PERSON', 'aadhaar_number' => '999988887777']);
        $this->memo(['contractor_id' => $agency->id, 'employee_number' => 'OLD', 'serial_number' => 'OLDER-LIVE']);

        $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', ['employee_number' => '009001']))
            ->assertOk()->assertSee('IDENTITY-IMPORT')->assertSee('OLDER-IMPORT')->assertSee('OLDER-LIVE')->assertDontSee('OTHER-PERSON');
    }

    public function test_employee_number_suggestions_include_history_deduplicate_and_respect_agency(): void
    {
        $agency = Contractor::factory()->create();
        $this->memo(['contractor_id' => $agency->id]);
        $this->historical($agency);
        $this->historical($agency, ['employee_number' => '009002']);
        $this->memo(['employee_number' => '009003']);
        $this->memo(['contractor_id' => $agency->id, 'employee_number' => '009004', 'status' => MemoStatus::Draft]);
        $this->historical($agency, ['employee_number' => '9001']);

        $this->actingAs($this->user(UserRole::CmcStaff))->getJson('/employee-history/employee-numbers?term=009')
            ->assertOk()->assertExactJson(['009001', '009002', '009003'])->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/employee-history/employee-numbers?term=009&contractor_id='.$agency->id)
            ->assertOk()->assertExactJson(['009001', '009002']);
        $this->getJson('/employee-history/employee-numbers?term=009%25')->assertOk()->assertExactJson([]);
        $this->getJson('/employee-history/employee-numbers?term=absent')->assertOk()->assertExactJson([]);
    }

    public function test_employee_number_suggestions_are_authorized_validated_and_limited(): void
    {
        $url = '/employee-history/employee-numbers';
        $this->get($url.'?term=00')->assertRedirect(route('login'));
        $this->actingAs($this->user(UserRole::AssistantManager))->getJson($url.'?term=00')->assertForbidden();
        $this->actingAs($this->user(UserRole::CmcStaff));
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('term');
        $this->getJson($url.'?term='.str_repeat('a', 101).'&contractor_id=999999')
            ->assertUnprocessable()->assertJsonValidationErrors(['term', 'contractor_id']);
        $agency = Contractor::factory()->create();
        for ($i = 1; $i <= 21; $i++) {
            $this->historical($agency, ['employee_number' => sprintf('00%03d', $i)]);
        }

        $response = $this->getJson($url.'?term=00')->assertOk()->assertJsonCount(20);
        $this->assertSame('00001', $response->json(0));
        $this->assertSame('00020', $response->json(19));
    }

    public function test_history_is_paginated_with_search_filters_preserved(): void
    {
        $contractor = Contractor::factory()->create();
        for ($i = 1; $i <= 21; $i++) {
            $this->memo(['contractor_id' => $contractor->id, 'serial_number' => 'PAGED-'.$i]);
        }

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get('/employee-history/assessments?'.http_build_query([
            'contractor_id' => $contractor->id, 'employee_number' => '009001', 'memos_page' => 3,
        ]))->assertOk()->assertSee('PAGED-1')->assertDontSee('PAGED-21');

        $this->assertSame(21, $response->viewData('memos')->total());
        $this->assertCount(1, $response->viewData('memos'));
        $this->assertStringContainsString('employee_number=009001', $response->viewData('memos')->url(1));
    }

    public function test_history_shows_the_latest_proposal_even_when_an_older_assessment_was_approved(): void
    {
        $memo = $this->memo(['serial_number' => 'ASSESSED-SDM']);
        $attributes = [
            'round' => 1, 'version' => 1, 'source_stage' => 'cmc_assessment', 'proposed_by' => $memo->created_by,
            'bill_month' => '2026-01-01', 'monthly_bill_value' => 100000,
            'proposed_total' => 1200, 'negative_points' => 5, 'staff_action' => 'warning', 'status' => 'approved',
        ];
        $memo->assessments()->create($attributes);
        $memo->assessments()->create([...$attributes, 'version' => 2, 'proposed_total' => 2400, 'negative_points' => 10]);
        $memo->assessments()->create([...$attributes, 'version' => 3, 'proposed_total' => 9999, 'status' => 'proposed']);
        $proposal = $this->memo(['contractor_id' => $memo->contractor_id, 'serial_number' => 'PROPOSED-SDM']);
        $proposal->assessments()->create([...$attributes, 'proposed_by' => $proposal->created_by, 'proposed_total' => 3500, 'status' => 'proposed']);

        $response = $this->actingAs($this->user(UserRole::CmcTeamLead))->get('/employee-history/assessments?'.http_build_query([
            'contractor_id' => $memo->contractor_id, 'employee_number' => '009001',
        ]))->assertOk()->assertSee('₹9,999')->assertSee('Warning')->assertSee('₹3,500')
            ->assertDontSee('₹2,400')->assertDontSee('₹1,200');
        $this->assertMatchesRegularExpression('/<td\b[^>]*>\s*Proposed\s*<\/td>/', $response->getContent());
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    public function test_date_sorting_preserves_working_record_awards(): void
    {
        $agency = Contractor::factory()->create();
        $this->historical($agency, ['memo_number' => 'HISTORY-EARLY', 'incident_date' => '2025-01-01', 'negative_points' => 5]);
        $this->historical($agency, ['memo_number' => 'HISTORY-LATE', 'incident_date' => '2025-12-01', 'negative_points' => 10]);
        $this->memo(['contractor_id' => $agency->id, 'serial_number' => 'LIVE-EARLY', 'incident_date' => '2026-01-01']);
        $this->memo(['contractor_id' => $agency->id, 'serial_number' => 'LIVE-LATE', 'incident_date' => '2026-12-01']);
        $filters = ['contractor_id' => $agency->id, 'employee_number' => '009001', 'sort' => 'incident_date', 'direction' => 'desc'];

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('employee-history.index', $filters))->assertOk();
        $rows = $response->viewData('records')->items();
        $this->assertSame(['LIVE-LATE', 'LIVE-EARLY', 'HISTORY-LATE', 'HISTORY-EARLY'], collect($rows)->pluck('memo')->all());
        $this->assertSame(15.0, (float) collect($rows)->firstWhere('memo', 'HISTORY-LATE')['cumulative']);
        $this->assertSame(5.0, (float) collect($rows)->firstWhere('memo', 'HISTORY-EARLY')['cumulative']);
        $this->assertStringContainsString('direction=desc', $response->viewData('records')->url(2));
    }

    public function test_date_sorting_orders_both_assessment_tables(): void
    {
        $agency = Contractor::factory()->create();
        $late = $this->historical($agency, ['incident_date' => '2025-12-01']);
        $early = $this->historical($agency, ['incident_date' => '2025-01-01']);
        $liveLate = $this->memo(['contractor_id' => $agency->id, 'incident_date' => '2026-12-01']);
        $liveEarly = $this->memo(['contractor_id' => $agency->id, 'incident_date' => '2026-01-01']);
        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get('/employee-history/assessments?'.http_build_query([
            'contractor_id' => $agency->id, 'employee_number' => '009001', 'sort' => 'incident_date', 'direction' => 'asc',
        ]))->assertOk();
        $this->assertSame([$early->id, $late->id], $response->viewData('historicalRecords')->pluck('id')->all());
        $this->assertSame([$liveEarly->id, $liveLate->id], $response->viewData('memos')->pluck('id')->all());
    }

    private function contract(Contractor $agency, string $number, string $status = 'published'): ServiceContract
    {
        return ServiceContract::query()->create([
            'contractor_id' => $agency->id, 'contract_group' => (string) Str::ulid(),
            'contract_number' => $number, 'title' => 'Transit services', 'service_type' => SdmType::Cfs,
            'effective_from' => '2024-01-01', 'effective_to' => '2027-12-31', 'status' => $status,
        ]);
    }

    private function memo(array $attributes = []): ServiceDeficiencyMemo
    {
        $line = Line::query()->firstOrCreate(['code' => 'HISTORY'], ['name' => 'History Line']);
        $station = Station::query()->firstOrCreate(['code' => 'HISTORY'], ['name' => 'History Station', 'line_id' => $line->id]);

        return ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs, 'station_id' => $station->id, 'station_name' => 'History Station',
            'contractor_id' => $attributes['contractor_id'] ?? Contractor::factory()->create()->id,
            'staff_name' => 'History Employee', 'employee_number' => '009001',
            'incident_date' => '2026-01-01', 'status' => MemoStatus::Closed,
            'created_by' => User::factory()->create()->id, 'workflow_version' => 2,
            ...$attributes,
        ]);
    }

    private function historical(Contractor $contractor, array $attributes = []): HistoricalSdm
    {
        $import = HistoricalSdmImport::query()->create([
            'contractor_id' => $contractor->id, 'source_file' => 'history.xlsx',
            'source_sha256' => hash('sha256', uniqid()), 'source_sheet' => 'SDMs',
            'row_count' => 1, 'summary' => [],
        ]);

        return HistoricalSdm::query()->create([
            'import_id' => $import->id, 'contractor_id' => $contractor->id,
            'source_row' => 1, 'employee_number' => '009001', 'employee_name' => 'History Employee',
            'incident_date' => '2025-01-01', 'contractor_penalty' => '1200.00',
            'negative_points' => '5.00', 'recommended_action' => 'Warning', 'import_issues' => [],
            ...$attributes,
        ]);
    }
}
