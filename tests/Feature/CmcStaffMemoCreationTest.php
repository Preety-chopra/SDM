<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\LineSection;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CmcStaffMemoCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config()->set('sdm.require_contract_workflow', false);
    }

    public function test_cmc_staff_can_log_in_without_a_station_and_see_the_create_sidebar_link(): void
    {
        $user = $this->staff();

        $this->post(route('login'), ['username' => $user->name, 'password' => 'password'])
            ->assertSessionHasNoErrors()->assertSessionMissing('auth.station_id')
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('href="'.route('sdm-memos.create').'"', false)->assertSee('Create New SDM');
    }

    public function test_cmc_create_form_offers_lines_and_stations_without_a_login_station(): void
    {
        $station = $this->station('RED');
        $other = $this->station('BLUE');

        $response = $this->actingAs($this->staff())->get(route('sdm-memos.create'))
            ->assertOk()->assertSee('name="line_code"', false)->assertSee('name="station_id"', false)
            ->assertSee('Select line')->assertSee('Select station')->assertDontSee('name="station_manager_employee_number"', false)
            ->assertDontSee('Forwarding on submission')
            ->assertDontSee('I have received acknowledgement from outsourced staff/supervisor.')
            ->assertDontSee('name="outsourced_staff_acknowledged"', false);

        $this->assertSame([$other->id, $station->id], $response->viewData('issuanceStations')->modelKeys());
    }

    public function test_cmc_accounts_do_not_require_a_direct_station_assignment(): void
    {
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator);

        $this->actingAs($administrator)->get(route('users.create', UserRole::CmcStaff->value))
            ->assertOk()->assertViewHas('directStationRoleNames', fn (array $roles): bool => ! in_array(UserRole::CmcStaff->value, $roles, true));
    }

    public function test_cmc_staff_can_save_edit_and_submit_a_draft_for_a_selected_station(): void
    {
        $user = $this->staff();
        $oldStation = $this->station('RED');
        $station = $this->station('BLUE');
        $user->update(['station_id' => $oldStation->id]);
        $this->actingAs($user)->withSession(['auth.station_id' => $oldStation->id])
            ->post(route('sdm-memos.store'), ['service_type' => SdmType::Cfs->value, 'line_code' => 'RED', 'station_id' => $oldStation->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.created', 'actor_id' => $user->id, 'auditable_id' => $memo->id]);

        $this->post(route('sdm-memos.update', $memo), ['service_type' => SdmType::Cfs->value, 'line_code' => 'BLUE', 'station_id' => $station->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($station->id, $memo->fresh()->station_id);
        $this->get(route('sdm-memos.edit', $memo))->assertOk()->assertSee('data-line-code="BLUE"', false)
            ->assertDontSee('name="outsourced_staff_acknowledged"', false);
        $this->get(route('sdm-memos.index'))->assertOk()
            ->assertSee('href="'.route('sdm-memos.edit', $memo).'"', false);

        $this->post(route('sdm-memos.submit', $memo), $this->submission($station))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(MemoStatus::CmcScrutiny, $memo->fresh()->status);
        $this->assertDatabaseHas('service_deficiency_memos', ['id' => $memo->id, 'station_id' => $station->id, 'line_code' => 'BLUE', 'created_by' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.submitted', 'actor_id' => $user->id, 'auditable_id' => $memo->id]);
        $this->assertSame('SM-CMC-CREATE', $memo->fresh()->currentWorkflowStep->assigned_employee_number);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cmc_staff_can_create_and_submit_directly(bool $contractWorkflow): void
    {
        $user = $this->staff();
        $station = $this->station('RED');
        $data = $this->submission($station);
        config()->set('sdm.require_contract_workflow', $contractWorkflow);

        $this->actingAs($user)->post(route('sdm-memos.store-and-submit'), $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertDatabaseHas('service_deficiency_memos', ['created_by' => $user->id, 'station_id' => $station->id,
            'status' => MemoStatus::CmcScrutiny->value]);
        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(WorkflowStepType::CmcVerification, $memo->currentWorkflowStep->stage);
        $this->assertSame('SM-CMC-CREATE', $memo->currentWorkflowStep->assigned_employee_number);
    }

    public function test_cmc_staff_can_select_an_operational_line_section(): void
    {
        $station = $this->station('RED');
        $section = LineSection::query()->create(['line_id' => $station->line_id, 'code' => 'RED-A', 'name' => 'Red Section A', 'station_ids' => [$station->id], 'effective_from' => now()]);
        $station->update(['line_section_id' => $section->id]);

        $this->actingAs($this->staff())->post(route('sdm-memos.store'), ['service_type' => SdmType::Cfs->value, 'line_code' => 'RED-A', 'station_id' => $station->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('service_deficiency_memos', ['station_id' => $station->id, 'line_code' => 'RED-A']);
    }

    #[TestWith(['missing_line'])]
    #[TestWith(['missing_station'])]
    #[TestWith(['wrong_line'])]
    #[TestWith(['inactive_station'])]
    #[TestWith(['inactive_line'])]
    public function test_cmc_location_selection_is_validated(string $case): void
    {
        $station = $this->station('RED');
        $data = ['service_type' => SdmType::Cfs->value, 'line_code' => 'RED', 'station_id' => $station->id];
        $field = 'station_id';
        if ($case === 'missing_line') {
            unset($data['line_code']);
            $field = 'line_code';
        } elseif ($case === 'missing_station') {
            unset($data['station_id']);
        } elseif ($case === 'wrong_line') {
            $this->station('BLUE');
            $data['line_code'] = 'BLUE';
        } elseif ($case === 'inactive_station') {
            $station->update(['is_active' => false]);
        } else {
            $station->metroLine->update(['is_active' => false]);
        }

        $this->actingAs($this->staff())->post(route('sdm-memos.store'), $data)->assertSessionHasErrors($field);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.created']);
    }

    public function test_cmc_staff_cannot_edit_another_creators_draft(): void
    {
        $station = $this->station('RED');
        $this->actingAs($this->staff())->post(route('sdm-memos.store'), ['service_type' => SdmType::Cfs->value, 'line_code' => 'RED', 'station_id' => $station->id])
            ->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();

        $this->actingAs($this->staff())->get(route('sdm-memos.edit', $memo))->assertForbidden();
    }

    public function test_upgrade_grants_creation_permissions_without_removing_existing_permissions_and_audits_once(): void
    {
        $user = $this->staff();
        $role = Role::findByName(UserRole::CmcStaff->value);
        $permissions = [UserPermission::CreateMemos->value, UserPermission::ViewOwnMemos->value, UserPermission::UpdateOwnDraftMemos->value, UserPermission::SubmitOwnDraftMemos->value];
        $role->revokePermissionTo($permissions);
        $paths = glob(database_path('migrations/*_grant_memo_creation_permissions_to_cmc_staff.php'));
        $this->assertCount(1, $paths);
        $migration = require $paths[0];

        $migration->up();
        $migration->up();

        $this->assertTrue($user->fresh()->can('create', ServiceDeficiencyMemo::class));
        $this->assertTrue($user->fresh()->can(UserPermission::AssessMemos->value));
        $this->assertSame(1, AuditLog::query()->where('event', 'role.cmc_staff.memo_creation_granted')->count());
        $audit = AuditLog::query()->where('event', 'role.cmc_staff.memo_creation_granted')->sole();
        $this->assertEqualsCanonicalizing($permissions, array_values(array_diff($audit->after_values['permissions'], $audit->before_values['permissions'])));
    }

    private function staff(): User
    {
        $user = User::factory()->create(['station_id' => null]);
        $user->assignRole(UserRole::CmcStaff);

        return $user;
    }

    private function station(string $code): Station
    {
        $line = Line::query()->create(['code' => $code, 'name' => $code.' Line', 'is_active' => true]);

        return Station::query()->create(['code' => $code.'-01', 'name' => $code.' Station', 'line_id' => $line->id, 'is_active' => true]);
    }

    private function submission(Station $station): array
    {
        foreach ([UserRole::CmcTeamLead, UserRole::ManagerOperations, UserRole::DeputyGeneralManager] as $role) {
            $user = User::factory()->create(['employee_number' => $role === UserRole::CmcTeamLead ? 'SM-CMC-CREATE' : $role->value]);
            $user->assignRole($role);
        }

        $contractor = Contractor::factory()->create();
        ServiceContract::query()->create([
            'contract_group' => 'cmc-creation', 'version' => 1, 'contractor_id' => $contractor->id,
            'line_id' => $station->line_id, 'station_id' => $station->id, 'service_type' => SdmType::Cfs,
            'contract_number' => 'CMC-CREATE', 'title' => 'CMC creation contract',
            'effective_from' => '2026-01-01', 'effective_to' => '2027-12-31', 'status' => 'published',
        ]);

        return [
            'service_type' => SdmType::Cfs->value, 'line_code' => $station->metroLine->code, 'station_id' => $station->id,
            'contractor_id' => $contractor->id,
            'incident_date' => '2026-12-15', 'incident_time' => '14:25',
            'staff_name' => 'Outsourced Staff', 'employee_number' => 'CMC-STAFF-001',
            'deficiencies' => [DeficiencyType::DressCode->value],
        ];
    }
}
