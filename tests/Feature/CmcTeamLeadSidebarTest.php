<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMNodeList;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcTeamLeadSidebarTest extends TestCase
{
    use RefreshDatabase;

    public function test_sm_cmc_sidebar_links_to_the_sdm_queues_from_other_pages(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $teamLead = User::factory()->create()->assignRole(UserRole::CmcTeamLead);

        $response = $this->actingAs($teamLead)->get(route('profile.edit'))->assertOk();
        $links = collect($this->submenuLinks($response->getContent()));

        $this->assertSame([
            'SDMs Pending for CMC Staff Assignment',
            'SDMs assigned to CMC staff',
            'SDMs Processed by CMC Staff',
            'SDMs Approved by Dy. HOD/CMC',
            'Reverted SDMs',
        ], $links->map(fn ($link): string => trim($link->textContent))->all());
        $this->assertSame([
            route('sdm-memos.index', ['category' => 'pending_cmc_staff_assignment']),
            route('sdm-memos.index', ['category' => 'assigned_to_cmc_staff']),
            route('sdm-memos.index', ['category' => 'processed_by_cmc_staff']),
            route('sdm-memos.index', ['category' => 'approved_by_dgm_cmc']),
            route('sdm-memos.index', ['category' => 'reverted']),
        ], $links->map(fn ($link): string => $link->getAttribute('href'))->all());
        $this->assertSame([], $links->filter(fn ($link): bool => $link->hasAttribute('aria-current'))->all());
    }

    #[TestWith(['pending_cmc_staff_assignment', null, 'SDMs Pending for CMC Staff Assignment'])]
    #[TestWith(['assigned_to_cmc_staff', null, 'SDMs assigned to CMC staff'])]
    #[TestWith(['processed_by_cmc_staff', null, 'SDMs Processed by CMC Staff'])]
    #[TestWith(['approved_by_dgm_cmc', null, 'SDMs Approved by Dy. HOD/CMC'])]
    #[TestWith(['reverted', null, 'Reverted SDMs'])]
    #[TestWith(['received_from_lines', 'pending', 'SDMs Pending for CMC Staff Assignment'])]
    #[TestWith([null, null, null])]
    public function test_sm_cmc_sidebar_marks_only_the_open_queue_as_current(?string $category, ?string $receivedTab, ?string $label): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $teamLead = User::factory()->create()->assignRole(UserRole::CmcTeamLead);

        $response = $this->actingAs($teamLead)->get(route('sdm-memos.index', [
            'category' => $category,
            'received_tab' => $receivedTab,
        ]))->assertOk();
        $currentLinks = collect($this->submenuLinks($response->getContent()))
            ->filter(fn ($link): bool => $link->getAttribute('aria-current') === 'page');

        $this->assertSame($label === null ? [] : [$label], $currentLinks->map(fn ($link): string => trim($link->textContent))->values()->all());
    }

    public function test_other_roles_do_not_see_sm_cmc_sdm_assignment_submenus(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (UserRole::cases() as $role) {
            if ($role === UserRole::CmcTeamLead) {
                continue;
            }

            $user = User::factory()->create()->assignRole($role);

            $this->actingAs($user)->get(route('profile.edit'))->assertOk()
                ->assertDontSee('title="SDMs Pending for CMC Staff Assignment"', false)
                ->assertDontSee('title="SDMs assigned to CMC staff"', false)
                ->assertDontSee('title="SDMs Processed by CMC Staff"', false);
        }
    }

    private function submenuLinks(string $html): DOMNodeList
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return (new DOMXPath($document))->query('//nav[@aria-label="Main navigation"]//ul[@aria-label="SDM submenus"]//a');
    }
}
