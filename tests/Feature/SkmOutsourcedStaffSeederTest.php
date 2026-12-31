<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\OutsourcedStaff;
use Database\Seeders\SkmOutsourcedStaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

class SkmOutsourcedStaffSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_updates_skm_staff_and_inserts_new_staff_without_losing_missing_fields(): void
    {
        $contractor = Contractor::factory()->create(['name' => 'SKM Contractor & Services Pvt. Ltd.']);
        $existing = OutsourcedStaff::factory()->for($contractor)->create([
            'employee_id' => '900001', 'entry_permit_number' => '00123/P',
            'verification_status' => 'YES', 'is_active' => false,
        ]);
        $unlisted = OutsourcedStaff::factory()->for($contractor)->create(['employee_id' => '900003'])->refresh();
        $other = OutsourcedStaff::factory()->create(['employee_id' => '900004'])->refresh();
        $this->workbook([$this->row(), $this->row('900002')]);

        $this->seed(SkmOutsourcedStaffSeeder::class);
        $this->seed(SkmOutsourcedStaffSeeder::class);

        $existing->refresh();
        $this->assertSame('Updated employee', $existing->name);
        $this->assertSame('Updated parent', $existing->father_name);
        $this->assertSame('1991-02-03', $existing->date_of_birth->toDateString());
        $this->assertSame('012345678901', $existing->aadhaar_number);
        $this->assertSame('00123/P', $existing->entry_permit_number);
        $this->assertSame('YES', $existing->verification_status);
        $this->assertFalse($existing->is_active);
        $new = OutsourcedStaff::query()->where('employee_id', '900002')->sole();
        $this->assertSame($contractor->id, $new->contractor_id);
        $this->assertTrue($new->is_active);
        $this->assertNull($new->entry_permit_number);
        $this->assertNull($new->verification_status);
        $this->assertSame($unlisted->getAttributes(), $unlisted->fresh()->getAttributes());
        $this->assertSame($other->getAttributes(), $other->fresh()->getAttributes());
        $this->assertDatabaseCount('outsourced_staff', 4);
        $this->assertDatabaseCount('audit_logs', 2);
        $audit = AuditLog::query()->where('auditable_id', $existing->id)->sole();
        $this->assertSame('outsourced_staff.updated', $audit->event);
        $this->assertNull($audit->actor_id);
        $this->assertArrayNotHasKey('aadhaar_number', $audit->after_values);
        $this->assertArrayNotHasKey('name', $audit->after_values);
    }

    public function test_rolls_back_when_employee_id_belongs_to_another_contractor(): void
    {
        Contractor::factory()->create(['name' => 'SKM Contractor & Services Pvt. Ltd.']);
        $other = OutsourcedStaff::factory()->create(['employee_id' => '900002'])->refresh();
        $this->workbook([$this->row(), $this->row('900002')]);

        try {
            $this->seed(SkmOutsourcedStaffSeeder::class);
            $this->fail('A conflicting employee ID must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }

        $this->assertDatabaseCount('outsourced_staff', 1);
        $this->assertSame($other->getAttributes(), $other->fresh()->getAttributes());
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_rejects_duplicate_ids_and_non_skm_rows(): void
    {
        Contractor::factory()->create(['name' => 'SKM Contractor & Services Pvt. Ltd.']);

        foreach ([$this->row(), [...$this->row('900002'), 12 => 'JMD']] as $invalidRow) {
            $this->workbook([$this->row(), $invalidRow]);

            try {
                $this->seed(SkmOutsourcedStaffSeeder::class);
                $this->fail('Invalid workbook must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('file', $exception->errors());
            }
            $this->assertDatabaseCount('outsourced_staff', 0);
            $this->assertDatabaseCount('audit_logs', 0);
        }
    }

    private function row(string $employeeId = '900001'): array
    {
        return [$employeeId, 'Updated employee', 'Updated parent', '3', '2', '1991', '0123 4567 8901', 'GEN', 'MALE', 'SUPERVISOR', '', '', ''];
    }

    private function workbook(array $rows): void
    {
        array_unshift($rows, ['EMP ID', 'NAME OF EMPLOYEE', "FATHER'S NAME OF EMPLOYEE", 'DATE', 'MONTH', 'YEAR', 'ADHAR NUMBER OF EMPLOYEE', 'CATEGORY', 'GENDER OF EMPLOYEE', 'DESIGNATION OF EMPLOYEE', 'ENTRY PERMIT CARD NUMBER', 'VERIFICATION STATUS', 'CONTRACTOR AGENCY']);
        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $index => $row) {
            $sheet .= '<row r="'.($index + 1).'">';
            foreach ($row as $column => $value) {
                $sheet .= '<c r="'.chr(65 + $column).($index + 1).'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';

        $disk = Storage::fake('local');
        $disk->makeDirectory('seed-data');
        $zip = new ZipArchive;
        $zip->open($disk->path('seed-data/skm-outsourced-staff.xlsx'), ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
    }
}
