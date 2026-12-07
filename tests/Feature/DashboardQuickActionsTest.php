<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardQuickActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_aft_dashboard_hides_sdm_creation_and_keeps_memo_access(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $aft = User::factory()->create();
        $aft->assignRole(UserRole::Aft);

        $this->actingAs($aft)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Create SDM memo')
            ->assertDontSee('href="'.route('sdm-memos.create').'"', false)
            ->assertSee('View all memos')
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
