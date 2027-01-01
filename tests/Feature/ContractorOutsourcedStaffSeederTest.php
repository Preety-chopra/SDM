<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\OutsourcedStaff;
use App\Services\ContractorOutsourcedStaffSeedService;
use Database\Seeders\ContractorOutsourcedStaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class ContractorOutsourcedStaffSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_new_staff_and_skips_either_existing_identifier_globally_on_reruns(): void
    {
        $awpo = Contractor::factory()->create(['name' => 'Army Welfare Placement Organisation']);
        $bimla = Contractor::factory()->create(['name' => 'Bimla Enterprises']);
        $existing = OutsourcedStaff::factory()->for($bimla)->create([
            'employee_id' => 'Old-1', 'aadhaar_number' => '1111 2222-3333', 'is_active' => false,
        ])->refresh();
        Storage::fake('local');
        $files = [$this->awpo([
            $this->row('old-1', '999999999999'),
            $this->row('Other-1', '1111-2222 3333'),
            $this->row('New-1', '0123-4567 8901'),
            $this->row('New-2', 'invalid'),
        ])];

        $service = app(ContractorOutsourcedStaffSeedService::class);
        $result = $service->seed($files);
        $rerun = $service->seed($files);

        $this->assertSame(2, $result['created']);
        $this->assertSame(2, $result['skipped']);
        $this->assertSame(1, $result['invalid_aadhaar']);
        $this->assertSame(0, $rerun['created']);
        $this->assertSame(4, $rerun['skipped']);
        $this->assertSame($existing->getAttributes(), $existing->fresh()->getAttributes());
        $staff = OutsourcedStaff::query()->where('employee_id', 'New-1')->sole();
        $this->assertSame($awpo->id, $staff->contractor_id);
        $this->assertSame('012345678901', $staff->aadhaar_number);
        $this->assertSame('1990-02-03', $staff->date_of_birth->toDateString());
        $this->assertNull(OutsourcedStaff::query()->where('employee_id', 'New-2')->sole()->aadhaar_number);
        $this->assertDatabaseCount('outsourced_staff', 3);
        $this->assertDatabaseCount('audit_logs', 2);
        $this->assertArrayNotHasKey('aadhaar_number', AuditLog::query()->firstOrFail()->after_values);
    }

    public function test_skips_unresolved_cross_contractor_conflicts_and_imports_an_identical_duplicate_once(): void
    {
        Contractor::factory()->create(['name' => 'Army Welfare Placement Organisation']);
        Contractor::factory()->create(['name' => 'Bimla Enterprises']);
        Storage::fake('local');
        $files = [
            $this->awpo([$this->row('A1', '1234 5678 9012'), $this->row('A2', '333344445555'), $this->row('A2', '3333-4444-5555')]),
            $this->bimla([$this->row('B1', '123456789012', 'Bimla Enterprises')]),
        ];

        $result = app(ContractorOutsourcedStaffSeedService::class)->seed($files);

        $this->assertSame(1, $result['created']);
        $this->assertSame(3, $result['skipped']);
        $this->assertSame(2, $result['conflicts']);
        $this->assertDatabaseHas('outsourced_staff', ['employee_id' => 'A2']);
        $this->assertDatabaseCount('outsourced_staff', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_resolves_existing_contractors_by_the_workbook_agency_name(): void
    {
        $awpo = Contractor::factory()->create(['name' => 'AWPO']);
        $kore = Contractor::factory()->create(['name' => 'KORE']);
        Storage::fake('local');
        $files = [
            $this->awpo([$this->row('A1', '123456789012')]),
            $this->workbook('Outsourced KORE Staff.xlsx', ['Employee ID', 'Name of Employee', 'Father’s Name', 'DD', 'MM', 'YYYY', 'Aadhar No.', 'Category', 'Gender', 'Designation', 'EPC Card No. (Validity Date)', 'Competency Card No. (Not Applicable For TOM)', 'CONTRACTOR AGENCY'], [
                $this->row('K1', '333344445555', 'KORE'),
            ]),
        ];

        $result = app(ContractorOutsourcedStaffSeedService::class)->seed($files);

        $this->assertSame(2, $result['created']);
        $this->assertDatabaseHas('outsourced_staff', ['employee_id' => 'A1', 'contractor_id' => $awpo->id]);
        $this->assertDatabaseHas('outsourced_staff', ['employee_id' => 'K1', 'contractor_id' => $kore->id]);
        $this->assertDatabaseCount('contractors', 2);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_resolves_combined_awpo_name_without_using_it_for_cyclops_cfa_staff(): void
    {
        $awpo = Contractor::factory()->create([
            'name' => 'AWPO/Cyclops', 'code' => 'Army Welfare Placement Organisation/Cyclops',
        ]);
        $cyclops = Contractor::factory()->create(['name' => 'Cyclops Security and Allied Services Pvt. Ltd.']);
        Storage::fake('local');
        $files = [
            $this->awpo([$this->row('A1', '123456789012')]),
            $this->workbook('Outsourced Cyclops CFA Staff.xlsx', ['Emp ID', 'Name', "Father's Name/Husband's Name", 'DD', 'MM', 'YYYY', 'AADHAR NO', 'CATEGORY', 'Gender', '', "Entry Permit\nCard No.", 'VERIFICATION STATUS', 'Police Verification Status'], [
                $this->row('C1', '333344445555', 'Cyclops'),
            ]),
        ];

        $result = app(ContractorOutsourcedStaffSeedService::class)->seed($files);

        $this->assertSame(2, $result['created']);
        $this->assertDatabaseHas('outsourced_staff', ['employee_id' => 'A1', 'contractor_id' => $awpo->id]);
        $this->assertDatabaseHas('outsourced_staff', ['employee_id' => 'C1', 'contractor_id' => $cyclops->id]);
        $this->assertDatabaseCount('contractors', 2);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_holds_repeated_employee_numbers_with_different_aadhaar_and_ignores_kore_competency_numbers(): void
    {
        Contractor::factory()->create(['name' => 'Army Welfare Placement Organisation']);
        $kore = Contractor::factory()->create(['name' => 'Kore Security Services']);
        Storage::fake('local');
        $files = [
            $this->awpo([$this->row('A1', '123456789012'), $this->row('a1', '123456789013')]),
            $this->workbook('Outsourced KORE Staff.xlsx', ['Employee ID', 'Name of Employee', 'Father’s Name', 'DD', 'MM', 'YYYY', 'Aadhar No.', 'Category', 'Gender', 'Designation', 'EPC Card No. (Validity Date)', 'Competency Card No. (Not Applicable For TOM)', 'CONTRACTOR AGENCY'], [
                array_replace($this->row('K1', '333344445555', 'KORE'), [11 => 'CC-001']),
            ]),
        ];

        $result = app(ContractorOutsourcedStaffSeedService::class)->seed($files);

        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['conflicts']);
        $staff = OutsourcedStaff::query()->sole();
        $this->assertSame('K1', $staff->employee_id);
        $this->assertSame($kore->id, $staff->contractor_id);
        $this->assertNull($staff->verification_status);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_does_not_partially_import_when_a_later_workbook_is_invalid(): void
    {
        Contractor::factory()->create(['name' => 'Army Welfare Placement Organisation']);
        Contractor::factory()->create(['name' => 'Bimla Enterprises']);
        Storage::fake('local');
        $files = [$this->awpo([$this->row('A1', '123456789012')]), $this->bimla([$this->row('B1', '333344445555', 'Unexpected agency')])];

        try {
            app(ContractorOutsourcedStaffSeedService::class)->seed($files);
            $this->fail('The invalid workbook must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->assertDatabaseCount('outsourced_staff', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_standalone_seeder_reports_missing_private_workbooks(): void
    {
        Storage::fake('local');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('seed-data/contractor-staff/');
        $this->seed(ContractorOutsourcedStaffSeeder::class);
    }

    private function row(string $id, string $aadhaar, string $agency = 'AWPO'): array
    {
        return [$id, 'Employee', 'Parent', '3', '2', '1990', $aadhaar, 'GEN', 'MALE', 'Operator', '0001/P', 'YES', $agency];
    }

    private function awpo(array $rows): string
    {
        return $this->workbook('Outsourced AWPO Staff.xlsx', ['REG. NO.', 'NAME', "FATHER'S NAME", 'DAY', 'MONTH', 'YEAR', 'AADHAAR NO.', 'CATEGORY', 'GENDER', 'DESG.', 'EXISTING EPC NO.', 'VERIFICATION STATUS', 'CONTRACTOR AGENCY'], $rows);
    }

    private function bimla(array $rows): string
    {
        return $this->workbook('Outsourced Bimla Staff.xlsx', ['EMP ID', 'Name of Employee', "Father's/Husband's Name", 'DD', 'MM', 'YY', 'Aadhaar No.', 'Category', 'Gender', 'Desig.', 'Entry Permit Card No.', 'VERIFICATION STATUS', 'CONTRACTOR AGENCY'], $rows);
    }

    private function workbook(string $filename, array $headers, array $rows): string
    {
        $path = Storage::disk('local')->path($filename);
        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ([$headers, ...$rows] as $index => $values) {
            $number = $index + 1;
            $sheet .= '<row r="'.$number.'">';
            foreach ($values as $column => $value) {
                $sheet .= '<c r="'.chr(65 + $column).$number.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet.'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }
}
