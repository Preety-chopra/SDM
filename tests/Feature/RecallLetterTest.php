<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\OutsourcedStaff;
use App\Models\RecallLetter;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class RecallLetterTest extends TestCase
{
    use RefreshDatabase;

    private User $issuer;

    private Contractor $agency;

    private ServiceContract $contract;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-30 14:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->issuer = User::factory()->create();
        $this->issuer->assignRole(UserRole::CmcStaff->value);
        $this->actingAs($this->issuer);
        $this->agency = Contractor::factory()->create(['name' => 'Example & Company', 'code' => 'EX', 'address' => "First Street\nShimla, HP"]);
        $this->contract = $this->contract($this->agency, 'DMRC/TVS-01/2024');
        $this->station = Station::query()->create(['name' => 'Test Station', 'code' => 'TS']);
    }

    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    #[TestWith([UserRole::CmcTeamLead])]
    public function test_cmc_reviewers_can_view_print_and_download_excel_letters_but_cannot_manage_them(UserRole $role): void
    {
        $this->memo($this->contract, '1001');
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');
        $letter = RecallLetter::query()->sole();
        $original = $letter->getRawOriginal();
        $this->memo($this->contract, 'PENDING');
        $reviewer = User::factory()->create()->assignRole($role);
        $this->actingAs($reviewer);

        $this->get(route('profile.edit'))->assertOk()
            ->assertSee('href="'.route('recall-letters.index').'"', false);
        $this->get(route('recall-letters.index'))->assertOk()
            ->assertSee($letter->letter_number)
            ->assertSee(route('recall-letters.show', $letter))
            ->assertDontSee('Approved recalls awaiting a letter')
            ->assertDontSee('Prepare recall letter')
            ->assertDontSee('Operator PENDING');
        $this->get(route('recall-letters.show', $letter))->assertOk()
            ->assertSee('Operator 1001')->assertSee('Print on A4')
            ->assertDontSee('Edit letter details')->assertDontSee('Save changes')
            ->assertDontSee('href="'.route('recall-letters.download', [$letter, 'docx']).'"', false)
            ->assertSee('href="'.route('recall-letters.download', [$letter, 'xlsx']).'"', false)
            ->assertSee('Print Entire Workbook')
            ->assertDontSee('name="letter_number"', false);
        $this->get(route('recall-letters.print', $letter))->assertOk()->assertSee('Operator 1001');

        $this->get(route('recall-letters.create', $this->contract))->assertForbidden();
        $this->post($this->createUrl())->assertForbidden();
        $this->postJson(route('recall-letters.staff-lookup', $this->contract), [
            'memo_id' => 1, 'staff_identifier' => '1001',
        ])->assertForbidden();
        $this->patch(route('recall-letters.update', $letter), [
            'letter_number' => 'Unauthorized change', 'letter_date' => '2026-12-30',
        ])->assertForbidden();
        $this->get(route('recall-letters.download', [$letter, 'docx']))->assertForbidden();
        $this->get(route('recall-letters.download', [$letter, 'xlsx']))->assertOk()->assertDownload('recall-letter-1.xlsx');

        $this->assertDatabaseCount('recall_letters', 1);
        $this->assertSame($original, $letter->fresh()->getRawOriginal());
        $this->assertDatabaseMissing('audit_logs', ['event' => 'recall_letter.updated']);
    }

    public function test_letter_preview_uses_full_letter_actions_instead_of_shared_table_outputs(): void
    {
        $this->memo($this->contract, '00123');
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');

        $response = $this->get('/recall-letters/1')->assertOk()
            ->assertSee('Print on A4 letterhead')->assertSee('Download Excel')
            ->assertSee('href="'.route('recall-letters.print', 1).'"', false);

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//article[@aria-label="Recall letter"][@data-table-output-ignore][@data-table-pagination-ignore]//table[@aria-label="Employees recalled"]')->length);
    }

    public function test_viewer_print_and_excel_requests_are_audited_without_employee_details(): void
    {
        $this->memo($this->contract, '00123');
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');
        $reviewer = User::factory()->create()->assignRole(UserRole::CmcTeamLead);
        $this->actingAs($reviewer);

        $this->get('/recall-letters/1/print')->assertOk()
            ->assertSee('recall-print', false)->assertSee('Print letter')
            ->assertSee('Operator 00123')->assertSee('AM/TO-2 & CMC');
        $response = $this->get('/recall-letters/1/download/xlsx')->assertOk()
            ->assertDownload('recall-letter-1.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'recall-viewer');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::createReader('Xlsx')->load($path);
            $text = '';
            foreach ($book->getWorksheetIterator() as $sheet) {
                foreach ($sheet->toArray() as $row) {
                    $text .= implode(' ', $row)."\n";
                }
            }
            foreach (['Example & Company', 'DMRC/TVS-01/2024', 'Discrepancies while working', "Operator's Name", 'Operator 00123', '00123', 'AM/TO-2 & CMC', 'All Concerned SMs/ASMs'] as $expected) {
                $this->assertStringContainsString($expected, $text);
            }
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        foreach (['recall_letter.print_requested' => 'print', 'recall_letter.exported' => 'xlsx'] as $event => $format) {
            $log = DB::table('audit_logs')->where('event', $event)->sole();
            $this->assertSame($reviewer->id, $log->actor_id);
            $this->assertSame(RecallLetter::class, $log->auditable_type);
            $this->assertSame(1, $log->auditable_id);
            $this->assertSame(['format' => $format, 'employee_count' => 1], json_decode($log->after_values, true));
        }
        $this->assertStringNotContainsString('Operator 00123', json_encode(DB::table('audit_logs')->get()));
        $this->assertStringNotContainsString('000000000123', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_permission_migration_updates_existing_roles_idempotently_and_audits_changes(): void
    {
        $this->issuer->roles->first()->revokePermissionTo(UserPermission::ManageRecallLetters->value);
        foreach (UserRole::cmcReviewers() as $role) {
            $record = Role::findByName($role->value, 'web');
            $record->revokePermissionTo(UserPermission::ViewRecallLetters->value);
        }
        $manager = Role::findByName(UserRole::ManagerOperations->value, 'web');
        $manager->givePermissionTo(UserPermission::ManageRecallLetters->value);
        $migration = require database_path('migrations/2026_12_22_114956_configure_recall_letter_role_permissions.php');

        $migration->up();
        $migration->up();

        $this->assertTrue($this->issuer->fresh()->can(UserPermission::ManageRecallLetters->value));
        foreach (UserRole::cmcReviewers() as $role) {
            $reviewer = User::factory()->create()->assignRole($role);
            $this->assertTrue($reviewer->can(UserPermission::ViewRecallLetters->value));
            $this->assertFalse($reviewer->can(UserPermission::ManageRecallLetters->value));
        }
        $this->assertSame(4, DB::table('audit_logs')->where('event', 'role.recall_letters.configured')->count());
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'role.recall_letters.configured', 'auditable_id' => $manager->id,
            'auditable_type' => $manager->getMorphClass(), 'actor_id' => null,
        ]);
    }

    #[TestWith([UserRole::Station])]
    #[TestWith([UserRole::StationManager])]
    #[TestWith([UserRole::AssistantManager])]
    #[TestWith([UserRole::Aft])]
    #[TestWith([UserRole::DgmAft])]
    public function test_other_workflow_roles_cannot_access_recall_letters(UserRole $role): void
    {
        $this->actingAs(User::factory()->create()->assignRole($role));

        $this->get(route('profile.edit'))->assertOk()->assertDontSee('title="Recall letters"', false);
        $this->get(route('recall-letters.index'))->assertForbidden();
    }

    public function test_letter_groups_only_outstanding_approved_recalls_for_the_agency_and_contract(): void
    {
        $staff = OutsourcedStaff::factory()->for($this->agency)->create(['employee_id' => '00123', 'name' => 'Sample Operator', 'father_name' => 'Sample Father', 'aadhaar_number' => '000000000123']);
        $this->memo($this->contract, '00123');
        $this->memo($this->contract, '00123');
        $this->memo($this->contract, '00124');
        $this->memo($this->contract, 'PROPOSAL', 'proposed');
        $this->memo($this->contract, 'SUPERSEDED', 'superseded');
        $this->memo($this->contract, 'WARNING', action: 'final_warning');
        $this->memo($this->contract, 'CANCELLED')->update(['status' => MemoStatus::Cancelled]);
        $this->memo($this->contract($this->agency, 'Other contract'), 'ANOTHER-CONTRACT');
        $this->memo($this->contract(Contractor::factory()->create(['code' => 'DIFF']), 'Agency two'), 'ANOTHER-AGENCY');

        $this->get('/recall-letters')->assertOk()->assertSee('DMRC/TVS-01/2024');
        $this->get($this->createUrl().'/create')->assertOk()->assertSee('No. DMRC/Ops/EX (DMRC/TVS-01/2024)/Action/2026/1')->assertSee('2026-12-30');
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');
        $staff->update(['name' => 'Changed later']);
        $this->agency->update(['address' => 'New address']);
        $print = $this->get('/recall-letters/1/print')->assertOk()
            ->assertSee('Example &amp; Company', false)->assertSee('First Street')->assertSee('30-12-2026')
            ->assertSeeInOrder(['SN', "Operator's Name", "Father's Name", 'Designation', 'Emp. No.', 'Date Of Birth', 'Aadhaar No.', 'Recommended Action'])
            ->assertSee('Sample Operator')->assertSee('Sample Father')->assertSee('000000000123')->assertSee('00124')
            ->assertDontSee('Changed later')->assertDontSee('SUPERSEDED')->assertDontSee('CANCELLED')->assertDontSee('PROPOSAL')
            ->assertDontSee('WARNING')->assertDontSee('ANOTHER-');
        $this->assertSame(1, substr_count($print->getContent(), 'Sample Operator'));
        $this->post($this->createUrl())->assertSessionHasErrors('contract');
        $this->assertDatabaseCount('recall_letters', 1);
        $this->assertDatabaseCount('recall_letter_memos', 3);
        $this->assertDatabaseHas('audit_logs', ['event' => 'recall_letter.generated', 'actor_id' => $this->issuer->id]);
        $this->assertStringNotContainsString('000000000123', json_encode(DB::table('recall_letters')->first()));
        $this->assertStringNotContainsString('000000000123', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_edits_reprints_and_new_year_do_not_consume_or_reset_the_contract_sequence(): void
    {
        $this->memo($this->contract, '1001');
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');
        $changes = ['letter_number' => 'Custom/19', 'letter_date' => '2025-09-07', 'copy_to' => "Operations\nRecords"];
        $this->patch('/recall-letters/1', $changes)->assertRedirect('/recall-letters/1');
        $this->get('/recall-letters/1')->assertOk()->assertSee('Custom/19')->assertSee('Records');
        $this->get('/recall-letters/1/print')->assertSee('07-09-2025');
        $this->assertDatabaseHas('audit_logs', ['event' => 'recall_letter.updated']);
        $this->travelTo(Carbon::parse('2027-01-01 09:00'));
        $revision = $this->contract($this->agency, $this->contract->contract_number, $this->contract->contract_group, 2);
        $this->memo($revision, '1002');
        $this->post($this->createUrl($revision))->assertRedirect('/recall-letters/2');
        $this->get('/recall-letters/2/print')->assertSee('/Action/2027/2')->assertDontSee('1001');
        $this->patch('/recall-letters/2', $changes)->assertSessionHasErrors('letter_number');
        $new = $this->contract($this->agency, 'NEW-01');
        $this->memo($new, '1003');
        $this->post($this->createUrl($new))->assertRedirect('/recall-letters/3');
        $this->get('/recall-letters/3/print')->assertSee('No. DMRC/Ops/EX (NEW-01)/Action/2027/1');
    }

    public function test_generated_letters_table_shows_link_contractor_contract_code_and_creation_date(): void
    {
        $this->memo($this->contract, '1001');
        $this->post($this->createUrl(), [
            'letter_number' => 'No. DMRC/Ops/EX (DMRC/TVS-99/2024)/Action/2026/1',
            'letter_date' => '2025-09-07',
        ])->assertRedirect('/recall-letters/1');
        $this->travelTo(Carbon::parse('2026-12-31 10:00'));
        $this->patch('/recall-letters/1', [
            'letter_number' => 'No. DMRC/Ops/EX (DMRC/TVS-99/2024)/Action/2026/1',
            'letter_date' => '2025-09-08',
        ])->assertRedirect('/recall-letters/1');

        $response = $this->get(route('recall-letters.index'))->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $table = '//table[caption[normalize-space(.)="Generated recall letters"]]';
        $this->assertSame(1, $xpath->query($table.'[@data-server-paginated]')->length);
        $this->assertSame(1, $xpath->query($table.'/ancestor::section[1]//div[@data-server-pagination]//select[@name="per_page"]')->length);
        $this->assertSame(['S.No.', 'Recall Letter', 'Contractor Name', 'Contract code', 'Employee Details (Name/Employee number)', 'Date'], array_map(
            fn (\DOMElement $heading): string => trim($heading->textContent),
            iterator_to_array($xpath->query($table.'/thead/tr/th')),
        ));
        $this->assertSame([
            '1', 'No. DMRC/Ops/EX (DMRC/TVS-99/2024)/Action/2026/1',
            'Example & Company', 'DMRC/TVS-01/2024', 'Operator 1001 / 1001', '30-12-2026',
        ], array_map(
            fn (\DOMElement $cell): string => trim($cell->textContent),
            iterator_to_array($xpath->query($table.'/tbody/tr/td')),
        ));
        $this->assertSame(route('recall-letters.show', 1), $xpath->evaluate('string('.$table.'/tbody/tr/td[2]/a/@href)'));
        $this->assertSame('2026-12-30', $xpath->evaluate('string('.$table.'/tbody/tr/td[6]/time/@datetime)'));
    }

    public function test_generated_letters_table_lists_each_saved_employee_name_and_number_only_once(): void
    {
        $staff = OutsourcedStaff::factory()->for($this->agency)->create([
            'employee_id' => '00123', 'name' => '<b>Sample & Operator</b>',
            'father_name' => 'Private Father', 'aadhaar_number' => '000000000123',
        ]);
        $this->memo($this->contract, '00123');
        $this->memo($this->contract, '00123');
        $this->memo($this->contract, '00124');
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');
        $staff->update(['name' => 'Changed later', 'employee_id' => '99999']);

        $response = $this->get(route('recall-letters.index'))->assertOk()
            ->assertSee('<b>Sample & Operator</b>')->assertDontSee('<b>Sample & Operator</b>', false)
            ->assertDontSee('Changed later')->assertDontSee('Private Father')->assertDontSee('000000000123');

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(['<b>Sample & Operator</b> / 00123', 'Operator 00124 / 00124'], array_map(
            fn (\DOMElement $employee): string => trim($employee->textContent),
            iterator_to_array($xpath->query('//table[caption[normalize-space(.)="Generated recall letters"]]/tbody/tr/td[5]//li')),
        ));
    }

    public function test_generated_letters_table_continues_serial_numbers_on_later_pages(): void
    {
        $this->memo($this->contract, '1001');
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');
        $letter = RecallLetter::query()->firstOrFail();
        for ($sequence = 2; $sequence <= 11; $sequence++) {
            $copy = $letter->replicate();
            $copy->sequence = $sequence;
            $copy->letter_number = 'Recall/'.$sequence;
            $copy->save();
        }

        $response = $this->get(route('recall-letters.index', ['page' => 2]))->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame('11', trim($xpath->evaluate('string(//table[caption[normalize-space(.)="Generated recall letters"]]/tbody/tr[1]/td[1])')));
    }

    public function test_generated_letters_table_displays_an_empty_state(): void
    {
        $response = $this->get(route('recall-letters.index'))->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $cell = '//table[caption[normalize-space(.)="Generated recall letters"]]/tbody/tr/td';
        $this->assertSame('6', $xpath->evaluate('string('.$cell.'/@colspan)'));
        $this->assertSame('No recall letters have been generated.', trim($xpath->evaluate('string('.$cell.')')));
    }

    public function test_native_office_downloads_preserve_edits_and_block_users_without_letter_access(): void
    {
        $this->memo($this->contract, '00123');
        $changes = ['letter_number' => 'Editable & 19', 'letter_date' => '2026-12-01', 'copy_to' => '=Office & Records'];
        $this->post($this->createUrl(), $changes)->assertRedirect('/recall-letters/1');
        foreach (['docx', 'xlsx'] as $format) {
            $response = $this->get('/recall-letters/1/download/'.$format)->assertOk()->assertDownload('recall-letter-1.'.$format);
            $path = tempnam(sys_get_temp_dir(), 'test-letter');
            try {
                file_put_contents($path, $response->streamedContent());
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($path));
                $xml = $format === 'docx' ? $zip->getFromName('word/document.xml') : $zip->getFromName('xl/sharedStrings.xml');
                $this->assertIsString($xml);
                $text = html_entity_decode(strip_tags($xml), ENT_XML1);
                foreach (['Editable & 19', '01-12-2026', '=Office & Records', '00123', 'AM/TO-2 & CMC', 'As per clause 14.0'] as $expected) {
                    $this->assertStringContainsString($expected, $text);
                }
                if ($format === 'docx') {
                    $doc = simplexml_load_string($xml);
                    $ns = $doc->getNamespaces(true)['w'];
                    $margins = $doc->xpath('//w:pgMar')[0]->attributes($ns);
                    $this->assertSame(['720', '720', '1728', '720'], array_map(fn ($key) => (string) $margins[$key], ['top', 'left', 'bottom', 'right']));
                    $this->assertCount(1, $doc->xpath('//w:spacing[@w:line="2736" and @w:lineRule="exact"]'));
                    $this->assertCount(1, $doc->xpath('//w:tblHeader'));
                } else {
                    $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
                    $this->assertSame('9', (string) $sheet->pageSetup['paperSize']);
                    $this->assertSame(['2.4', '0.5', '1.2', '0.5'], array_map(fn ($key) => (string) $sheet->pageMargins[$key], ['top', 'left', 'bottom', 'right']));
                    $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet1.xml'));
                }
                $zip->close();
            } finally {
                unlink($path);
            }
        }
        $this->get('/recall-letters/1/download/csv')->assertNotFound();
        $this->actingAs(User::factory()->create());
        foreach (['/recall-letters', $this->createUrl().'/create', '/recall-letters/1', '/recall-letters/1/print', '/recall-letters/1/download/docx', '/recall-letters/1/download/xlsx'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->post($this->createUrl())->assertForbidden();
        $this->patch('/recall-letters/1', $changes)->assertForbidden();
    }

    public function test_long_excel_letter_keeps_every_employee_and_the_closing_on_the_printable_sheets(): void
    {
        foreach (range(1, 24) as $number) {
            $this->memo($this->contract, sprintf('%06d', $number));
        }
        $this->post($this->createUrl())->assertRedirect('/recall-letters/1');
        $response = $this->get('/recall-letters/1/download/xlsx')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'recall-pages');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::createReader('Xlsx')->load($path);
            $this->assertSame(['Recall letter', 'Continuation'], $book->getSheetNames());
            $numbers = [];
            foreach ($book->getWorksheetIterator() as $index => $sheet) {
                $this->assertSame($index === 0 ? 2.4 : 0.5, $sheet->getPageMargins()->getTop());
                $this->assertSame('A1:H'.$sheet->getHighestDataRow(), $sheet->getPageSetup()->getPrintArea());
                foreach ($sheet->rangeToArray('E1:E'.$sheet->getHighestDataRow()) as [$value]) {
                    if (is_string($value) && preg_match('/^\d{6}$/', $value)) {
                        $numbers[] = $value;
                    }
                }
            }
            $this->assertSame(array_map(fn ($n) => sprintf('%06d', $n), range(1, 24)), $numbers);
            $this->assertSame('SN', $book->getSheet(1)->getCell('A1')->getValue());
            $this->assertStringContainsString('All Concerned SMs/ASMs', $book->getSheet(1)->getCell('A'.$book->getSheet(1)->getHighestDataRow())->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_missing_agency_details_can_be_supplied_for_a_letter_and_the_addressee_uses_the_full_name(): void
    {
        $this->agency->update(['name' => 'EX (Example & Company)', 'code' => null, 'address' => null]);
        $this->memo($this->contract, '00123');
        $this->get($this->createUrl().'/create')->assertOk()->assertSee('Agency code')->assertSee('Agency address');
        $this->post($this->createUrl(), ['letter_number' => 'Custom/19'])->assertSessionHasErrors(['agency_code', 'agency_address']);
        $this->post($this->createUrl(), ['agency_code' => 'EX', 'agency_address' => "One Street\nCity"])->assertRedirect('/recall-letters/1');
        $this->get('/recall-letters/1/print')->assertSee('M/s Example & Company')->assertSee('One Street')
            ->assertSee('No. DMRC/Ops/EX (DMRC/TVS-01/2024)/Action/2026/1');
    }

    public function test_queue_filters_employees_by_inclusive_approval_dates_and_agency_tabs(): void
    {
        $range = ['date_from' => '2026-12-10', 'date_to' => '2026-12-12'];
        $this->memo($this->contract, 'FIRST-DAY', approvedAt: '2026-12-10 00:00:00');
        $this->memo($this->contract, 'LAST-DAY', approvedAt: '2026-12-12 23:59:59');
        $this->memo($this->contract, 'LAST-DAY', approvedAt: '2026-12-11 09:00:00');
        $this->memo($this->contract, 'TOO-EARLY', approvedAt: '2026-12-09 23:59:59');
        $this->memo($this->contract, 'TOO-LATE', approvedAt: '2026-12-13 00:00:00');
        $this->memo($this->contract, 'NO-DATE');
        $this->memo($this->contract, 'UNAPPROVED', 'proposed', approvedAt: '2026-12-11 09:00:00');
        $revision = $this->contract($this->agency, $this->contract->contract_number, $this->contract->contract_group, 2);
        $this->memo($revision, 'SAME-AGENCY-REVISION', approvedAt: '2026-12-11 09:00:00');
        $otherAgency = Contractor::factory()->create(['name' => 'Other Recall Agency', 'code' => 'ORA']);
        $this->memo($this->contract($otherAgency, 'OTHER-CONTRACT'), 'OTHER-EMPLOYEE', approvedAt: '2026-12-11 09:00:00');

        $queue = $this->get(route('recall-letters.index', $range))->assertOk()
            ->assertSee('From date')->assertSee('To date')->assertSee('Other Recall Agency')->assertSee('Operator OTHER-EMPLOYEE')
            ->assertSee('Operator FIRST-DAY')->assertSee('Operator LAST-DAY')->assertSee('Operator SAME-AGENCY-REVISION')
            ->assertDontSee('Operator TOO-EARLY')->assertDontSee('Operator TOO-LATE')->assertDontSee('Operator NO-DATE')
            ->assertDontSee('Operator UNAPPROVED');
        $this->assertSame(1, substr_count($queue->getContent(), 'Operator LAST-DAY'));
        $this->assertSame(1, substr_count($queue->getContent(), $this->contract->contract_number));

        $tab = route('recall-letters.index', [...$range, 'contractor_id' => $otherAgency->id]);
        $queue->assertSee($tab);
        $this->get($tab)->assertOk()->assertSee('Operator OTHER-EMPLOYEE')->assertDontSee('Operator FIRST-DAY');
    }

    public function test_filtered_generation_uses_the_same_approved_recalls_as_the_preview(): void
    {
        $range = ['date_from' => '2026-12-10', 'date_to' => '2026-12-12'];
        $included = $this->memo($this->contract, 'IN-RANGE', approvedAt: '2026-12-12 19:00:00');
        $excluded = $this->memo($this->contract, 'AFTER-RANGE', approvedAt: '2026-12-13 00:00:00');
        $revision = $this->contract($this->agency, $this->contract->contract_number, $this->contract->contract_group, 2);
        $includedRevision = $this->memo($revision, 'IN-REVISION', approvedAt: '2026-12-10 00:00:00');
        $other = $this->contract($this->agency, 'ANOTHER-CONTRACT');
        $this->memo($other, 'OTHER-CONTRACT', approvedAt: '2026-12-12 19:00:00');

        $url = route('recall-letters.create', [$revision, ...$range]);
        $this->get(route('recall-letters.index', $range))->assertSee($url);
        $this->get($url)->assertOk()->assertSee('Operator IN-RANGE')->assertSee('Operator IN-REVISION')
            ->assertDontSee('Operator AFTER-RANGE')->assertDontSee('Operator OTHER-CONTRACT')
            ->assertSee('name="date_from" value="2026-12-10"', false)->assertSee('name="date_to" value="2026-12-12"', false);
        $this->from($url)->post($this->createUrl($revision), $range)->assertRedirect('/recall-letters/1');
        $this->get('/recall-letters/1/print')->assertOk()->assertSee('Operator IN-RANGE')->assertSee('Operator IN-REVISION')
            ->assertDontSee('Operator AFTER-RANGE')->assertDontSee('Operator OTHER-CONTRACT');
        $this->assertEqualsCanonicalizing([$included->id, $includedRevision->id], DB::table('recall_letter_memos')->pluck('memo_id')->all());

        $queue = $this->get(route('recall-letters.index', $range))->assertOk()->assertSee('Operator OTHER-CONTRACT');
        $document = new \DOMDocument;
        @$document->loadHTML($queue->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertStringNotContainsString('Operator IN-RANGE', $xpath->evaluate('string(//section[@aria-labelledby="recall-queue-heading"])'));
        $this->from($url)->post($this->createUrl($revision), $range)->assertSessionHasErrors('contract');
        $this->post($this->createUrl($revision), ['date_from' => '2026-12-13'])->assertRedirect('/recall-letters/2');
        $this->assertDatabaseHas('recall_letter_memos', ['memo_id' => $excluded->id, 'recall_letter_id' => 2]);
    }

    public function test_invalid_recall_date_ranges_cannot_show_or_generate_letters(): void
    {
        $range = ['date_from' => '2026-12-13', 'date_to' => '2026-12-12'];
        $this->memo($this->contract, 'OUTSIDE', approvedAt: '2026-12-12 10:00:00');

        $queue = route('recall-letters.index');
        $prepare = route('recall-letters.create', $this->contract);
        $this->get(route('recall-letters.index', $range))->assertRedirect($queue)->assertSessionHasErrors('date_to');
        $this->get(route('recall-letters.create', [$this->contract, 'date_from' => 'bad-date']))->assertRedirect($queue)->assertSessionHasErrors('date_from');
        $this->from($prepare)->post($this->createUrl(), $range)->assertRedirect($prepare)->assertSessionHasErrors('date_to');
        $this->assertDatabaseCount('recall_letters', 0);
    }

    public function test_prepare_prefills_agency_and_employee_details_by_employee_number_or_aadhaar(): void
    {
        OutsourcedStaff::factory()->for($this->agency)->create([
            'employee_id' => '00123', 'name' => 'Stored Operator', 'father_name' => 'Stored Father',
            'designation' => 'TOM Operator', 'aadhaar_number' => '000000000123',
        ]);
        $this->memo($this->contract, '00123');
        $this->memo($this->contract, '0000-0000-0123', withStaff: false);

        $this->get($this->createUrl().'/create')->assertOk()
            ->assertSee('First Street')->assertSee('EX')->assertSee('Stored Operator')->assertSee('Stored Father')
            ->assertSee('1990-08-25')->assertSee('XXXX XXXX 0123')->assertDontSee('000000000123');
        $this->post($this->createUrl(), ['letter_number' => 'Custom/19'])->assertRedirect('/recall-letters/1');
        $letter = $this->get('/recall-letters/1/print')->assertOk()->assertSee('Custom/19')->assertSee('Stored Father')
            ->assertSee('25.08.1990')->assertSee('000000000123')->assertDontSee('0000-0000-0123');
        $this->assertSame(1, substr_count($letter->getContent(), 'Stored Operator'));
        $this->assertDatabaseCount('recall_letter_memos', 2);
    }

    public function test_missing_employee_fields_are_required_and_saved_only_to_the_letter(): void
    {
        $memo = $this->memo($this->contract, '00123', withStaff: false);
        $prepare = $this->createUrl().'/create';
        $this->get($prepare)->assertOk()->assertSee("Father's name")->assertSee('Designation')->assertSee('Date of birth')->assertSee('Aadhaar number');
        $this->from($prepare)->post($this->createUrl())->assertRedirect($prepare)->assertSessionHasErrors([
            "employee_details.{$memo->id}.father_name", "employee_details.{$memo->id}.designation",
            "employee_details.{$memo->id}.birth_date", "employee_aadhaar.{$memo->id}",
        ]);
        $this->assertDatabaseCount('recall_letters', 0);

        $details = ['father_name' => 'Entered Father', 'designation' => 'Entered Designation', 'birth_date' => '1998-07-06'];
        $this->from($prepare)->post($this->createUrl(), ['employee_details' => [$memo->id => [...$details, 'birth_date' => '2050-01-01']], 'employee_aadhaar' => [$memo->id => '000000000123']])
            ->assertSessionHasErrors("employee_details.{$memo->id}.birth_date");
        $this->assertNull(session()->getOldInput("employee_aadhaar.{$memo->id}"));
        $this->post($this->createUrl(), ['employee_details' => [$memo->id => $details], 'employee_aadhaar' => [$memo->id => '0000 0000 0123']])
            ->assertRedirect('/recall-letters/1');
        $this->get('/recall-letters/1/print')->assertOk()->assertSee('Entered Father')->assertSee('Entered Designation')
            ->assertSee('06.07.1998')->assertSee('000000000123');
        $this->assertDatabaseCount('outsourced_staff', 0);
    }

    public function test_employee_lookup_is_scoped_to_the_contractor_and_returns_masked_aadhaar(): void
    {
        $memo = $this->memo($this->contract, 'XXXX XXXX 0123', withStaff: false);
        $staff = OutsourcedStaff::factory()->for($this->agency)->create([
            'employee_id' => '00123', 'name' => 'Identified Operator', 'aadhaar_number' => '000000000123',
        ]);
        $outsideStaff = OutsourcedStaff::factory()->create(['employee_id' => 'OTHER-EMP', 'aadhaar_number' => '000000000456']);
        $url = $this->createUrl().'/staff-lookup';
        foreach (['00123', '0000 0000 0123'] as $identifier) {
            $this->postJson($url, ['memo_id' => $memo->id, 'staff_identifier' => $identifier])
                ->assertOk()->assertJsonPath('staff_id', $staff->id)->assertJsonPath('employee_number', '00123')
                ->assertJsonPath('aadhaar', 'XXXX XXXX 0123')->assertDontSee('000000000123');
        }
        $this->postJson($url, ['memo_id' => $memo->id, 'staff_identifier' => 'OTHER-EMP'])
            ->assertOk()->assertJsonPath('staff_id', null)->assertDontSee('000000000456');
        $this->post($this->createUrl(), ['employee_details' => [$memo->id => ['staff_id' => $outsideStaff->id]]])
            ->assertSessionHasErrors("employee_details.{$memo->id}.staff_id");
        $this->assertDatabaseCount('recall_letters', 0);
        $this->post($this->createUrl(), ['employee_details' => [$memo->id => ['staff_id' => $staff->id]]])->assertRedirect('/recall-letters/1');
        $this->get('/recall-letters/1/print')->assertSee('Identified Operator')->assertSee('000000000123')->assertDontSee('XXXX XXXX');
    }

    public function test_partial_staff_record_supplies_existing_values_and_requires_its_missing_fields(): void
    {
        OutsourcedStaff::factory()->for($this->agency)->create([
            'employee_id' => '00123', 'name' => 'Master Operator', 'father_name' => null, 'aadhaar_number' => '000000000123',
        ]);
        $memo = $this->memo($this->contract, '00123');
        $this->post($this->createUrl())->assertSessionHasErrors("employee_details.{$memo->id}.father_name");
        $this->post($this->createUrl(), ['employee_details' => [$memo->id => ['father_name' => 'Completed Father', 'name' => 'Overridden Operator']]])
            ->assertRedirect('/recall-letters/1');
        $this->get('/recall-letters/1/print')->assertSee('Master Operator')->assertSee('Completed Father')->assertDontSee('Overridden Operator');
    }

    private function createUrl(?ServiceContract $contract = null): string
    {
        return '/recall-letters/contracts/'.($contract ?? $this->contract)->id;
    }

    private function contract(Contractor $agency, string $number, ?string $group = null, int $version = 1): ServiceContract
    {
        return ServiceContract::query()->create([
            'contract_group' => $group ?? (string) Str::ulid(), 'version' => $version, 'contractor_id' => $agency->id,
            'service_type' => SdmType::Ticketing, 'contract_number' => $number, 'title' => $number,
            'effective_from' => '2024-01-01', 'effective_to' => '2028-01-01', 'status' => 'published',
        ]);
    }

    private function memo(ServiceContract $contract, string $employee, string $assessmentStatus = 'approved', string $action = 'recall', ?string $approvedAt = null, bool $withStaff = true): ServiceDeficiencyMemo
    {
        if ($withStaff && ! OutsourcedStaff::query()->where('employee_id', $employee)->exists()) {
            OutsourcedStaff::factory()->create([
                'contractor_id' => $contract->contractor_id, 'employee_id' => $employee,
                'name' => 'Operator '.$employee, 'aadhaar_number' => fake()->unique()->numerify('9###########'),
            ]);
        }
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Ticketing, 'serial_number' => (string) Str::ulid(), 'station_id' => $this->station->id,
            'station_name' => $this->station->name, 'contractor_id' => $contract->contractor_id, 'service_contract_id' => $contract->id,
            'staff_name' => 'Operator '.$employee, 'employee_number' => $employee, 'incident_date' => '2026-12-01',
            'status' => MemoStatus::PendingPenaltyLetter, 'submitted_at' => now(),
        ]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value, 'proposed_by' => $this->issuer->id,
            'staff_action' => $action, 'status' => $assessmentStatus, 'proposed_total' => 100, 'approved_at' => $approvedAt,
        ]);

        return $memo;
    }
}
