<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DashboardQuickActionsTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([UserRole::Administrator, 'Administrator Dashboard'])]
    #[TestWith([UserRole::StationManager, 'Station Manager (Line) Dashboard'])]
    #[TestWith([UserRole::AssistantManager, 'AM/Manager (Line) Dashboard'])]
    #[TestWith([UserRole::ManagerOperations, 'AM/Manager CMC Dashboard'])]
    #[TestWith([UserRole::CmcTeamLead, 'CMC SM Dashboard'])]
    #[TestWith([UserRole::CmcStaff, 'CMC Staff Dashboard'])]
    #[TestWith([UserRole::DeputyGeneralManager, 'Dy. HOD/CMC Dashboard'])]
    #[TestWith([UserRole::Aft, 'AFT Dashboard'])]
    #[TestWith([UserRole::DgmAft, 'Dy. HOD/AFT Dashboard'])]
    public function test_dashboards_display_the_role_title_in_the_top_bar_without_a_description(UserRole $role, string $title): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk()->assertDontSee([
            'Track every SDM submitted to you, including pending reviews and memos forwarded to AM/Line.',
            'Track every SDM received for line review, including pending, forwarded, and cancelled cases.',
            'Track SDMs routed to you for scrutiny coordination and onward submission.',
            'Track SDMs routed to you for assignment to CMC staff.',
            'Track your assigned scrutiny work and the subsequent penalty lifecycle.',
            'Track SDMs routed to you for final CMC approval.',
            'Review inspection reports and forward them to Dy. HOD/CMC.',
        ]);

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);

        $this->assertSame($title, $xpath->evaluate('normalize-space(//header[@data-account-header]//h1)'));
        $this->assertSame(1, $xpath->query('//h1')->length);
        $this->assertSame(0, $xpath->query('//main//h1')->length);
    }

    #[TestWith([UserRole::Administrator])]
    #[TestWith([UserRole::StationManager])]
    #[TestWith([UserRole::AssistantManager])]
    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::CmcTeamLead])]
    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    #[TestWith([UserRole::Aft])]
    #[TestWith([UserRole::DgmAft])]
    public function test_dashboards_hide_view_all_sdms_and_open_pending_queue_buttons(UserRole $role): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('View All SDMs')
            ->assertDontSee('Open pending queue');
    }

    public function test_aft_dashboard_hides_sdm_creation_and_keeps_memo_access(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $aft = User::factory()->create();
        $aft->assignRole(UserRole::Aft);

        $this->actingAs($aft)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Create SDM memo')
            ->assertDontSee('href="'.route('sdm-memos.create').'"', false)
            ->assertSee('View all SDMs')
            ->assertSee('href="'.route('sdm-memos.index').'"', false);
    }

    public function test_administrator_dashboard_keeps_sdm_creation(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator);

        $this->actingAs($administrator)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Create SDM memo')
            ->assertSee('href="'.route('sdm-memos.create').'"', false);
    }
}
