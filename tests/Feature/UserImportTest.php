<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Designation;
use App\Models\User;
use App\Services\UserImportService;
use Database\Seeders\DesignationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class UserImportTest extends TestCase
{
    use RefreshDatabase;

    private array $workbooks = [];

    protected function tearDown(): void
    {
        foreach ($this->workbooks as $path) {
            unlink($path);
        }

        parent::tearDown();
    }

    public function test_import_creates_clean_unique_usernames_requested_passwords_roles_and_designations(): void
    {
        $actor = $this->administrator();
        $this->seed(DesignationSeeder::class);
        $path = $this->workbook([
            ['  Amit   Kumar* * ', 'Station Controller', '001234', 'Sr CRA'],
            ['Amit Kumar', 'Station Manager', '1235', 'Sr. SM/LS'],
            ['Line User', 'Line Manager', '1236', 'Manager'],
            ['CMC User', 'DGM/CMC', '1237', 'DGM'],
            ['CRA User', 'Station Controller', '1238', 'Sr.CRA'],
        ]);

        $this->artisan('users:import', ['file' => $path, '--actor' => $actor->id])
            ->expectsOutput('Import complete: 5 new users; 0 existing employee numbers skipped; 2 new designations.')
            ->assertSuccessful();

        $user = User::query()->where('employee_number', '001234')->sole();
        $this->assertSame('Amit Kumar 001234', $user->name);
        $this->assertTrue(Hash::check('Dmrc@001234', $user->password));
        $this->assertSame(['station_controller'], $user->getRoleNames()->all());
        $this->assertSame('Sr. CRA', $user->designation);
        $this->assertTrue($user->is_enabled);
        $this->assertNull($user->email);
        $this->assertNull($user->station_id);
        $this->assertDatabaseHas('users', ['name' => 'Amit Kumar 1235', 'designation' => 'Sr. SM/LS']);
        $this->assertDatabaseHas('users', ['name' => 'Line User 1236', 'designation' => 'MGR']);
        $this->assertSame(['assistant_manager'], User::query()->where('employee_number', '1236')->sole()->getRoleNames()->all());
        $this->assertSame(['deputy_general_manager'], User::query()->where('employee_number', '1237')->sole()->getRoleNames()->all());
        $this->assertSame(['station_manager'], User::query()->where('employee_number', '1235')->sole()->getRoleNames()->all());
        $this->assertDatabaseHas('users', ['name' => 'CRA User 1238', 'designation' => 'Sr. CRA']);
        $this->assertDatabaseCount('designations', 7);
        $this->assertSame(5, AuditLog::query()->where('event', 'user.created')->count());
        $audit = AuditLog::query()->where('event', 'user.created')->where('auditable_id', $user->id)->sole();
        $this->assertSame($actor->id, $audit->actor_id);
        $this->assertSame(['station_controller'], $audit->after_values['roles']);
        $this->assertStringNotContainsString('password', json_encode($audit->after_values));
        $this->assertStringNotContainsString('Dmrc@', json_encode($audit->after_values));
        $this->assertStringNotContainsString($user->password, json_encode($audit->after_values));
        $this->assertSame(2, AuditLog::query()->where('event', 'designation.created')->count());
    }

    public function test_dry_run_validates_and_counts_without_creating_users_designations_or_audits(): void
    {
        $actor = $this->administrator();

        $this->artisan('users:import', ['file' => $this->workbook([['Test User', 'Station Controller', '1234', 'Sr. CRA']]), '--actor' => $actor->id, '--dry-run' => true])
            ->expectsOutput('Dry run: 1 new users; 0 existing employee numbers skipped; 1 new designations.')
            ->assertSuccessful();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('designations', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_rerun_preserves_existing_account_password_role_and_status(): void
    {
        $actor = $this->administrator();
        $path = $this->workbook([['Test User', 'Station Controller', '1234', 'Sr. CRA']]);
        $service = app(UserImportService::class);
        $service->import($path, $actor);
        $user = User::query()->where('employee_number', '1234')->sole();
        $user->update(['name' => 'Maintained name', 'password' => 'Changed-password!', 'is_enabled' => false]);
        $user->syncRoles([UserRole::StationManager->value]);
        $hash = $user->password;

        $result = $service->import($path, $actor);

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame('Maintained name', $user->refresh()->name);
        $this->assertSame($hash, $user->password);
        $this->assertFalse($user->is_enabled);
        $this->assertSame(['station_manager'], $user->getRoleNames()->all());
        $this->assertSame(1, AuditLog::query()->where('event', 'user.created')->count());
        $this->assertDatabaseCount('designations', 1);
    }

    #[TestWith(['Unknown Role', '1235', 'Sr. CRA', 'unmapped role'])]
    #[TestWith(['Administrator', '1235', 'Sr. CRA', 'unmapped role'])]
    #[TestWith(['Station Controller', '12.5', 'Sr. CRA', 'employee number'])]
    #[TestWith(['Station Controller', '', 'Sr. CRA', 'employee number'])]
    #[TestWith(['Station Controller', '1235', '', 'designation'])]
    public function test_invalid_later_rows_stop_the_whole_import(string $role, string $employee, string $designation, string $error): void
    {
        $actor = $this->administrator();
        $path = $this->workbook([['First User', 'Station Controller', '1234', 'Sr. CRA'], ['Other User', $role, $employee, $designation]]);

        $this->artisan('users:import', ['file' => $path, '--actor' => $actor->id])
            ->expectsOutputToContain($error)->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('designations', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_duplicate_employee_numbers_in_the_workbook_abort_without_writes(): void
    {
        $actor = $this->administrator();
        $path = $this->workbook([['First User', 'Station Controller', '1234', 'Sr. CRA'], ['Second User', 'Station Manager', '1234', 'SM/LS']]);

        $this->artisan('users:import', ['file' => $path, '--actor' => $actor->id])
            ->expectsOutputToContain('Row 3: duplicate employee number')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('designations', 0);
    }

    public function test_existing_username_collision_does_not_overwrite_an_account(): void
    {
        $actor = $this->administrator();
        User::factory()->create(['name' => 'Test User 1234', 'employee_number' => '9999']);

        $this->artisan('users:import', ['file' => $this->workbook([['Test User', 'Station Controller', '1234', 'Sr. CRA']]), '--actor' => $actor->id])
            ->expectsOutputToContain('Row 2: username already exists')->assertFailed();

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseMissing('users', ['employee_number' => '1234']);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_inactive_designations_are_not_reactivated(): void
    {
        $actor = $this->administrator();
        Designation::query()->create(['code' => 'Sr. CRA', 'name' => 'Senior CRA', 'is_active' => false]);

        $this->artisan('users:import', ['file' => $this->workbook([['Test User', 'Station Controller', '1234', 'Sr CRA']]), '--actor' => $actor->id])
            ->expectsOutputToContain('inactive designation')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('designations', ['code' => 'Sr. CRA', 'is_active' => false]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_missing_station_controller_role_aborts_without_creating_a_different_role(): void
    {
        $actor = $this->administrator();
        Role::findByName('station_controller')->delete();

        $this->artisan('users:import', ['file' => $this->workbook([['Test User', 'Station Controller', '1234', 'Sr. CRA']]), '--actor' => $actor->id])
            ->expectsOutputToContain('station_controller')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('designations', 0);
    }

    #[TestWith(['missing'])]
    #[TestWith(['disabled'])]
    #[TestWith(['unauthorized'])]
    public function test_command_requires_an_enabled_authorized_actor(string $state): void
    {
        $actor = $this->administrator();
        if ($state === 'disabled') {
            $actor->update(['is_enabled' => false]);
        } elseif ($state === 'unauthorized') {
            $actor->syncRoles([UserRole::StationManager->value]);
        }

        $this->artisan('users:import', ['file' => 'unused.xlsx', '--actor' => $state === 'missing' ? null : $actor->id])
            ->expectsOutput('Specify an enabled --actor user with user creation and role management permissions.')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_bad_headers_and_formulas_are_rejected(): void
    {
        $actor = $this->administrator();

        $this->artisan('users:import', ['file' => $this->workbook([['Test', 'Station Controller', '1234', 'CRA']], ['Name', 'Role', 'Wrong', 'Designation']), '--actor' => $actor->id])
            ->expectsOutputToContain('headings')->assertFailed();
        $this->artisan('users:import', ['file' => $this->workbook([['=1+1', 'Station Controller', '1234', 'CRA']], formula: true), '--actor' => $actor->id])
            ->expectsOutputToContain('formulas')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_audit_failure_rolls_back_users_role_links_and_new_designations(): void
    {
        $actor = $this->administrator();
        $path = $this->workbook([['First User', 'Station Controller', '1234', 'CRA'], ['Second User', 'Station Manager', '1235', 'SM/LS']]);
        $dispatcher = AuditLog::getEventDispatcher();
        AuditLog::setEventDispatcher(clone $dispatcher);
        $count = 0;
        AuditLog::creating(function (AuditLog $log) use (&$count): void {
            if ($log->event === 'user.created' && ++$count === 2) {
                throw new RuntimeException('Audit storage unavailable.');
            }
        });

        try {
            app(UserImportService::class)->import($path, $actor);
            $this->fail('Import should fail when audit storage fails.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable.', $exception->getMessage());
        } finally {
            AuditLog::setEventDispatcher($dispatcher);
        }

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('model_has_roles', 1);
        $this->assertDatabaseCount('designations', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_designation_aliases_reuse_existing_codes_and_case_variants_share_one_new_code(): void
    {
        $actor = $this->administrator();
        Designation::query()->create(['code' => 'Sr. Hd. CRA', 'name' => 'Senior Head Customer Relations Assistant', 'is_active' => true]);
        $path = $this->workbook([
            ['Head User', 'Station Controller', '1234', 'Sr. Head  CRA'],
            ['First User', 'Station Controller', '1235', 'SC/TO'],
            ['Second User', 'Station Controller', '1236', 'sc/to'],
        ]);

        $this->artisan('users:import', ['file' => $path, '--actor' => $actor->id])->assertSuccessful();

        $this->assertDatabaseHas('users', ['employee_number' => '1234', 'designation' => 'Sr. Hd. CRA']);
        $this->assertDatabaseHas('users', ['employee_number' => '1235', 'designation' => 'SC/TO']);
        $this->assertDatabaseHas('users', ['employee_number' => '1236', 'designation' => 'SC/TO']);
        $this->assertDatabaseCount('designations', 2);
    }

    public function test_missing_and_empty_workbooks_fail_without_writes(): void
    {
        $actor = $this->administrator();

        $this->artisan('users:import', ['file' => '/missing-users.xlsx', '--actor' => $actor->id])
            ->expectsOutputToContain('readable XLSX file')->assertFailed();
        $this->artisan('users:import', ['file' => $this->workbook([]), '--actor' => $actor->id])
            ->expectsOutputToContain('no user records')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('designations', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    #[TestWith(['users.create'])]
    #[TestWith(['roles.manage'])]
    public function test_both_import_permissions_are_required(string $permission): void
    {
        $actor = $this->administrator();
        Role::findOrCreate('limited_importer')->givePermissionTo($permission);
        $actor->syncRoles(['limited_importer']);

        $this->artisan('users:import', ['file' => 'unused.xlsx', '--actor' => $actor->id])
            ->expectsOutputToContain('user creation and role management permissions')->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_first_worksheet_relationships_shared_strings_and_numeric_employee_cells_are_read(): void
    {
        $actor = $this->administrator();
        $path = $this->workbook([]);
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Users" sheetId="7" r:id="rId7"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId7" Target="worksheets/users.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><r><t>Shared </t></r><r><t>User*</t></r></si></sst>');
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheet = str_replace('</sheetData>', '<row r="2"><c r="A2" t="s"><v>0</v></c><c r="B2" t="inlineStr"><is><t>Station Controller</t></is></c><c r="C2"><v>1234</v></c><c r="D2" t="inlineStr"><is><t>CRA</t></is></c></row></sheetData>', $sheet);
        $zip->addFromString('xl/worksheets/users.xml', $sheet);
        $zip->close();

        $this->artisan('users:import', ['file' => $path, '--actor' => $actor->id])->assertSuccessful();

        $this->assertDatabaseHas('users', ['name' => 'Shared User 1234', 'employee_number' => '1234']);
    }

    #[TestWith(['***', '1234', 'name'])]
    #[TestWith(['Bad/User', '1234', 'name'])]
    #[TestWith(['Test User', '1234567890123456789012345678901234567890123456789012345678901234567890', 'employee number'])]
    public function test_invalid_names_and_password_length_limits_fail_without_writes(string $name, string $employee, string $error): void
    {
        $actor = $this->administrator();

        $this->artisan('users:import', ['file' => $this->workbook([[$name, 'Station Controller', $employee, 'CRA']]), '--actor' => $actor->id])
            ->expectsOutputToContain($error)->assertFailed();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('designations', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    private function administrator(): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Role::findOrCreate('station_controller', 'web')->syncPermissions(Role::findByName('station')->permissions);
        $actor = User::factory()->create();
        $actor->assignRole(UserRole::Administrator->value);

        return $actor;
    }

    private function workbook(array $rows, array $headers = ['Name', 'Role', 'Employee Number', 'Designation'], bool $formula = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'users-import-');
        $this->workbooks[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ([$headers, ...$rows] as $index => $values) {
            $number = $index + 1;
            $xml .= '<row r="'.$number.'">';
            foreach ($values as $column => $value) {
                $reference = chr(65 + $column).$number;
                $xml .= $formula && $index === 1 && $column === 0
                    ? '<c r="'.$reference.'"><f>1+1</f><v>2</v></c>'
                    : '<c r="'.$reference.'" t="inlineStr"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $zip->close();

        return $path;
    }
}
