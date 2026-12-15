<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\LineSection;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LineStationFilterTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['administrator'])]
    #[TestWith(['station_manager'])]
    #[TestWith(['assistant_manager'])]
    #[TestWith(['aft'])]
    #[TestWith(['manager_operations'])]
    #[TestWith(['cmc_team_lead'])]
    #[TestWith(['cmc_staff'])]
    #[TestWith(['deputy_general_manager'])]
    public function test_station_filter_only_offers_stations_on_the_selected_line(string $role): void
    {
        $user = $this->user($role);
        $firstLine = Line::query()->create(['code' => '1', 'name' => 'First line', 'is_active' => true]);
        $secondLine = Line::query()->create(['code' => '2', 'name' => 'Second line', 'is_active' => true]);
        $matching = Station::query()->create(['code' => 'MATCH', 'name' => 'Matching station', 'line_id' => $firstLine->id]);
        Station::query()->create(['code' => 'OTHER', 'name' => 'Other station', 'line_id' => $secondLine->id]);

        $response = $this->actingAs($user)->get(route('sdm-memos.index', ['line_code' => '1']))->assertOk();

        $this->assertSame(['', (string) $matching->id], $this->stationOptions($response->getContent()));
    }

    public function test_dgm_aft_cannot_access_memos_with_a_line_filter(): void
    {
        Line::query()->create(['code' => '1', 'name' => 'First line', 'is_active' => true]);

        $this->actingAs($this->user('dgm_aft'))
            ->get(route('sdm-memos.index', ['line_code' => '1']))
            ->assertForbidden();
    }

    #[TestWith(['administrator', '', true])]
    #[TestWith(['cmc_staff', '', true])]
    #[TestWith(['administrator', '2', true])]
    #[TestWith(['cmc_staff', '2N', false])]
    public function test_station_filter_supports_all_lines_parent_lines_and_sections(string $role, string $lineCode, bool $includeOtherSection): void
    {
        $user = $this->user($role);
        $line = Line::query()->create(['code' => '2', 'name' => 'Second line', 'is_active' => true]);
        $north = LineSection::query()->create(['line_id' => $line->id, 'code' => '2N', 'name' => 'North', 'station_ids' => [], 'effective_from' => now()]);
        $south = LineSection::query()->create(['line_id' => $line->id, 'code' => '2S', 'name' => 'South', 'station_ids' => [], 'effective_from' => now()]);
        $first = Station::query()->create(['code' => 'NORTH', 'name' => 'North station', 'line_id' => $line->id, 'line_section_id' => $north->id]);
        $second = Station::query()->create(['code' => 'SOUTH', 'name' => 'South station', 'line_id' => $line->id, 'line_section_id' => $south->id]);

        $response = $this->actingAs($user)->get(route('sdm-memos.index', ['line_code' => $lineCode]))->assertOk();

        $expected = $includeOtherSection ? ['', (string) $first->id, (string) $second->id] : ['', (string) $first->id];
        $this->assertSame($expected, $this->stationOptions($response->getContent()));
    }

    private function user(string $role): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function stationOptions(string $html): array
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);
        $options = (new DOMXPath($document))->query('//select[@name="station_id"]/option[not(@disabled) and not(@hidden)]');

        return array_map(fn ($option): string => $option->getAttribute('value'), iterator_to_array($options));
    }
}
