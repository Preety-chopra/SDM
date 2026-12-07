<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcMemoOperatorColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::CmcTeamLead])]
    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    public function test_cmc_lists_display_recorded_contractor_and_operator_with_searchable_columns(UserRole $role): void
    {
        $contractor = Contractor::factory()->create(['name' => 'Recorded Agency', 'is_active' => false]);
        $this->memo(['contractor_name' => $contractor->name, 'staff_name' => 'Recorded Operator', 'employee_number' => '000123']);

        $response = $this->actingAs($this->user($role))->get(route('sdm-memos.index'))->assertOk();

        foreach (['Contractor', 'Operator Name', 'Operator Emp NO'] as $label) {
            $response->assertSee('aria-label="Open '.$label.' filter"', false)
                ->assertSee('aria-label="Search '.$label.' options"', false);
        }
        $this->assertStringContainsString('Recorded Agency', $this->tableBody($response->getContent()));
        $this->assertStringContainsString('Recorded Operator', $this->tableBody($response->getContent()));
        $this->assertStringContainsString('000123', $this->tableBody($response->getContent()));
    }

    #[TestWith(['contractor_name'])]
    #[TestWith(['staff_name'])]
    #[TestWith(['employee_number'])]
    public function test_each_column_filters_before_pagination_and_can_be_cleared(string $column): void
    {
        $contractor = Contractor::factory()->create();
        $values = ['contractor_name' => $contractor->name, 'staff_name' => 'Matching Operator', 'employee_number' => '000123'];
        for ($index = 0; $index < 16; $index++) {
            $this->memo($values);
        }
        $this->memo(['contractor_name' => 'Other Agency', 'staff_name' => 'Other Operator', 'employee_number' => '123']);

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('sdm-memos.index', [
            $column => $values[$column], 'page' => 2,
        ]))->assertOk();

        $this->assertSame(16, $response->viewData('memos')->total());
        $this->assertCount(1, $response->viewData('memos')->items());
        parse_str(parse_url($response->viewData('memos')->url(1), PHP_URL_QUERY), $query);
        $this->assertSame($values[$column], $query[$column]);
        $response->assertSee('value="'.$values[$column].'" selected', false);

        $this->get(route('sdm-memos.index', [$column => '']))->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 17);
    }

    public function test_suggestions_span_pages_are_unique_and_exclude_other_filters_drafts_and_deleted_memos(): void
    {
        $contractor = Contractor::factory()->create(['name' => 'Visible Agency']);
        $values = ['contractor_name' => $contractor->name, 'staff_name' => 'Repeated Name', 'employee_number' => '000123'];
        for ($index = 0; $index < 16; $index++) {
            $this->memo($values);
        }
        $this->memo([...$values, 'staff_name' => 'Across Pages', 'employee_number' => '000999']);
        $hiddenContractor = Contractor::factory()->create(['name' => 'Hidden Agency']);
        $hidden = ['contractor_name' => $hiddenContractor->name, 'staff_name' => 'Hidden Operator', 'employee_number' => 'HIDDEN'];
        $this->memo([...$hidden, 'status' => MemoStatus::Draft]);
        $this->memo([...$hidden, 'service_type' => SdmType::Ticketing]);
        $this->memo($hidden)->delete();
        Contractor::factory()->create(['name' => 'Unused Agency']);

        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('sdm-memos.index', [
            'service_type' => SdmType::Cfs->value, 'page' => 2,
        ]))->assertOk();

        $this->assertSame(['', 'Visible Agency'], $this->optionValues($response->getContent(), 'contractor_name'));
        $this->assertSame(['', 'Across Pages', 'Repeated Name'], $this->optionValues($response->getContent(), 'staff_name'));
        $this->assertSame(['', '000123', '000999'], $this->optionValues($response->getContent(), 'employee_number'));
    }

    public function test_combined_filters_keep_other_selections_and_allow_changing_the_same_column(): void
    {
        $contractor = Contractor::factory()->create();
        $matching = $this->memo(['contractor_name' => $contractor->name, 'staff_name' => 'Selected Name', 'employee_number' => '000123']);
        $this->memo(['contractor_name' => $contractor->name, 'staff_name' => 'Alternative Name', 'employee_number' => '000123']);
        $this->memo(['contractor_name' => $contractor->name, 'staff_name' => 'Selected Name', 'employee_number' => 'OTHER']);

        $response = $this->actingAs($this->user(UserRole::CmcTeamLead))->get(route('sdm-memos.index', [
            'contractor_name' => $contractor->name, 'staff_name' => 'Selected Name', 'employee_number' => '000123',
        ]))->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$matching->id]);

        $this->assertSame(['', 'Alternative Name', 'Selected Name'], $this->optionValues($response->getContent(), 'staff_name'));
        $this->assertSame(['', '000123', 'OTHER'], $this->optionValues($response->getContent(), 'employee_number'));
    }

    public function test_pending_suggestions_respect_assignment_and_filters_preserve_the_queue(): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $contractor = Contractor::factory()->create();
        $memo = $this->memo(['contractor_name' => $contractor->name, 'staff_name' => 'Assigned Operator', 'employee_number' => '000123', 'workflow_version' => 2]);
        $step = $memo->workflowSteps()->create([
            'sequence' => 1, 'round' => 1, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $user->id, 'decision' => 'pending',
            'assigned_name' => $user->name, 'assigned_employee_number' => $user->employee_number,
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);
        $this->memo(['staff_name' => 'Unassigned Operator', 'employee_number' => 'UNASSIGNED']);

        $response = $this->actingAs($user)->get(route('sdm-memos.index', [
            'category' => 'pending', 'contractor_name' => $contractor->name, 'employee_number' => '000123',
        ]))->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$memo->id])
            ->assertSee('name="category" value="pending"', false);

        $this->assertSame(['', 'Assigned Operator'], $this->optionValues($response->getContent(), 'staff_name'));
    }

    public function test_filters_remain_selected_when_the_combination_has_no_matches(): void
    {
        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('sdm-memos.index', [
            'contractor_name' => 'Recorded Agency', 'staff_name' => 'Recorded Operator', 'employee_number' => '000123',
        ]))->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->total() === 0);

        foreach (['Recorded Agency', 'Recorded Operator', '000123'] as $value) {
            $response->assertSee('value="'.$value.'" selected', false);
        }
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame((int) $xpath->evaluate('count(//table/thead/tr/th)'), (int) $xpath->evaluate('string(//table/tbody/tr/td/@colspan)'));
    }

    public function test_missing_details_show_placeholders_and_recorded_names_are_escaped(): void
    {
        $this->memo(['staff_name' => '<script>alert(1)</script>', 'employee_number' => 'EMP_%']);
        $response = $this->actingAs($this->user(UserRole::CmcStaff))->get(route('sdm-memos.index', ['employee_number' => 'EMP_%']))
            ->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 1);

        $this->assertStringContainsString('—', $this->tableBody($response->getContent()));
    }

    #[TestWith(['contractor_name', ['invalid']])]
    #[TestWith(['staff_name', ['invalid']])]
    #[TestWith(['employee_number', ['invalid']])]
    public function test_invalid_column_filters_are_rejected(string $column, mixed $value): void
    {
        $this->actingAs($this->user(UserRole::CmcStaff))->get(route('sdm-memos.index', [$column => $value]))
            ->assertRedirect()->assertSessionHasErrors($column);
    }

    public function test_non_cmc_table_keeps_its_existing_columns(): void
    {
        $this->actingAs($this->user(UserRole::AssistantManager))->get(route('sdm-memos.index'))->assertOk()
            ->assertDontSee('aria-label="Open Contractor filter"', false)
            ->assertDontSee('aria-label="Open Operator Name filter"', false)
            ->assertDontSee('aria-label="Open Operator Emp NO filter"', false);
    }

    #[TestWith(['contractor_name', 256])]
    #[TestWith(['staff_name', 256])]
    #[TestWith(['employee_number', 101])]
    public function test_column_filters_reject_overlong_values(string $column, int $length): void
    {
        $this->actingAs($this->user(UserRole::CmcStaff))->get(route('sdm-memos.index', [$column => str_repeat('x', $length)]))
            ->assertRedirect()->assertSessionHasErrors($column);
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function memo(array $attributes = []): ServiceDeficiencyMemo
    {
        $line = Line::query()->firstOrCreate(['code' => 'RED'], ['name' => 'Red Line', 'is_active' => true]);
        $station = Station::query()->firstOrCreate(['code' => 'RED-01'], ['name' => 'Central', 'line_id' => $line->id, 'is_active' => true]);

        return ServiceDeficiencyMemo::query()->create([
            'station_id' => $station->id, 'service_type' => SdmType::Cfs,
            'status' => MemoStatus::Submitted, 'incident_date' => '2026-12-01', ...$attributes,
        ]);
    }

    private function optionValues(string $html, string $name): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $options = (new \DOMXPath($document))->query('//select[@name="'.$name.'"]/option');

        return array_map(fn ($option): string => $option->getAttribute('value'), iterator_to_array($options));
    }

    private function tableBody(string $html): string
    {
        preg_match('/<tbody\b[^>]*>(.*?)<\/tbody>/s', $html, $matches);

        return $matches[1] ?? '';
    }
}
