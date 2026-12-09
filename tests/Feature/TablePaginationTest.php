<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TablePaginationTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([[], 10])]
    #[TestWith([['per_page' => 25], 25])]
    #[TestWith([['per_page' => 50], 50])]
    #[TestWith([['per_page' => 100], 100])]
    #[TestWith([['per_page' => -1], 10])]
    #[TestWith([['per_page' => 1000000], 10])]
    #[TestWith([['per_page' => 'invalid'], 10])]
    #[TestWith([['per_page' => [25]], 10])]
    public function test_user_lists_use_a_bounded_selectable_page_size(array $query, int $expected): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);
        User::factory()->count(26)->create()->each->assignRole(UserRole::Station->value);

        $response = $this->actingAs($administrator)->get(route('users.index', [UserRole::Station->value, ...$query]));

        $response->assertOk()->assertSee('Rows per page')->assertSee('S. No.');
        $this->assertSame($expected, $response->viewData('users')->perPage());
        $this->assertCount(min(26, $expected), $response->viewData('users'));
    }

    public function test_pagination_keeps_filters_and_numbers_rows_across_pages(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);
        User::factory()->count(26)->sequence(fn ($sequence) => ['name' => 'Pagination employee '.$sequence->index])->create()->each->assignRole(UserRole::Station->value);

        $response = $this->actingAs($administrator)->get(route('users.index', [
            UserRole::Station->value, 'search' => 'Pagination', 'per_page' => 25, 'page' => 2,
        ]));

        $response->assertOk();
        $users = $response->viewData('users');
        $this->assertSame(26, $users->firstItem());
        $this->assertStringContainsString('per_page=25', $users->previousPageUrl());
        $this->assertStringContainsString('search=Pagination', $users->previousPageUrl());
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame('26', trim($xpath->evaluate('string(//table/tbody/tr[1]/td[1])')));
    }

    #[TestWith([10, 2, 1, 11])]
    #[TestWith([25, 1, 11, 1])]
    public function test_station_controllers_can_reach_every_submitted_memo(int $size, int $page, int $count, int $first): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $controller = User::factory()->create();
        $controller->assignRole(UserRole::Station->value);
        ServiceDeficiencyMemo::factory()->count(11)->create([
            'created_by' => $controller->id, 'status' => MemoStatus::Submitted, 'submitted_at' => now(),
        ]);

        $response = $this->actingAs($controller)->get(route('sdm-memos.index', ['per_page' => $size, 'page' => $page]));

        $response->assertOk()->assertSee('Rows per page');
        $memos = $response->viewData('memos');
        $this->assertSame(11, $memos->total());
        $this->assertCount($count, $memos);
        $this->assertSame($first, $memos->firstItem());
    }
}
