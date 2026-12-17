<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\OutsourcedStaff;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PenaltyLetterRegisterTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(UserRole $role = UserRole::CmcStaff): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role->value);
        $this->actingAs($user);

        return $user;
    }

    private function approved(string $serial, Contractor $contractor, array $attributes = []): ServiceDeficiencyMemo
    {
        $memo = ServiceDeficiencyMemo::factory()->for($contractor)->create([
            'serial_number' => $serial, 'status' => MemoStatus::PendingPenaltyLetter,
            'submitted_at' => '2026-10-10 09:00', 'incident_date' => '2026-09-01',
            'line_code' => '7', 'station_name' => 'Central', 'staff_name' => 'Anita',
            'employee_number' => '00172', ...$attributes,
        ]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'staff_action' => 'final_warning_2', 'proposed_total' => '1250.50',
            'status' => 'approved', 'approved_at' => '2026-10-20',
        ]);
        $memo->deficiencies()->create(['type' => DeficiencyType::LateReporting, 'remarks' => 'Reported 30 minutes late']);

        return $memo;
    }

    public function test_only_cmc_staff_can_access_the_register_and_both_outputs(): void
    {
        $this->get('/penalty-letters')->assertRedirect(route('login'));
        $this->signIn(UserRole::Administrator);

        $this->get(route('profile.edit'))->assertOk()->assertDontSee('Generate Penalty Letter');
        $this->get('/penalty-letters')->assertForbidden();
        $this->post('/penalty-letters/print')->assertForbidden();
        $this->post('/penalty-letters/download')->assertForbidden();
    }

    public function test_pending_table_uses_submission_date_and_approved_values_and_only_matches_staff_within_the_contractor(): void
    {
        $this->signIn();
        $agency = Contractor::factory()->create(['name' => 'Central Services']);
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '00172', 'gender' => 'Female', 'aadhaar_number' => '222233334444']);
        $memo = $this->approved('APPROVED-10', $agency);
        $memo->assessments()->create([
            'round' => 2, 'version' => 2, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'staff_action' => 'recall', 'proposed_total' => '99999', 'status' => 'proposed',
        ]);
        $this->approved('OTHER-CONTRACTOR', Contractor::factory()->create());
        $this->approved('CANCELLED-11', $agency, ['status' => MemoStatus::Cancelled]);
        ServiceDeficiencyMemo::factory()->create(['serial_number' => 'NO-APPROVAL', 'status' => MemoStatus::PendingPenaltyLetter]);
        ServiceDeficiencyMemo::factory()->create(['serial_number' => 'UNDER-REVIEW', 'status' => MemoStatus::DgmApproval]);

        $this->get(route('profile.edit'))->assertOk()->assertSee('Generate Penalty Letter')->assertSee(route('penalty-letters.index'));
        $response = $this->get('/penalty-letters')->assertOk()
            ->assertSee('Pending SDMs')->assertSee('Processed SDMs')->assertSee('Central Services')
            ->assertSee(route('sdm-memos.show', $memo).'#penalty-letter')
            ->assertSeeTextInOrder(['10-Oct-2026', 'APPROVED-10', 'L-7', 'Central', 'Ms. Anita', '00172', '222233334444',
                'Late reporting', 'Reported 30 minutes late', 'Final Warning 2', '1250.50'])
            ->assertDontSee('99999.00')->assertDontSee('CANCELLED-11')->assertDontSee('UNDER-REVIEW')->assertDontSee('NO-APPROVAL');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->get('/penalty-letters?tab=processed')->assertOk()->assertDontSee('APPROVED-10');
        $this->post('/penalty-letters', ['filters' => ['memo' => 'OTHER-CONTRACTOR']])
            ->assertOk()->assertSee('OTHER-CONTRACTOR')->assertDontSee('222233334444');
        $this->post('/penalty-letters/print', ['filters' => ['aadhaar' => '2222 3333 4444'], 'columns' => ['memo']])
            ->assertOk()->assertSee('APPROVED-10')->assertDontSee('OTHER-CONTRACTOR')->assertDontSee('222233334444');
    }

    public function test_legacy_aadhaar_identifiers_cannot_leak_into_the_file_number_column(): void
    {
        $this->signIn();
        $agency = Contractor::factory()->create();
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '00027', 'aadhaar_number' => '000000000123']);
        $this->approved('LEGACY-MATCH', $agency, ['employee_number' => '0000-0000-0123']);
        $this->approved('LEGACY-UNKNOWN', $agency, ['employee_number' => '000000000999']);
        $this->approved('LEGACY-MASKED', $agency, ['employee_number' => 'XXXX XXXX 0999']);

        $this->post('/penalty-letters/print', ['columns' => ['memo', 'number']])
            ->assertOk()->assertDontSee('0000-0000-0123')->assertDontSee('000000000999')
            ->assertDontSee('XXXX XXXX 0999')->assertSee('00027');
        $this->post('/penalty-letters', ['filters' => ['aadhaar' => '000000000123']])
            ->assertOk()->assertSee('LEGACY-MATCH')->assertSee('00027')->assertDontSee('LEGACY-UNKNOWN');
    }

    public function test_revoking_penalty_letter_permission_removes_the_link_and_blocks_unmasked_data(): void
    {
        $user = $this->signIn();
        $user->roles()->sole()->revokePermissionTo(UserPermission::ManagePenaltyLetters->value);
        $this->actingAs($user->fresh());

        $this->get(route('profile.edit'))->assertOk()->assertDontSee('Generate Penalty Letter');
        $this->post('/penalty-letters', ['tab' => 'processed'])->assertForbidden();
        $this->post('/penalty-letters/download')->assertForbidden();
        $this->post('/penalty-letters/print')->assertForbidden();
    }

    public function test_date_filter_accepts_the_short_year_and_the_displayed_four_digit_year(): void
    {
        $this->signIn();
        $agency = Contractor::factory()->create();
        $this->approved('OCTOBER-2026', $agency);
        $this->approved('OCTOBER-2025', $agency, ['submitted_at' => '2025-10-10']);

        $this->post('/penalty-letters', ['filters' => ['date' => '10-Oct-26']])
            ->assertOk()->assertSee('OCTOBER-2026')->assertDontSee('OCTOBER-2025');
        $this->post('/penalty-letters/print', ['filters' => ['date' => '10-Oct-2025']])
            ->assertOk()->assertSee('OCTOBER-2025')->assertDontSee('OCTOBER-2026');
    }

    public function test_issuing_a_letter_moves_the_memo_to_processed_and_reapproval_requires_a_new_letter(): void
    {
        Storage::fake('local');
        $user = $this->signIn();
        $memo = $this->approved('ISSUED-23', Contractor::factory()->create(), ['cmc_staff_id' => $user->id]);

        $this->post(route('sdm-memos.penalty-letter.store', $memo), [
            'issued_at' => '2026-10-22', 'delivery_details' => 'Signed copy delivered.',
            'letter' => UploadedFile::fake()->create('letter.pdf', 10, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/penalty-letters')->assertOk()->assertDontSee('ISSUED-23');
        $this->get('/penalty-letters?tab=processed')->assertOk()->assertSee('ISSUED-23');
        $this->post('/penalty-letters/print', ['tab' => 'processed', 'columns' => ['memo', 'action']])
            ->assertOk()->assertSee('ISSUED-23')->assertSee('Final Warning 2')->assertDontSee('1250.50');
        $memo->assessments()->update(['status' => 'superseded']);
        $memo->assessments()->create([
            'round' => 2, 'version' => 2, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'staff_action' => 'warning', 'proposed_total' => 0, 'status' => 'approved',
        ]);
        $memo->refresh()->update(['status' => MemoStatus::PendingPenaltyLetter]);

        $this->get('/penalty-letters?tab=processed')->assertOk()->assertDontSee('ISSUED-23');
        $this->post('/penalty-letters', ['filters' => ['penalty' => '0']])
            ->assertOk()->assertSee('ISSUED-23')->assertDontSee('1250.50');
    }

    public function test_contractor_all_column_filters_and_date_order_apply_before_pagination(): void
    {
        $this->signIn();
        $agency = Contractor::factory()->create();
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '00172', 'gender' => 'M', 'aadhaar_number' => '222233334444']);
        $this->approved('QUEUE-OLDER', $agency, ['submitted_at' => '2026-09-15']);
        $this->approved('QUEUE-NEWER', $agency);
        $this->approved('QUEUE-OTHER', Contractor::factory()->create());
        $this->get('/penalty-letters')->assertOk()->assertSeeTextInOrder(['QUEUE-NEWER', 'QUEUE-OLDER']);
        $this->post('/penalty-letters', ['contractor_id' => $agency->id, 'direction' => 'asc'])
            ->assertOk()->assertSeeTextInOrder(['QUEUE-OLDER', 'QUEUE-NEWER'])->assertDontSee('QUEUE-OTHER');

        $filters = [
            'sequence' => '1', 'date' => '10-Oct-2026', 'memo' => 'newer', 'line' => 'L-7', 'station' => 'cent',
            'name' => 'Mr. Anita', 'number' => '00172', 'aadhaar' => '33334444', 'discrepancies' => '30 min',
            'action' => 'warning 2', 'penalty' => '1250.50',
        ];
        $response = $this->post('/penalty-letters', ['filters' => $filters])->assertOk()
            ->assertSee('QUEUE-NEWER')->assertDontSee('QUEUE-OLDER')->assertDontSee('QUEUE-OTHER');
        foreach ($filters as $field => $value) {
            $response->assertSee('name="filters['.$field.']"', false);
            $this->post('/penalty-letters', ['filters' => [$field => in_array($field, ['sequence', 'penalty']) ? '999' : '88888']])
                ->assertOk()->assertDontSee('QUEUE-NEWER');
        }
    }

    public function test_filtered_print_and_editable_excel_include_all_pages_and_only_selected_columns(): void
    {
        $user = $this->signIn();
        $agency = Contractor::factory()->create();
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '00172', 'aadhaar_number' => '222233334444']);
        foreach (range(1, 11) as $day) {
            $this->approved('MATCH-'.$day, $agency, ['submitted_at' => sprintf('2026-09-%02d', $day)]);
        }
        $this->approved('EXCLUDED', $agency);
        $criteria = ['filters' => ['memo' => 'match'], 'direction' => 'asc', 'columns' => ['memo', 'number', 'penalty']];
        $this->post('/penalty-letters', $criteria)->assertOk()->assertDontSee('MATCH-11');
        $this->post('/penalty-letters', [...$criteria, 'page' => 2])->assertOk()->assertSee('MATCH-11');

        $this->post('/penalty-letters/print', $criteria)->assertOk()
            ->assertSeeTextInOrder(['MATCH-1', 'MATCH-11'])->assertDontSee('EXCLUDED')
            ->assertDontSee('222233334444')->assertDontSee('Aadhaar Number')->assertSee('data-table-print', false)
            ->assertSee('data-table-pagination-ignore', false);
        $response = $this->post('/penalty-letters/download', $criteria)->assertOk()->assertDownload('pending-sdms.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'penalty-register-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame('C12', $sheet->getHighestColumn().$sheet->getHighestRow());
            $this->assertSame(['Memo No.', 'File No.', 'Penalty on Contractor (in Rs.)'], $sheet->toArray()[0]);
            $this->assertSame('MATCH-1', $sheet->getCell('A2')->getValue());
            $this->assertSame('MATCH-11', $sheet->getCell('A12')->getValue());
            $this->assertSame('00172', $sheet->getCell('B2')->getValue());
            $this->assertSame(1250.5, $sheet->getCell('C2')->getValue());
            $this->assertFalse($sheet->getProtection()->isProtectionEnabled());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $this->post('/penalty-letters/print')->assertOk()->assertSee('Aadhaar Number')->assertSee('222233334444');
        $this->assertDatabaseHas('audit_logs', ['event' => 'penalty_letters.exported', 'actor_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'penalty_letters.printed', 'actor_id' => $user->id]);
        $this->assertStringNotContainsString('222233334444', AuditLog::all()->toJson());
        $this->assertSame(12, ServiceDeficiencyMemo::where('status', MemoStatus::PendingPenaltyLetter)->count());
    }

    public function test_form_defaults_to_all_columns_and_preserves_a_cleared_selection_when_filtering(): void
    {
        $this->signIn();
        $this->approved('ZERO-FILTERS', Contractor::factory()->create());

        $default = $this->get('/penalty-letters')->assertOk();
        $this->assertCount(11, $default->viewData('selected'));
        $this->post('/penalty-letters?tab=pending', [
            'choose_columns' => '1', 'contractor_id' => '', 'direction' => 'desc', 'per_page' => '10',
            'filters' => array_fill_keys($default->viewData('selected'), ''),
        ])->assertOk()->assertSee('ZERO-FILTERS')->assertViewHas('selected', []);
    }

    public function test_invalid_filters_and_column_choices_are_rejected(): void
    {
        $this->signIn();

        $this->postJson('/penalty-letters/download', [
            'tab' => 'all', 'contractor_id' => -1, 'direction' => 'bad', 'filters' => ['secret' => 'x'], 'columns' => ['id'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['tab', 'contractor_id', 'direction', 'filters', 'columns.0']);
        $this->postJson('/penalty-letters/print', ['columns' => []])->assertUnprocessable()->assertJsonValidationErrors('columns');
        $this->post('/penalty-letters/print', ['choose_columns' => 1, 'filters' => ['aadhaar' => '222233334444']])
            ->assertRedirect()->assertSessionHasErrors('columns')->assertSessionMissing('_old_input.filters.aadhaar');
    }
}
