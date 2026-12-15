<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Line;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use App\Services\ServiceContractService;
use App\Support\StationOptions;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LineColumnDisplayTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['lines.index'])]
    #[TestWith(['stations.index'])]
    #[TestWith(['contracts.create'])]
    #[TestWith(['contract-station-mapping.index'])]
    public function test_line_codes_are_prefixed_on_management_pages(string $routeName): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator);
        $line = Line::query()->create(['code' => '2', 'name' => 'Yellow Line', 'is_active' => true]);
        Station::query()->create(['code' => 'ST-2', 'name' => 'Test station', 'line_id' => $line->id, 'is_active' => true]);

        $this->actingAs($administrator)->get(route($routeName))->assertOk()->assertSeeText('L-2');
    }

    public function test_line_section_page_title_uses_the_prefixed_line_code(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator);
        $line = Line::query()->create(['code' => '6', 'name' => 'Violet Line', 'is_active' => true]);

        $this->actingAs($administrator)->get(route('lines.sections.edit', $line))
            ->assertOk()->assertSeeText('Sections · L-6 · Violet Line');
    }

    public function test_editable_line_code_shows_the_prefix_without_changing_the_submitted_value(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator);
        Line::query()->create(['code' => '2', 'name' => 'Yellow Line', 'is_active' => true]);

        $response = $this->actingAs($administrator)->get(route('lines.index'))->assertOk();

        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $this->assertSame('L-', $xpath->evaluate('normalize-space(//input[@name="code" and @value="2"]/preceding-sibling::span)'));
    }

    public function test_station_option_labels_prefix_only_numeric_line_codes(): void
    {
        $line = Line::query()->create(['code' => 'AEL', 'name' => 'Airport Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'AIR', 'name' => 'Airport station', 'line_id' => $line->id]);

        $this->assertSame('AEL Airport station', StationOptions::from(collect([$station]))->sole()['label']);
    }

    public function test_contract_location_snapshots_are_formatted_without_changing_the_snapshot(): void
    {
        $contract = new ServiceContract;
        $contract->location_snapshot = ['2 - First - Last', 'AEL - Airport - Terminal'];

        $this->assertSame(['L-2 - First - Last', 'AEL - Airport - Terminal'], app(ServiceContractService::class)->locationSummaries($contract)->all());
        $this->assertSame(['2 - First - Last', 'AEL - Airport - Terminal'], $contract->location_snapshot);
    }

    public function test_administrator_memo_table_displays_the_prefixed_line_code(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator);
        ServiceDeficiencyMemo::factory()->create([
            'line_code' => '2', 'line_name' => 'Yellow Line', 'created_by' => $administrator->id,
        ]);

        $response = $this->actingAs($administrator)->get(route('sdm-memos.index'))->assertOk();

        $this->assertSame('L-2', $this->lineCell($response->getContent()));
    }

    public function test_user_table_displays_the_prefixed_line_code_and_preserves_the_line_name(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator);
        $line = Line::query()->create(['code' => '2', 'name' => 'Yellow Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'ST-2', 'name' => 'Test station', 'line_id' => $line->id]);
        $controller = User::factory()->create(['station_id' => $station->id]);
        $controller->assignRole(UserRole::Station);

        $response = $this->actingAs($administrator)->get(route('users.index', UserRole::Station->value))->assertOk();

        $this->assertSame('L-2 · Yellow Line', $this->lineCell($response->getContent()));
    }

    private function lineCell(string $html): string
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($document);
        $header = '//thead/tr/th[normalize-space(.) = "Line" or .//button/span[normalize-space(.) = "Line"]]';
        $column = (int) $xpath->evaluate('count('.$header.'/preceding-sibling::th)') + 1;

        return $xpath->evaluate("normalize-space((//tbody/tr)[1]/td[{$column}])");
    }
}
