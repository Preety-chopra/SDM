<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class TableOutputTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_generate_table_outputs(): void
    {
        $this->post('/tables/output', $this->payload())->assertRedirect(route('login'));
        $this->assertDatabaseMissing('audit_logs', ['event' => 'table.exported']);
    }

    public function test_disabled_accounts_cannot_generate_table_outputs(): void
    {
        $this->actingAs(User::factory()->create(['is_enabled' => false]))
            ->post('/tables/output', $this->payload())->assertRedirect(route('login'));
        $this->assertDatabaseMissing('audit_logs', ['event' => 'table.exported']);
    }

    public function test_any_enabled_user_can_download_selected_columns_as_real_excel_without_formula_execution(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->post('/tables/output', $this->payload())
            ->assertOk()->assertDownload('table.xlsx')
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $file = tempnam(sys_get_temp_dir(), 'table-output-');
        try {
            file_put_contents($file, $response->streamedContent());
            $book = IOFactory::load($file);
            $sheet = $book->getActiveSheet();
            $this->assertSame([['Employee ID', 'Remarks'], ['00123', '=HYPERLINK("https://example.test")'], ['0', '<script>alert(1)</script>']], $sheet->toArray());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B2')->getDataType());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }

        $audit = AuditLog::query()->where('event', 'table.exported')->sole();
        $this->assertSame($user->id, $audit->actor_id);
        $this->assertSame(['column_count' => 2, 'row_count' => 2], $audit->after_values);
        $this->assertNull($audit->before_values);
    }

    public function test_print_output_escapes_cell_content_and_contains_only_the_supplied_columns(): void
    {
        $payload = $this->payload();
        $payload['format'] = 'print';
        $this->actingAs(User::factory()->create())->post('/tables/output', $payload)
            ->assertOk()->assertSee('Employee ID')->assertSee('00123')
            ->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('data-table-print', false)->assertSee('Displayed rows only');

        $this->assertDatabaseHas('audit_logs', ['event' => 'table.print_requested']);
    }

    public function test_invalid_outputs_are_rejected_without_audit_records(): void
    {
        $this->actingAs(User::factory()->create());
        $this->postJson('/tables/output', ['format' => 'pdf', 'title' => 'Table', 'columns' => [], 'rows' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['format', 'columns']);
        $this->postJson('/tables/output', ['format' => 'excel', 'title' => 'Table', 'columns' => ['ID'], 'rows' => [['one', 'extra']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['rows.0']);
        $this->postJson('/tables/output', ['format' => 'excel', 'title' => 'Table', 'columns' => ['ID'], 'rows' => array_fill(0, 501, ['one'])])
            ->assertUnprocessable()->assertJsonValidationErrors(['rows']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'table.exported']);
    }

    public function test_output_accepts_empty_tables_and_the_print_form_json_payload(): void
    {
        $this->actingAs(User::factory()->create())->post('/tables/output', [
            'format' => 'print', 'payload' => json_encode(['title' => 'Empty table', 'columns' => ['ID'], 'rows' => []]),
        ])->assertOk()->assertSee('No rows to display.');
    }

    public function test_authenticated_layout_exposes_shared_table_controls(): void
    {
        $this->actingAs(User::factory()->create())->get(route('profile.edit'))
            ->assertOk()->assertSee('data-table-output-template', false)
            ->assertSee('Choose columns')->assertSee('Download Excel')->assertSee('Print table');
    }

    public function test_contract_assessment_tables_are_excluded_from_shared_download_and_print_controls(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(UserRole::Administrator->value);
        $memo = ServiceDeficiencyMemo::factory()->create(['created_by' => $user->id]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 1,
            'source_stage' => WorkflowStepType::LineReview->value,
            'proposed_by' => $user->id, 'proposed_total' => '200', 'status' => 'proposed',
        ]);

        $response = $this->actingAs($user)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Contract assessment');

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $section = '//section[.//h3[normalize-space(.)="Contract assessment"]]';
        $this->assertSame(1, $xpath->query($section.'//table')->length);
        $this->assertSame(0, $xpath->query($section.'//table[not(ancestor-or-self::*[@data-table-output-ignore])]')->length);
    }

    public function test_every_application_role_can_print_its_displayed_table(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        foreach (UserRole::cases() as $role) {
            $user = User::factory()->create();
            $user->assignRole($role->value);
            $this->actingAs($user)->post('/tables/output', [...$this->payload(), 'format' => 'print'])
                ->assertOk()->assertSee('Employee ID');
        }
    }

    private function payload(): array
    {
        return [
            'format' => 'excel', 'title' => 'Table', 'columns' => ['Employee ID', 'Remarks'],
            'rows' => [['00123', '=HYPERLINK("https://example.test")'], ['0', '<script>alert(1)</script>']],
        ];
    }
}
