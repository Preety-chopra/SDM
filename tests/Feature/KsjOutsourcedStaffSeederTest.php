<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\OutsourcedStaff;
use Database\Seeders\KsjOutsourcedStaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\TestCase;

class KsjOutsourcedStaffSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_both_lists_once_and_preserves_existing_staff(): void
    {
        $ksj = Contractor::factory()->create(['name' => 'KSJ Dynamic Security Private Limited']);
        $existing = OutsourcedStaff::factory()->create([
            'employee_id' => 'EXISTING', 'aadhaar_number' => '111122223333',
        ])->refresh();
        Storage::fake('local');
        $this->workbook();

        $this->seed(KsjOutsourcedStaffSeeder::class);
        $this->seed(KsjOutsourcedStaffSeeder::class);

        $latest = OutsourcedStaff::query()->where('employee_id', 'BOTH/KSJ')->sole();
        $this->assertSame($ksj->id, $latest->contractor_id);
        $this->assertSame('Latest Name', $latest->name);
        $this->assertSame('Operator', $latest->designation);
        $this->assertSame('0002/P', $latest->entry_permit_number);
        $this->assertSame('YES', $latest->verification_status);
        $this->assertSame('1990-02-03', $latest->date_of_birth->toDateString());
        $this->assertSame('012345678901', $latest->aadhaar_number);
        $this->assertTrue($latest->is_active);
        $older = OutsourcedStaff::query()->where('employee_id', 'OLDER/KSJ')->sole();
        $this->assertSame($ksj->id, $older->contractor_id);
        $this->assertSame('SUP', $older->designation);
        $this->assertSame('0001/P', $older->entry_permit_number);
        $this->assertNull($older->date_of_birth);
        $this->assertNull($older->verification_status);
        $this->assertDatabaseHas('outsourced_staff', ['employee_id' => 'NEW/KSJ', 'contractor_id' => $ksj->id]);
        $this->assertSame($existing->getAttributes(), $existing->fresh()->getAttributes());
        $this->assertDatabaseCount('outsourced_staff', 4);
        $this->assertDatabaseCount('audit_logs', 3);
        $this->assertArrayNotHasKey('aadhaar_number', AuditLog::query()->firstOrFail()->after_values);
    }

    public function test_reports_missing_private_workbook(): void
    {
        Storage::fake('local');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('KSJ Outsources staff details.xlsx');
        $this->seed(KsjOutsourcedStaffSeeder::class);
    }

    private function workbook(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Authorisation (List 15)')->fromArray([
            ['KSJ Authorization List-15 Dated: 04.04.2026'],
            ['Sl No.', 'Emp ID', 'Designation', 'Name', "Father's Name/ Husband's Name", 'DD', 'MM', 'YY', 'Adhaar card no.', 'Mobile No.', 'Category', 'Gender', 'Entry Permit Card No.', 'Competency / Certificate Card No.'],
            [1, 'BOTH/KSJ', 'SUP', 'Older Name', 'Parent', 3, 2, 1990, '012345678901', '1234567890', 'GEN', 'MALE', '0001/P', 'UNDER PROCESS'],
            [2, 'OLDER/KSJ', 'SUP', 'Older Employee', 'Parent', 31, 2, 1990, '222233334444', '1234567890', 'GEN', 'MALE', '0001/P', 'UNDER PROCESS'],
            [3, 'CONFLICT-OLD/KSJ', 'SUP', 'Conflicting Employee', 'Parent', 3, 2, 1990, '555566667777', '1234567890', 'GEN', 'MALE', '0001/P', 'UNDER PROCESS'],
            ['S.NO', 'Emp ID', 'Designation', 'Name', 'Mobile No.', 'Reporting Station', null, null, null, 'Controlling Area', null, null, null, 'Shift Timing'],
            [1, 'OLDER/KSJ', 'SUP', 'Older Employee', '1234567890', 'Station', null, null, null, 'Area', null, null, null, 'Day'],
        ], null, 'A1', true);
        $book->createSheet()->setTitle('Authorization (List-22)')->fromArray([
            ['Emp ID', 'Name', "Father's Name/ Husband's Name", 'DD', 'MM', 'YYYY', 'Adhaar Card No.', 'Category', 'Gender', 'Rank', 'Entry Permit Card No.', 'Police Verification Status', 'CONTRACTOR AGENCY'],
            ['BOTH/KSJ', 'Latest Name', 'Parent', 3, 2, 1990, '012345678901', 'GEN', 'MALE', 'Operator', '0002/P', 'YES', 'KSJ'],
            ['NEW/KSJ', 'New Employee', 'Parent', 3, 2, 1990, '444455556666', 'GEN', 'MALE', 'Operator', '0002/P', 'YES', 'KSJ'],
            ['CONFLICT-NEW/KSJ', 'Conflicting Employee', 'Parent', 3, 2, 1990, '555566667777', 'GEN', 'MALE', 'Operator', '0002/P', 'YES', 'KSJ'],
            ['GLOBAL/KSJ', 'Existing Employee', 'Parent', 3, 2, 1990, '111122223333', 'GEN', 'MALE', 'Operator', '0002/P', 'YES', 'KSJ'],
        ], null, 'A1', true);

        Storage::disk('local')->makeDirectory('seed-data/contractor-staff');
        (new Xlsx($book))->save(Storage::disk('local')->path('seed-data/contractor-staff/KSJ Outsources staff details.xlsx'));
        $book->disconnectWorksheets();
    }
}
