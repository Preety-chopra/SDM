<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ManagerCmcSidebarTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_cmc_sidebar_links_to_all_sdm_views_from_other_pages(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create()->assignRole(UserRole::ManagerOperations);

        $response = $this->actingAs($manager)->get(route('profile.edit'))->assertOk();
        $links = $this->submenuLinks($response->getContent());

        $this->assertSame([
            'All SDMs',
            'SDMs Received From Line Managers',
            'SDMs forwarded to SM CMC',
            'SDMs Processed By CMC',
            'SDMs Approved By Dy. HOD/CMC',
            'Reverted SDMs',
        ], collect($links)->map(fn (\DOMElement $link): string => trim($link->textContent))->all());
        $this->assertSame([
            route('sdm-memos.index', ['acknowledge_notifications' => 1]),
            route('sdm-memos.index', ['category' => 'received_from_lines']),
            route('sdm-memos.index', ['category' => 'forwarded_to_sm_cmc']),
            route('sdm-memos.index', ['category' => 'processed_by_cmc']),
            route('sdm-memos.index', ['category' => 'approved_by_dgm_cmc']),
            route('sdm-memos.index', ['category' => 'reverted']),
        ], collect($links)->map(fn (\DOMElement $link): string => $link->getAttribute('href'))->all());
        $this->assertSame([], collect($links)->filter(fn (\DOMElement $link): bool => $link->hasAttribute('aria-current'))->all());
    }

    #[TestWith([null, 'All SDMs'])]
    #[TestWith(['received_from_lines', 'SDMs Received From Line Managers'])]
    #[TestWith(['forwarded_to_sm_cmc', 'SDMs forwarded to SM CMC'])]
    #[TestWith(['processed_by_cmc', 'SDMs Processed By CMC'])]
    #[TestWith(['approved_by_dgm_cmc', 'SDMs Approved By Dy. HOD/CMC'])]
    #[TestWith(['reverted', 'Reverted SDMs'])]
    public function test_manager_cmc_sidebar_marks_only_the_open_sdm_view_as_current(?string $category, string $label): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create()->assignRole(UserRole::ManagerOperations);

        $response = $this->actingAs($manager)
            ->get(route('sdm-memos.index', ['category' => $category]))
            ->assertOk()
            ->assertViewHas('category', $category);
        $currentLinks = collect($this->submenuLinks($response->getContent()))
            ->filter(fn (\DOMElement $link): bool => $link->getAttribute('aria-current') === 'page');

        $this->assertSame([$label], $currentLinks->map(fn (\DOMElement $link): string => trim($link->textContent))->values()->all());
    }

    public function test_other_roles_do_not_see_manager_cmc_sdm_submenus(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (UserRole::cases() as $role) {
            if ($role === UserRole::ManagerOperations) {
                continue;
            }

            $user = User::factory()->create()->assignRole($role);

            $this->actingAs($user)->get(route('profile.edit'))
                ->assertOk()
                ->assertDontSee('title="SDMs Received From Line Managers"', false)
                ->assertDontSee('title="SDMs forwarded to SM CMC"', false)
                ->assertDontSee('title="SDMs Processed By CMC"', false)
                ->assertDontSee('title="SDMs Approved By Dy. HOD/CMC"', false);
        }
    }

    private function submenuLinks(string $html): \DOMNodeList
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);

        return (new \DOMXPath($document))->query('//nav[@aria-label="Main navigation"]//ul[@aria-label="SDM submenus"]//a');
    }
}
