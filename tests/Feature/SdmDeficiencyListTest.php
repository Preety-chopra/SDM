<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SdmDeficiencyListTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_deficiency_has_its_own_bullet_without_splitting_commas_or_rendering_html(): void
    {
        $labels = ['Late reporting', 'Failure to follow instructions, including safety rules', '<script>alert(1)</script>'];

        $html = Blade::render('<x-sdm-deficiency-list :labels="$labels" />', ['labels' => $labels]);

        $xpath = $this->xpath($html);
        $items = $xpath->query('//ul/li');
        $this->assertSame($labels, array_map(fn ($item): string => trim($item->textContent), iterator_to_array($items)));
        $this->assertSame(0, $xpath->query('//script')->length);
        $this->assertStringContainsString('list-disc', $html);
    }

    #[TestWith([[]])]
    #[TestWith([null])]
    public function test_missing_deficiencies_show_a_dash_without_an_empty_bullet(?array $labels): void
    {
        $html = Blade::render('<x-sdm-deficiency-list :labels="$labels" />', ['labels' => $labels]);

        $this->assertSame('—', trim(strip_tags($html)));
        $this->assertSame(0, $this->xpath($html)->query('//li')->length);
    }

    public function test_historical_lines_become_separate_bullets_without_splitting_prose(): void
    {
        $html = Blade::render('<x-sdm-deficiency-list :labels="$labels" />', [
            'labels' => "Late reporting\r\n\r\nFailure to follow instructions, including safety rules",
        ]);

        $items = $this->xpath($html)->query('//ul/li');
        $this->assertSame(['Late reporting', 'Failure to follow instructions, including safety rules'],
            array_map(fn ($item): string => trim($item->textContent), iterator_to_array($items)));
    }

    #[TestWith([UserRole::Administrator, MemoStatus::Submitted, 'sdm-memos.index'])]
    #[TestWith([UserRole::Station, MemoStatus::Submitted, 'sdm-memos.index'])]
    #[TestWith([UserRole::Station, MemoStatus::Draft, 'sdm-memos.drafts'])]
    public function test_sdm_lists_and_drafts_render_each_recorded_deficiency_as_a_bullet(UserRole $role, MemoStatus $status, string $route): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role->value);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id,
            'service_type' => SdmType::Cfs,
            'status' => $status,
            'submitted_at' => $status === MemoStatus::Draft ? null : now(),
        ]);
        $memo->deficiencies()->createMany([
            ['type' => DeficiencyType::LateReporting],
            ['type' => DeficiencyType::LeavingDuty],
        ]);

        $response = $this->actingAs($user)->get(route($route))->assertOk();

        $items = $this->xpath($response->getContent())->query('//table/tbody/tr/td/ul/li');
        $this->assertSame(['Late reporting', 'Leaving duty before scheduled time or leaving without informing the on-duty SM/SC'],
            array_map(fn ($item): string => trim($item->textContent), iterator_to_array($items)));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
