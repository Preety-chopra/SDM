<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\PenaltyCalculationType;
use App\Enums\StationManagerMemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TablePaginationTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([[], 10])]
    #[TestWith([['per_page' => 10], 10])]
    #[TestWith([['per_page' => 15], 15])]
    #[TestWith([['per_page' => 20], 20])]
    #[TestWith([['per_page' => 25], 25])]
    #[TestWith([['per_page' => 30], 30])]
    #[TestWith([['per_page' => 5], 10])]
    #[TestWith([['per_page' => 11], 10])]
    #[TestWith([['per_page' => 35], 10])]
    #[TestWith([['per_page' => 50], 10])]
    #[TestWith([['per_page' => 100], 10])]
    #[TestWith([['per_page' => -1], 10])]
    #[TestWith([['per_page' => 1000000], 10])]
    #[TestWith([['per_page' => 'invalid'], 10])]
    #[TestWith([['per_page' => [25]], 10])]
    public function test_user_lists_use_a_bounded_selectable_page_size(array $query, int $expected): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);
        User::factory()->count(31)->create()->each->assignRole(UserRole::Station->value);

        $response = $this->actingAs($administrator)->get(route('users.index', [UserRole::Station->value, ...$query]));

        $response->assertOk()->assertSee('Rows per page')->assertSee('S. No.');
        $this->assertSame($expected, $response->viewData('users')->perPage());
        $this->assertCount($expected, $response->viewData('users'));

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $options = $xpath->query('//div[@data-server-pagination]//select[@name="per_page"]/option');
        $this->assertSame(['10', '15', '20', '25', '30'], array_map(
            fn (\DOMElement $option): string => $option->getAttribute('value'),
            iterator_to_array($options),
        ));
        $this->assertSame((string) $expected, $xpath->evaluate('string(//div[@data-server-pagination]//select[@name="per_page"]/option[@selected]/@value)'));
    }

    public function test_toolbar_page_size_control_keeps_filters_and_resets_page_numbers(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);

        $response = $this->actingAs($administrator)->get(route('users.index', [
            UserRole::Station->value, 'search' => 'Pagination', 'status' => 'enabled',
            'per_page' => 20, 'page' => 2, 'memos_page' => 3, 'historical_page' => 4,
        ]));

        $response->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $form = '//template[@data-server-page-size-template]/form';
        $this->assertSame('GET', $xpath->evaluate('string('.$form.'/@method)'));
        $this->assertSame(route('users.index', UserRole::Station->value), $xpath->evaluate('string('.$form.'/@action)'));
        $this->assertSame('20', $xpath->evaluate('string('.$form.'//option[@selected]/@value)'));
        $this->assertSame('Pagination', $xpath->evaluate('string('.$form.'/input[@name="search"]/@value)'));
        $this->assertSame('enabled', $xpath->evaluate('string('.$form.'/input[@name="status"]/@value)'));
        $this->assertSame(0, $xpath->query($form.'/input[@name="page" or @name="memos_page" or @name="historical_page"]')->length);
        $this->assertSame(1, $xpath->query('//template[@data-table-output-template]//*[@data-table-page-size-slot]/following-sibling::*[@role="group"]')->length);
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
    #[TestWith([25, 1, 10, 1])]
    #[TestWith([30, 2, 1, 11])]
    #[TestWith([20, 2, 1, 11, 'station_controller'])]
    public function test_station_controllers_use_fixed_pagination_without_page_size_controls(int $size, int $page, int $count, int $first, string $role = 'station'): void
    {
        Role::findOrCreate($role, 'web');
        $this->seed(RolesAndPermissionsSeeder::class);
        $controller = User::factory()->create();
        $controller->assignRole($role);
        ServiceDeficiencyMemo::factory()->count(11)->create([
            'created_by' => $controller->id, 'status' => MemoStatus::Submitted, 'submitted_at' => now(),
        ]);

        $response = $this->actingAs($controller)->get(route('sdm-memos.index', ['per_page' => $size, 'page' => $page]));

        $response->assertOk()->assertDontSee('Rows per page')->assertDontSee('data-server-page-size-template', false)
            ->assertSee('data-table-page-size-disabled', false)
            ->assertSee('Download Excel')->assertSee('Print table');
        $memos = $response->viewData('memos');
        $this->assertSame(10, $memos->perPage());
        $this->assertSame(11, $memos->total());
        $this->assertCount($count, $memos);
        $this->assertSame($first, $memos->firstItem());
    }

    #[TestWith([UserRole::Administrator])]
    #[TestWith([UserRole::StationManager])]
    #[TestWith([UserRole::AssistantManager])]
    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::CmcTeamLead])]
    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    #[TestWith([UserRole::Aft])]
    #[TestWith([UserRole::DgmAft, 'aft-cash-check-reports.index', 'reports'])]
    public function test_all_other_roles_can_select_their_page_size(UserRole $role, string $route = 'sdm-memos.index', string $viewKey = 'memos'): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $viewer = User::factory()->create();
        $viewer->assignRole($role->value);

        $response = $this->actingAs($viewer)->get(route($route, ['per_page' => 20]));

        $response->assertOk()->assertSee('Rows per page')->assertSee('data-server-page-size-template', false)
            ->assertSee('data-server-paginated', false)->assertDontSee('data-table-pagination-ignore', false);
        $this->assertSame(20, $response->viewData($viewKey)->perPage());
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//div[@data-server-pagination]//select[@name="per_page"]')->length);
    }

    public function test_station_managers_can_navigate_to_the_next_page_with_the_selected_size(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::StationManager->value);
        ServiceDeficiencyMemo::factory()->count(21)->create(['created_by' => $manager->id, 'status' => MemoStatus::Draft]);

        $response = $this->actingAs($manager)->get(route('sdm-memos.index', [
            'status' => StationManagerMemoStatus::DraftsOwn->value, 'per_page' => 20, 'page' => 2,
        ]));

        $response->assertOk();
        $memos = $response->viewData('memos');
        $this->assertSame(21, $memos->total());
        $this->assertSame(20, $memos->perPage());
        $this->assertCount(1, $memos);
        $this->assertSame(21, $memos->firstItem());
        $this->assertStringContainsString('per_page=20', $memos->previousPageUrl());
    }

    #[TestWith([UserRole::Administrator])]
    #[TestWith([UserRole::AssistantManager])]
    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::CmcTeamLead])]
    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    #[TestWith([UserRole::Aft])]
    public function test_contract_assessment_tables_show_all_rows_without_pagination_for_every_viewer(UserRole $role): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $viewer = User::factory()->create();
        $viewer->assignRole($role->value);
        $memo = ServiceDeficiencyMemo::factory()->create(['created_by' => $viewer->id]);
        $assessment = $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::LineReview->value,
            'proposed_by' => $viewer->id, 'proposed_total' => '1100', 'status' => 'proposed',
        ]);
        foreach (range(1, 11) as $number) {
            $assessment->items()->create([
                'clause_serial_number' => $number, 'clause_description' => 'Assessment clause '.$number,
                'calculation_type' => PenaltyCalculationType::Fixed->value, 'proposed_amount' => '100',
            ]);
        }

        $response = $this->actingAs($viewer)->get(route('sdm-memos.show', $memo));

        $response->assertOk()->assertSee('Contract assessment')->assertSee('Assessment clause 11');
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $section = '//section[.//h3[normalize-space(.)="Contract assessment"]]';
        $this->assertSame(11, $xpath->query($section.'//table/tbody/tr')->length);
        $this->assertSame(0, $xpath->query($section.'//table[not(ancestor-or-self::*[@data-table-pagination-ignore])]')->length);
        $this->assertSame(0, $xpath->query($section.'//*[@data-server-pagination or @data-table-pagination or @name="per_page"]')->length);
    }
}
