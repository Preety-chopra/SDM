<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Feedback;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BreadcrumbNavigationTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['roles.index', 'Roles & permissions'])]
    #[TestWith(['contracts.index', 'Service contracts'])]
    #[TestWith(['lines.index', 'Lines'])]
    #[TestWith(['stations.index', 'Stations'])]
    #[TestWith(['outsourced-staff.index', 'Outsourced staff'])]
    #[TestWith(['employee-history.index', 'Employee history', UserRole::CmcStaff])]
    #[TestWith(['recall-letters.index', 'Recall letters'])]
    #[TestWith(['aft-cash-check-reports.index', 'AFT Cash Check Reports'])]
    public function test_list_pages_have_a_dashboard_link_and_current_page(string $route, string $title, UserRole $role = UserRole::Administrator): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role);

        $response = $this->actingAs($user)->get(route($route))->assertOk();

        $this->assertBreadcrumbs($response->getContent(), ['Dashboard', $title], [route('dashboard')]);
    }

    public function test_user_edit_breadcrumb_returns_to_the_users_role_list(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Administrator);
        $user = User::factory()->create(['name' => '<script>unsafe</script>']);
        $user->assignRole(UserRole::StationManager);

        $response = $this->actingAs($admin)->get(route('users.edit', $user))->assertOk();

        $this->assertBreadcrumbs($response->getContent(), ['Dashboard', 'Station Managers', 'Edit <script>unsafe</script>'], [route('dashboard'), route('users.index', UserRole::StationManager->value)]);
        $response->assertDontSee('<script>unsafe</script>', false);
    }

    public function test_feedback_conversation_breadcrumb_returns_to_the_senders_inbox(): void
    {
        $user = User::factory()->create();
        $feedback = Feedback::factory()->for($user)->create();

        $response = $this->actingAs($user)->get(route('feedback.thread', $feedback))->assertOk();

        $this->assertBreadcrumbs($response->getContent(), ['Dashboard', 'My feedback', 'My feedback conversation'], [route('dashboard'), route('feedback.inbox')]);
        $response->assertDontSee('Back to My feedback');
    }

    private function assertBreadcrumbs(string $html, array $labels, array $urls): void
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xpath = new DOMXPath($document);
        $nav = $xpath->query('//header[@data-account-header]//nav[@aria-label="Breadcrumb"]')->item(0);

        $this->assertNotNull($nav);
        $this->assertSame($labels, array_map(fn ($node) => trim($node->textContent), iterator_to_array($xpath->query('.//li/*[self::a or @aria-current="page"]', $nav))));
        $this->assertSame($urls, array_map(fn ($node) => $node->getAttribute('href'), iterator_to_array($xpath->query('.//a', $nav))));
        $this->assertSame(1, $xpath->query('.//*[@aria-current="page"]', $nav)->length);
        $this->assertSame(0, $xpath->query('//a[starts-with(normalize-space(.), "Back")] | //button[normalize-space(.)="Back"]')->length);
    }
}
