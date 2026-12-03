<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Line;
use App\Models\LineSection;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LineDropdownOrderingTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['sdm-memos.index', []])]
    #[TestWith(['stations.index', []])]
    #[TestWith(['users.create_any', []])]
    #[TestWith(['users.create', ['role' => 'station_manager']])]
    #[TestWith(['contracts.create', []])]
    public function test_line_choices_use_natural_code_order_with_ael_after_numbered_lines(string $routeName, array $parameters): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);
        $this->createLinesWithStations();

        $this->actingAs($administrator)->get(route($routeName, $parameters))
            ->assertOk()
            ->assertViewHas('lines', fn ($lines): bool => $lines->pluck('code')->values()->all() === [
                '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', 'AEL',
            ]);
    }

    public function test_edit_user_line_choices_use_natural_code_order(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);
        $managedUser = User::factory()->create();
        $managedUser->assignRole(UserRole::StationManager->value);
        $this->createLinesWithStations();

        $this->actingAs($administrator)->get(route('users.edit', $managedUser))
            ->assertOk()
            ->assertViewHas('lines', fn ($lines): bool => $lines->pluck('code')->values()->all() === [
                '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', 'AEL',
            ]);
    }

    #[TestWith(['administrator'])]
    #[TestWith(['station_manager'])]
    #[TestWith(['assistant_manager'])]
    #[TestWith(['cmc_team_lead'])]
    #[TestWith(['cmc_staff'])]
    #[TestWith(['manager_operations'])]
    #[TestWith(['deputy_general_manager'])]
    public function test_memo_line_dropdowns_only_include_active_lines_and_current_sections(string $role): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role);
        $active = Line::query()->create(['code' => '2', 'name' => 'Active line', 'is_active' => true]);
        $inactive = Line::query()->create(['code' => '3', 'name' => 'Inactive line', 'is_active' => false]);
        foreach ([[$active, '2N', null], [$active, '2OLD', now()], [$inactive, '3N', null]] as [$line, $code, $retiredAt]) {
            LineSection::query()->create([
                'line_id' => $line->id, 'code' => $code, 'name' => 'Section '.$code,
                'station_ids' => [], 'effective_from' => now(), 'retired_at' => $retiredAt,
            ]);
        }

        $this->actingAs($user)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertViewHas('lines', fn ($lines): bool => $lines->pluck('code')->all() === ['2', '2N'])
            ->assertDontSee('value="3"', false)
            ->assertDontSee('value="2OLD"', false)
            ->assertDontSee('value="3N"', false);
    }

    private function createLinesWithStations(): void
    {
        $inactive = Line::query()->create(['code' => 'INACTIVE', 'name' => 'Inactive line', 'is_active' => false]);
        Station::query()->create(['code' => 'STATION-INACTIVE', 'name' => 'Active station on inactive line', 'line_id' => $inactive->id, 'is_active' => true]);

        foreach (['10', 'AEL', '2', '9', '1', '8', '3', '7', '4', '6', '5'] as $index => $code) {
            $line = Line::query()->create([
                'code' => $code,
                'name' => 'Network '.chr(65 + $index),
                'is_active' => true,
            ]);

            Station::query()->create([
                'code' => 'STATION-'.$code,
                'name' => 'Station '.$code,
                'line_id' => $line->id,
                'is_active' => true,
            ]);
        }
    }
}
