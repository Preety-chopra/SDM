<?php

namespace Tests\Feature;

use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Models\Line;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApplicationShellTest extends TestCase
{
    use RefreshDatabase;

    public function test_required_input_labels_render_an_accessible_red_asterisk(): void
    {
        $html = Blade::render('<x-input-label value="Contractor" required />');

        $this->assertStringContainsString('Contractor', $html);
        $this->assertStringContainsString('data-required-marker', $html);
        $this->assertStringContainsString('!text-red-600', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
    }

    public function test_every_layout_page_provides_a_browser_title(): void
    {
        $missingTitles = collect(File::allFiles(resource_path('views')))
            ->filter(fn ($file) => preg_match('/<x-(?:app|guest)-layout/', $file->getContents()) === 1)
            ->reject(fn ($file) => preg_match('/<x-(?:app|guest)-layout\s+(?::)?title=/', $file->getContents()) === 1)
            ->map(fn ($file) => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $missingTitles, 'Views missing a browser title: '.implode(', ', $missingTitles));
    }

    public function test_authenticated_pages_use_sidebar_account_dropdown_and_header_breadcrumbs(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('data-app-shell', false)
            ->assertSee('data-app-sidebar', false)
            ->assertSee('data-sidebar-toggle', false)
            ->assertSee('class="absolute right-3 top-3', false)
            ->assertDontSee('>Collapse sidebar</span>', false)
            ->assertSee('Change password')
            ->assertSee('action="'.route('logout').'"', false)
            ->assertDontSee('data-global-back', false);

        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $breadcrumb = $xpath->query('//header[@data-account-header]//nav[@aria-label="Breadcrumb"]')->item(0);

        $this->assertNotNull($breadcrumb);
        $this->assertSame('Dashboard', trim($xpath->query('.//a', $breadcrumb)->item(0)->textContent));
        $this->assertSame(route('dashboard'), $xpath->query('.//a', $breadcrumb)->item(0)->getAttribute('href'));
        $this->assertSame('Change Password', trim($xpath->query('.//*[@aria-current="page"]', $breadcrumb)->item(0)->textContent));
    }

    public function test_station_controller_pages_hide_the_sidebar_but_keep_the_account_header(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $stationController = User::factory()->create();
        $stationController->assignRole(UserRole::Station->value);
        $legacyStationController = User::factory()->create();
        $legacyRole = Role::findOrCreate('station_controller');
        $legacyRole->syncPermissions(Role::findByName(UserRole::Station->value)->permissions);
        $legacyStationController->assignRole($legacyRole);

        foreach ([$stationController, $legacyStationController] as $user) {
            $this->actingAs($user)
                ->get(route('sdm-memos.index'))
                ->assertOk()
                ->assertDontSee('data-app-sidebar', false)
                ->assertDontSee('data-sidebar-toggle', false)
                ->assertDontSee('>Open sidebar</span>', false)
                ->assertSee('data-account-header', false)
                ->assertSee('aria-label="Breadcrumb"', false)
                ->assertSee('data-station-controller-navigation', false)
                ->assertSee('Change password')
                ->assertSee(route('profile.edit'), false)
                ->assertSee('action="'.route('logout').'"', false);
        }
    }

    public function test_non_station_controller_roles_keep_the_sidebar(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (collect(UserRole::cases())->reject(fn (UserRole $role): bool => $role === UserRole::Station) as $role) {
            $user = User::factory()->create();
            $user->assignRole($role->value);

            $this->actingAs($user)
                ->get(route('profile.edit'))
                ->assertOk()
                ->assertSee('data-app-sidebar', false)
                ->assertSee('data-sidebar-toggle', false)
                ->assertSee('aria-label="Breadcrumb"', false)
                ->assertDontSee('data-global-back', false);
        }
    }

    public function test_dashboard_does_not_render_a_redundant_back_button(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-global-back', false)
            ->assertDontSee('aria-label="Breadcrumb"', false);
    }

    public function test_aft_sidebar_offers_cash_check_entry_instead_of_sdm_creation(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $aft = User::factory()->create();
        $aft->assignRole(UserRole::Aft);

        $this->actingAs($aft)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Create Cash Check Entry')
            ->assertSee('href="'.route('aft-cash-check-reports.create').'"', false)
            ->assertDontSee('Create New SDM')
            ->assertDontSee('href="'.route('sdm-memos.create').'"', false);
    }

    public function test_station_manager_sidebar_keeps_sdm_creation(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $stationManager = User::factory()->create();
        $stationManager->assignRole(UserRole::StationManager);

        $this->actingAs($stationManager)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Create New SDM')
            ->assertSee('href="'.route('sdm-memos.create').'"', false)
            ->assertDontSee('Create Cash Check Entry')
            ->assertDontSee('href="'.route('aft-cash-check-reports.create').'"', false);
    }

    public function test_aft_sidebar_hides_creation_without_create_permission(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Role::findByName(UserRole::Aft->value)->revokePermissionTo(UserPermission::CreateMemos);
        $aft = User::factory()->create();
        $aft->assignRole(UserRole::Aft);

        $this->actingAs($aft)->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('Create Cash Check Entry')
            ->assertDontSee('href="'.route('aft-cash-check-reports.create').'"', false)
            ->assertDontSee('Create New SDM');
    }

    public function test_create_memo_page_uses_breadcrumbs_without_back_buttons_for_all_station_roles(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $line = Line::query()->create(['code' => 'SHELL', 'name' => 'Shell Line', 'is_active' => true]);
        $station = Station::query()->create([
            'code' => 'SHELL-01',
            'name' => 'Shell Station',
            'line_id' => $line->id,
            'is_active' => true,
        ]);
        $stationController = User::factory()->create(['station_id' => $station->id]);
        $stationController->assignRole(UserRole::Station->value);
        $legacyRole = Role::findOrCreate('station_controller');
        $legacyRole->givePermissionTo(UserPermission::CreateMemos->value);
        $legacyStationController = User::factory()->create(['station_id' => $station->id]);
        $legacyStationController->assignRole($legacyRole);

        foreach ([$stationController, $legacyStationController] as $user) {
            $this->actingAs($user)
                ->get(route('sdm-memos.create'))
                ->assertOk()
                ->assertDontSee('data-global-back', false)
                ->assertSee('aria-label="Breadcrumb"', false);
        }

        $stationManager = User::factory()->create(['station_id' => $station->id]);
        $stationManager->assignRole(UserRole::StationManager->value);

        $this->actingAs($stationManager)
            ->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertDontSee('data-global-back', false)
            ->assertSee('aria-label="Breadcrumb"', false);
    }

    public function test_breadcrumbs_follow_page_hierarchy_regardless_of_the_referrer(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);

        $this->actingAs($administrator)
            ->from(route('contracts.index'))
            ->get(route('roles.create'))
            ->assertOk()
            ->assertSeeInOrder(['aria-label="Breadcrumb"', 'href="'.route('dashboard').'"', 'href="'.route('roles.index').'"', 'aria-current="page"', 'Create role'], false)
            ->assertDontSee('data-global-back', false);

        $this->actingAs($administrator)
            ->from('https://example.invalid/outside')
            ->get(route('roles.index'))
            ->assertOk()
            ->assertSee('aria-label="Breadcrumb"', false)
            ->assertDontSee('data-global-back', false)
            ->assertDontSee('https://example.invalid/outside', false);
    }
}
