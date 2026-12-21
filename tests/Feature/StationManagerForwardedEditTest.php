<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use App\Services\ServiceDeficiencyMemoService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StationManagerForwardedEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sdm.require_contract_workflow', false);
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[DataProvider('incompleteStaffDetails')]
    public function test_sm_cannot_remove_required_staff_details_from_a_submitted_sdm(int $version, bool $forwarded, array $staffDetails, array $errors): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        if ($forwarded) {
            $this->forward($memo, $sm, $am);
        }
        $status = $memo->refresh()->status;
        $data = array_replace($this->editData(), $staffDetails);
        foreach ($staffDetails as $field => $value) {
            if ($value === null) {
                unset($data[$field]);
            }
        }

        $this->actingAs($sm)->from(route('sdm-memos.edit', $memo))
            ->post(route('sdm-memos.update', $memo), $data)
            ->assertRedirect(route('sdm-memos.edit', $memo))
            ->assertSessionHasErrors($errors);

        $this->assertDatabaseHas('service_deficiency_memos', [
            'id' => $memo->id,
            'staff_name' => 'Original staff',
            'employee_number' => 'OUT-ORIGINAL',
            'status' => $status->value,
        ]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.station_manager.edited']);
    }

    public static function incompleteStaffDetails(): iterable
    {
        foreach ([1, 2] as $version) {
            foreach ([false, true] as $forwarded) {
                $stage = $forwarded ? 'after forwarding' : 'before forwarding';
                foreach ([
                    'blank name' => [['staff_name' => ''], ['staff_name' => 'The staff name field is required.']],
                    'blank number' => [['employee_number' => ''], ['employee_number' => 'The employee number field is required.']],
                    'both blank' => [['staff_name' => '', 'employee_number' => ''], ['staff_name', 'employee_number']],
                    'whitespace' => [['staff_name' => '   ', 'employee_number' => '   '], ['staff_name', 'employee_number']],
                    'omitted' => [['staff_name' => null, 'employee_number' => null], ['staff_name', 'employee_number']],
                ] as $case => [$details, $errors]) {
                    yield "v{$version} {$stage}: {$case}" => [$version, $forwarded, $details, $errors];
                }
            }
        }
    }

    #[DataProvider('incompleteMandatoryDetails')]
    public function test_sm_cannot_remove_any_mandatory_details_from_a_submitted_sdm(int $version, bool $forwarded, array $changes, array $errors): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        if ($forwarded) {
            $this->forward($memo, $sm, $am);
        }
        $before = $memo->refresh()->getAttributes();
        $data = array_replace($this->editData(), $changes);
        foreach ($changes as $field => $value) {
            if ($value === null) {
                unset($data[$field]);
            }
        }

        $this->actingAs($sm)->from(route('sdm-memos.edit', $memo))
            ->post(route('sdm-memos.update', $memo), $data)
            ->assertRedirect(route('sdm-memos.edit', $memo))
            ->assertSessionHasErrors($errors);

        $this->assertSame($before, $memo->refresh()->getAttributes());
        $this->assertSame(DeficiencyType::Other, $memo->deficiencies()->sole()->type);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.station_manager.edited']);
    }

    public static function incompleteMandatoryDetails(): iterable
    {
        $cases = [
            'SDM type' => [['service_type' => ''], ['service_type']],
            'contractor' => [['contractor_id' => ''], ['contractor_id']],
            'incident date' => [['incident_date' => ''], ['incident_date']],
            'incident time' => [['incident_time' => ''], ['incident_time']],
            'deficiencies' => [['deficiencies' => []], ['deficiencies']],
            'blank Other Discrepancy remarks' => [['station_record_brief_remarks' => '   ', 'deficiency_remarks' => null], [
                'station_record_brief_remarks' => 'Enter remarks for Other Discrepancy.',
            ]],
            'omitted Other Discrepancy remarks' => [['deficiency_remarks' => null], [
                'station_record_brief_remarks' => 'Enter remarks for Other Discrepancy.',
            ]],
            'acknowledgement' => [['outsourced_staff_acknowledged' => '0'], [
                'outsourced_staff_acknowledged' => 'Confirm that you have received acknowledgement from outsourced staff.',
            ]],
            'omitted details' => [[
                'contractor_id' => null, 'incident_date' => null, 'incident_time' => null,
                'deficiencies' => null, 'outsourced_staff_acknowledged' => null,
            ], ['contractor_id', 'incident_date', 'incident_time', 'deficiencies', 'outsourced_staff_acknowledged']],
            'empty cash check' => [[
                'service_type' => SdmType::Ticketing->value,
                'deficiencies' => [DeficiencyType::CashCheck->value],
                'cash_check' => [],
            ], ['cash_check.amount' => 'Enter an excess amount, a short amount, or a hidden cash amount.']],
            'complaint station' => [[
                'deficiencies' => [DeficiencyType::PublicComplaint->value],
                'public_complaint' => ['number' => 'COMPLAINT-1', 'station_id' => ''],
            ], ['public_complaint.station_id']],
        ];
        foreach (['booked_shift_from', 'booked_shift_to', 'actual_reporting_time'] as $field) {
            $late = ['booked_shift_from' => '08:00', 'booked_shift_to' => '16:00', 'actual_reporting_time' => '08:15'];
            $late[$field] = '';
            $cases[$field] = [[
                'deficiencies' => [DeficiencyType::LateReporting->value],
                'late_reporting' => $late,
            ], ['late_reporting.'.$field]];
        }
        foreach (['check_date' => ['check_time' => '10:00'], 'check_time' => ['check_date' => '2026-08-01']] as $field => $cash) {
            $cases[$field] = [[
                'service_type' => SdmType::Ticketing->value,
                'deficiencies' => [DeficiencyType::CashCheck->value],
                'cash_check' => $cash,
            ], ['cash_check.'.$field]];
        }
        foreach ([1, 2] as $version) {
            foreach ([false, true] as $forwarded) {
                $stage = $forwarded ? 'after forwarding' : 'before forwarding';
                foreach ($cases as $case => [$changes, $errors]) {
                    yield "v{$version} {$stage}: {$case}" => [$version, $forwarded, $changes, $errors];
                }
            }
        }
    }

    public function test_submitted_sdm_edit_form_displays_station_controller_remarks_without_an_editable_field(): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager(2);

        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))
            ->assertOk()
            ->assertSee('Station Controller remarks')
            ->assertSee('(read-only)')
            ->assertDontSee('name="station_record_brief_remarks"', false);
    }

    #[TestWith([1, false])]
    #[TestWith([2, false])]
    #[TestWith([1, true])]
    #[TestWith([2, true])]
    public function test_sm_cannot_overwrite_station_controller_remarks_while_editing(int $version, bool $forwarded): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        $remarks = 'Original <station controller> observation.';
        $memo->update(['station_record_brief_remarks' => $remarks]);
        if ($forwarded) {
            $this->forward($memo, $sm, $am);
        }

        $response = $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $fields = (new \DOMXPath($document))->query('//textarea[@name="station_record_brief_remarks"] | //input[@name="station_record_brief_remarks"]');
        $this->assertSame(0, $fields->length);
        $response->assertSeeText($remarks)->assertDontSee($remarks, false);

        $this->post(route('sdm-memos.update', $memo), [
            ...$this->editData(),
            'station_record_brief_remarks' => 'Tampered station controller observation.',
        ])->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertSame($remarks, $memo->refresh()->station_record_brief_remarks);
        $this->assertSame('Corrected after forwarding', $memo->staff_name);
        $audit = $memo->auditLogs()->where('event', 'memo.station_manager.edited')->sole();
        $this->assertSame($remarks, $audit->before_values['station_record_brief_remarks']);
        $this->assertSame($remarks, $audit->after_values['station_record_brief_remarks']);
    }

    #[TestWith([[]])]
    #[TestWith([['station_record_brief_remarks' => '']])]
    public function test_sm_can_save_other_discrepancy_without_resubmitting_read_only_station_controller_remarks(array $remarksInput): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager(2);
        $memo->update(['station_record_brief_remarks' => 'Original Other Discrepancy explanation.']);
        $data = $this->editData();
        unset($data['deficiency_remarks']);

        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), [...$data, ...$remarksInput])
            ->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertSame('Original Other Discrepancy explanation.', $memo->refresh()->station_record_brief_remarks);
        $this->assertSame('Corrected after forwarding', $memo->staff_name);
    }

    public function test_service_preserves_station_controller_remarks_when_called_directly_by_sm(): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager(2);
        $memo->update(['station_record_brief_remarks' => 'Original station controller observation.']);

        app(ServiceDeficiencyMemoService::class)->updateDraft($memo, $sm, [
            ...$this->editData(),
            'station_record_brief_remarks' => 'Tampered through the service.',
        ]);

        $this->assertSame('Original station controller observation.', $memo->refresh()->station_record_brief_remarks);
        $this->assertSame('Corrected after forwarding', $memo->staff_name);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_cannot_change_original_sc_cash_check_or_deficiency_remarks(int $version): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager($version);
        $memo->update(['service_type' => SdmType::Ticketing]);
        $memo->deficiencies()->delete();
        $memo->deficiencies()->create(['type' => DeficiencyType::CashCheck, 'remarks' => 'Original SC deficiency observation.']);
        $memo->cashCheck()->create(['hidden_cash_amount' => 25, 'remarks' => 'Original SC cash observation.']);

        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertSeeText('Original SC cash observation.')
            ->assertDontSee('name="cash_check[remarks]"', false);
        $this->post(route('sdm-memos.update', $memo), [
            ...$this->editData(),
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'deficiency_remarks' => [DeficiencyType::CashCheck->value => 'Overwritten deficiency remark.'],
            'cash_check' => ['hidden_cash_amount' => '30', 'remarks' => 'Overwritten cash remark.'],
        ])->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertSame('Original SC cash observation.', $memo->fresh()->cashCheck->remarks);
        $this->assertSame('Original SC deficiency observation.', $memo->deficiencies()->sole()->remarks);
        $this->assertSame('30.00', $memo->fresh()->cashCheck->hidden_cash_amount);
    }

    public function test_service_cannot_overwrite_original_sc_section_remarks(): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager(2);
        $memo->update(['service_type' => SdmType::Ticketing]);
        $memo->deficiencies()->delete();
        $memo->deficiencies()->create(['type' => DeficiencyType::CashCheck, 'remarks' => 'Original SC deficiency remark.']);
        $memo->cashCheck()->create(['hidden_cash_amount' => 25, 'remarks' => 'Original SC cash remark.']);

        app(ServiceDeficiencyMemoService::class)->updateDraft($memo, $sm, [
            ...$this->editData(),
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'deficiency_remarks' => [DeficiencyType::CashCheck->value => 'Changed through service.'],
            'cash_check' => ['hidden_cash_amount' => '30', 'remarks' => 'Changed through service.'],
        ]);

        $this->assertSame('Original SC cash remark.', $memo->fresh()->cashCheck->remarks);
        $this->assertSame('Original SC deficiency remark.', $memo->deficiencies()->sole()->remarks);
    }

    #[TestWith([1, null])]
    #[TestWith([2, null])]
    #[TestWith([1, 'Previous SM observation.'])]
    #[TestWith([2, 'Previous SM observation.'])]
    public function test_sm_can_save_separate_remarks_while_editing_without_changing_sc_remarks(int $version, ?string $previousRemarks): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager($version);
        $memo->update(['station_record_brief_remarks' => 'Original SC observation.', 'sm_remarks' => $previousRemarks]);
        $memo->deficiencies()->sole()->update(['remarks' => 'Original SC deficiency observation.']);
        $remarks = "SM checked <station register>.\nVerified independently.";

        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertSee('name="sm_remarks"', false)
            ->assertDontSee('name="station_record_brief_remarks"', false);
        $this->post(route('sdm-memos.update', $memo), [
            ...$this->editData(),
            'sm_remarks' => $remarks,
            'station_record_brief_remarks' => 'Attempted SC overwrite.',
        ])->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertSame($remarks, $memo->refresh()->sm_remarks);
        $this->assertSame('Original SC observation.', $memo->station_record_brief_remarks);
        $this->assertSame('Original SC deficiency observation.', $memo->deficiencies()->sole()->remarks);
        $audit = $memo->auditLogs()->where('event', 'memo.station_manager.edited')->sole();
        $this->assertSame($previousRemarks, $audit->before_values['sm_remarks']);
        $this->assertSame($remarks, $audit->after_values['sm_remarks']);
        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee($remarks)->assertDontSee($remarks, false)->assertSeeText('Original SC observation.');
    }

    #[TestWith([[], 'Previous SM observation.'])]
    #[TestWith([['sm_remarks' => ''], null])]
    public function test_sm_edit_preserves_omitted_remarks_and_can_clear_their_own_remarks(array $input, ?string $expectedRemarks): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager(2);
        $memo->update(['station_record_brief_remarks' => 'Original SC observation.', 'sm_remarks' => 'Previous SM observation.']);

        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), [...$this->editData(), ...$input])
            ->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertSame($expectedRemarks, $memo->refresh()->sm_remarks);
        $this->assertSame('Original SC observation.', $memo->station_record_brief_remarks);
    }

    public function test_sm_edit_rejects_remarks_over_5000_characters_without_changing_the_memo(): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager(2);

        $this->actingAs($sm)->from(route('sdm-memos.edit', $memo))
            ->post(route('sdm-memos.update', $memo), [...$this->editData(), 'sm_remarks' => str_repeat('a', 5001)])
            ->assertRedirect(route('sdm-memos.edit', $memo))
            ->assertSessionHasErrors(['sm_remarks' => 'The SM remarks field must not be greater than 5000 characters.']);

        $this->assertNull($memo->refresh()->sm_remarks);
        $this->assertSame('Original staff', $memo->staff_name);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.station_manager.edited']);
    }

    public function test_sc_cannot_write_sm_remarks_when_editing_their_own_draft(): void
    {
        [$memo, , , $creator] = $this->memoAwaitingStationManager(1);
        $memo->update(['status' => MemoStatus::Draft, 'submitted_at' => null]);

        $this->actingAs($creator)->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertDontSee('name="sm_remarks"', false);
        $this->from(route('sdm-memos.edit', $memo))->post(route('sdm-memos.update', $memo), [
            ...$this->editData(), 'sm_remarks' => 'Impersonated SM remarks.',
        ])->assertRedirect(route('sdm-memos.edit', $memo))
            ->assertSessionHasErrors(['sm_remarks' => 'The SM remarks field is prohibited.']);

        $this->assertNull($memo->refresh()->sm_remarks);
    }

    public function test_service_rejects_sc_attempts_to_write_sm_remarks(): void
    {
        [$memo, , , $creator] = $this->memoAwaitingStationManager(1);
        $memo->update(['status' => MemoStatus::Draft, 'submitted_at' => null]);

        try {
            app(ServiceDeficiencyMemoService::class)->updateDraft($memo, $creator, [
                ...$this->editData(), 'sm_remarks' => 'Impersonated SM remarks.',
            ]);
            $this->fail('The service must authorize writing SM remarks.');
        } catch (AuthorizationException) {
            $this->assertNull($memo->refresh()->sm_remarks);
            $this->assertSame('Original staff', $memo->staff_name);
            $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.updated']);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    // public function test_sm_can_save_sm_remarks_on_a_station_controller_sdm(int $version): void
    // {
    //     [$memo, $sm, $am, $creator] = $this->memoAwaitingStationManager($version);
    //     $memo->update(['station_record_brief_remarks' => 'Original station controller observation.']);
    //     $show = route('sdm-memos.show', $memo);
    //     $remarks = "Checked <station register>.\nEntry confirmed.";

    //     $this->actingAs($creator)->get($show)->assertOk()->assertDontSeeText('SM remarks')
    //         ->assertSeeText('Original station controller observation.');
    //     $this->actingAs($sm)->get($show)->assertOk()->assertSeeText('Add SM remarks')
    //         ->assertDontSee('id="sm-remarks-heading"', false);
    //     $action = route('sdm-memos.remarks.update', $memo);
    //     $this->patch($action, [
    //         'sm_remarks' => $remarks,
    //         'staff_name' => 'Unrelated change',
    //     ])->assertSessionHasNoErrors()->assertRedirect($show);

    //     $this->assertSame($remarks, $memo->refresh()->sm_remarks);
    //     $this->assertSame('Original station controller observation.', $memo->station_record_brief_remarks);
    //     $this->assertSame('Original staff', $memo->staff_name);
    //     $this->assertSame($sm->id, $memo->updated_by);
    //     $this->assertSame($version === 2 ? MemoStatus::AwaitingStationManager : MemoStatus::Submitted, $memo->status);
    //     $audit = $memo->auditLogs()->where('event', 'memo.station_manager.edited')->sole();
    //     $this->assertSame($sm->id, $audit->actor_id);
    //     $this->assertNull($audit->before_values['sm_remarks']);
    //     $this->assertSame($remarks, $audit->after_values['sm_remarks']);
    //     $this->get($show)->assertOk()->assertSee($remarks)->assertDontSee($remarks, false)
    //         ->assertSeeText('Edit SM remarks')->assertDontSeeText('Add SM remarks');

    //     $this->forward($memo, $sm, $am);
    //     $this->patch($action, ['sm_remarks' => 'Corrected before review.'])
    //         ->assertSessionHasNoErrors()->assertRedirect($show);
    //     $this->actingAs($am)->get($show)->assertOk()->assertSeeTextInOrder(['SM remarks', 'Corrected before review.']);
    //     $this->actingAs($sm)->get($show)->assertOk()->assertDontSeeText('Edit SM remarks');
    //     $this->patch($action, ['sm_remarks' => 'Too late.'])->assertForbidden();
    //     $this->assertSame('Corrected before review.', $memo->refresh()->sm_remarks);
    // }

    public function test_sm_can_save_sm_remarks_on_a_station_controller_sdm(int $version): void
    {
        [$memo, $sm, $am, $creator] = $this->memoAwaitingStationManager($version);
        $memo->update(['station_record_brief_remarks' => 'Original station controller observation.']);
        $show = route('sdm-memos.show', $memo);
        $remarks = "Checked <station register>.\nEntry confirmed.";

        $this->actingAs($creator)->get($show)->assertOk()->assertDontSeeText('SM remarks')
            ->assertSeeText('Original station controller observation.');
        $response = $this->actingAs($sm)->get($show)->assertOk()
            ->assertDontSeeText('Add SM remarks')
            ->assertDontSee('name="sm_remarks"', false)
            ->assertDontSee('id="sm-remarks-heading"', false);
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $workflowRemarks = (new \DOMXPath($document))->query('//form[@action="'.route('sdm-memos.workflow.store', $memo).'"]//textarea[@name="remarks"]');
        $this->assertSame(1, $workflowRemarks->length, 'Keep one remarks field in the Action required form.');
        $action = route('sdm-memos.remarks.update', $memo);
        $this->patch($action, [
            'sm_remarks' => $remarks,
            'staff_name' => 'Unrelated change',
        ])->assertSessionHasNoErrors()->assertRedirect($show);

        $this->assertSame($remarks, $memo->refresh()->sm_remarks);
        $this->assertSame('Original station controller observation.', $memo->station_record_brief_remarks);
        $this->assertSame('Original staff', $memo->staff_name);
        $this->assertSame($sm->id, $memo->updated_by);
        $this->assertSame($version === 2 ? MemoStatus::AwaitingStationManager : MemoStatus::Submitted, $memo->status);
        $audit = $memo->auditLogs()->where('event', 'memo.station_manager.edited')->sole();
        $this->assertSame($sm->id, $audit->actor_id);
        $this->assertNull($audit->before_values['sm_remarks']);
        $this->assertSame($remarks, $audit->after_values['sm_remarks']);
        $this->get($show)->assertOk()->assertSee($remarks)->assertDontSee($remarks, false)
            ->assertDontSeeText('Edit SM remarks')->assertDontSeeText('Add SM remarks');

        $this->forward($memo, $sm, $am);
        $this->patch($action, ['sm_remarks' => 'Corrected before review.'])
            ->assertSessionHasNoErrors()->assertRedirect($show);
        $this->actingAs($am)->get($show)->assertOk()->assertSeeTextInOrder(['SM remarks', 'Corrected before review.']);
        $this->actingAs($sm)->get($show)->assertOk()->assertDontSeeText('Edit SM remarks');
        $this->patch($action, ['sm_remarks' => 'Too late.'])->assertForbidden();
        $this->assertSame('Corrected before review.', $memo->refresh()->sm_remarks);
    }

    public function test_only_an_authorized_sm_can_save_station_remarks_from_the_detail_page(): void
    {
        [$memo, , , $creator] = $this->memoAwaitingStationManager(2);
        $action = route('sdm-memos.remarks.update', $memo);
        $input = ['sm_remarks' => 'Station record note.'];

        $this->patch($action, $input)->assertRedirect(route('login'));
        $this->actingAs($creator)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSeeText('SM remarks');
        $this->patch($action, $input)->assertForbidden();
        $this->actingAs($this->user(UserRole::StationManager))->patch($action, $input)->assertForbidden();
        $this->assertNull($memo->refresh()->sm_remarks);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.station_manager.edited']);
    }

    public function test_sm_remarks_can_be_cleared_even_for_other_discrepancy(): void
    {
        [$memo, $sm, , $creator] = $this->memoAwaitingStationManager(2);
        $memo->update(['station_record_brief_remarks' => 'Other discrepancy explanation.']);
        $show = route('sdm-memos.show', $memo);
        $action = route('sdm-memos.remarks.update', $memo);

        $this->actingAs($sm)->from($show)->patch($action, ['sm_remarks' => str_repeat('a', 5001)])
            ->assertRedirect($show)->assertSessionHasErrors('sm_remarks');
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.station_manager.edited']);

        $this->patch($action, ['sm_remarks' => 'SM follow-up.'])->assertSessionHasNoErrors();
        $this->patch($action, ['sm_remarks' => ' '])->assertSessionHasNoErrors()->assertRedirect($show);
        $this->assertNull($memo->refresh()->sm_remarks);
        $this->actingAs($creator)->get($show)->assertOk()->assertDontSee('id="sm-remarks-heading"', false)
            ->assertDontSee('name="sm_remarks"', false)
            ->assertSeeText('Other discrepancy explanation.');
    }

    public function test_assigned_sm_cannot_add_sm_remarks_to_a_memo_created_by_a_station_manager(): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager(2);
        $memo->update(['created_by' => $sm->id]);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSeeText('SM remarks')->assertDontSeeText('Save remarks');
        $this->patch(route('sdm-memos.remarks.update', $memo), ['sm_remarks' => 'Outside this action’s scope.'])
            ->assertForbidden();
    }

    public function test_audited_legacy_sm_remarks_are_retained_alongside_the_original_remarks(): void
    {
        [$memo, $sm, , $creator] = $this->memoAwaitingStationManager(2);
        $memo->update(['station_record_brief_remarks' => 'Final SM observation.']);
        foreach ([['Original observation.', 'First SM observation.'], ['First SM observation.', 'Final SM observation.']] as [$before, $after]) {
            $memo->auditLogs()->create([
                'event' => 'memo.station_manager.edited',
                'actor_id' => $sm->id,
                'before_values' => ['station_record_brief_remarks' => $before],
                'after_values' => ['station_record_brief_remarks' => $after],
            ]);
        }

        $migration = require database_path('migrations/2026_12_02_120000_add_sm_remarks_to_service_deficiency_memos.php');
        $migration->down();
        $migration->up();

        $this->assertTrue($memo->refresh()->created_by_station_controller);
        $this->assertSame('Original observation.', $memo->station_record_brief_remarks);
        $this->assertSame('Final SM observation.', $memo->sm_remarks);
        $this->actingAs($creator)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSeeTextInOrder(['SM remarks', 'Final SM observation.', 'Original observation.']);
    }

    #[TestWith([1, 'late_reporting'])]
    #[TestWith([2, 'late_reporting'])]
    #[TestWith([1, 'cash_check'])]
    #[TestWith([2, 'cash_check'])]
    public function test_sm_can_save_complete_conditional_details_without_submission_recipient_fields(int $version, string $type): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager($version);
        $data = [
            ...$this->editData(),
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [$type],
            'late_reporting' => ['booked_shift_from' => '08:00', 'booked_shift_to' => '16:00', 'actual_reporting_time' => '08:15'],
            'cash_check' => ['hidden_cash_amount' => '25', 'remarks' => 'Cash check completed.'],
        ];

        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertSame($type, $memo->deficiencies()->sole()->type->value);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_can_correct_staff_details_and_forward_the_submitted_sdm(int $version): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);

        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), $this->editData())
            ->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));
        $this->forward($memo, $sm, $am);

        $this->assertDatabaseHas('service_deficiency_memos', [
            'id' => $memo->id,
            'staff_name' => 'Corrected after forwarding',
            'employee_number' => 'OUT-CORRECTED',
            'status' => $version === 2 ? MemoStatus::LineReview->value : MemoStatus::UnderReview->value,
        ]);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_cannot_mark_an_sdm_urgent_after_the_assigned_am_opens_it(int $version): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        $this->forward($memo, $sm, $am);
        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->assertNotNull($memo->refresh()->line_manager_opened_at);

        $this->actingAs($sm)->patch(route('sdm-memos.mark-urgent', $memo))->assertForbidden();

        $this->assertDatabaseHas('service_deficiency_memos', ['id' => $memo->id, 'is_urgent' => false]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.marked_urgent']);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_urgent_action_disappears_from_the_memo_list_and_detail_after_am_opens_the_sdm(int $version): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        $this->forward($memo, $sm, $am);
        $action = route('sdm-memos.mark-urgent', $memo);
        $pages = [route('sdm-memos.index'), route('sdm-memos.show', $memo)];
        foreach ($pages as $page) {
            $this->actingAs($sm)->get($page)->assertOk()->assertSee('action="'.$action.'"', false);
        }

        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();

        foreach ($pages as $page) {
            $this->actingAs($sm)->get($page)->assertOk()->assertDontSee('action="'.$action.'"', false);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_cannot_use_a_stale_model_to_mark_an_sdm_urgent_after_am_opens_it(int $version): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        $this->forward($memo, $sm, $am);
        $staleMemo = $memo->fresh();
        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();

        try {
            app(ServiceDeficiencyMemoService::class)->markUrgent($staleMemo, $sm);
            $this->fail('An AM first-open lock must reject an urgent change using a stale model.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('service_deficiency_memos', ['id' => $memo->id, 'is_urgent' => false]);
            $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.marked_urgent']);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_forwarding_sm_can_edit_until_the_assigned_am_first_opens_the_sdm(int $version): void
    {
        $this->travelTo(now()->startOfSecond());
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        $this->forward($memo, $sm, $am);
        $status = $memo->refresh()->status;
        $currentStepId = $memo->current_workflow_step_id;
        $submittedAt = $memo->submitted_at->toIso8601String();
        $this->travel(3)->days();

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee(route('sdm-memos.edit', $memo), false);
        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertOk();
        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), $this->editData())
            ->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $this->assertSame('Corrected after forwarding', $memo->refresh()->staff_name);
        $this->assertSame($status, $memo->status);
        $this->assertSame($currentStepId, $memo->current_workflow_step_id);
        $this->assertSame($submittedAt, $memo->submitted_at->toIso8601String());
        $editAudit = AuditLog::query()->where('event', 'memo.station_manager.edited')->sole();
        $this->assertSame($sm->id, $editAudit->actor_id);
        $this->assertSame('Original staff', $editAudit->before_values['staff_name']);
        $this->assertSame('Corrected after forwarding', $editAudit->after_values['staff_name']);
        $staleMemo = $memo->fresh();

        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();

        $openedAt = $memo->refresh()->line_manager_opened_at;
        $this->assertNotNull($openedAt);
        $this->assertTrue($openedAt->equalTo(now()));
        $audit = AuditLog::query()->where('event', 'memo.line_manager.opened')->sole();
        $this->assertSame($am->id, $audit->actor_id);
        $this->assertSame($memo->id, $audit->auditable_id);
        $this->assertNull($audit->before_values['line_manager_opened_at']);
        $this->assertSame($openedAt->toIso8601String(), $audit->after_values['line_manager_opened_at']);
        $this->travel(1)->hours();
        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->assertTrue($memo->refresh()->line_manager_opened_at->equalTo($openedAt));
        $this->assertSame(1, AuditLog::query()->where('event', 'memo.line_manager.opened')->count());

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSee(route('sdm-memos.edit', $memo), false);
        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertForbidden();
        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), $this->editData('Blocked stale form'))->assertForbidden();

        try {
            app(ServiceDeficiencyMemoService::class)->updateDraft($staleMemo, $sm, $this->editData('Blocked stale model'));
            $this->fail('An AM first-open lock must also reject a stale model.');
        } catch (AuthorizationException) {
            $this->assertSame('Corrected after forwarding', $memo->refresh()->staff_name);
        }
        $this->assertSame(1, AuditLog::query()->where('event', 'memo.station_manager.edited')->count());
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_only_the_assigned_am_opening_the_forwarded_sdm_locks_sm_editing(int $version): void
    {
        [$memo, $sm, $am, $creator] = $this->memoAwaitingStationManager($version);
        $otherAm = $this->user(UserRole::AssistantManager);
        $otherSm = $this->user(UserRole::StationManager);

        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->forward($memo, $sm, $am);
        $this->actingAs($otherAm)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->actingAs($creator)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->actingAs($am)->get(route('sdm-memos.index'))->assertOk();
        $this->actingAs($otherSm)->get(route('sdm-memos.edit', $memo))->assertForbidden();
        $this->actingAs($otherSm)->post(route('sdm-memos.update', $memo), $this->editData())->assertForbidden();

        $this->assertNull($memo->refresh()->line_manager_opened_at);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.line_manager.opened']);
        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertOk();
        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertForbidden();
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_am_handover_does_not_restore_sm_edit_access_after_the_first_open(int $version): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        $replacement = $this->user(UserRole::AssistantManager);
        $this->forward($memo, $sm, $am);
        $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();
        $openedAt = $memo->refresh()->line_manager_opened_at;

        $this->actingAs($am)->patch(route('sdm-memos.line-manager.update', $memo), [
            'line_manager_employee_number' => $replacement->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNotNull($openedAt);
        $this->assertTrue($memo->refresh()->line_manager_opened_at->equalTo($openedAt));
        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertForbidden();
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_cannot_edit_after_am_cancels_without_opening_the_detail_page(int $version): void
    {
        [$memo, $sm, $am] = $this->memoAwaitingStationManager($version);
        $this->forward($memo, $sm, $am);

        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'cancel',
            'remarks' => 'Cancelled by assigned AM.',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(MemoStatus::Cancelled, $memo->refresh()->status);
        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertForbidden();
        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), $this->editData())->assertForbidden();
    }

    #[TestWith([1, 'create'])]
    #[TestWith([1, 'edit'])]
    #[TestWith([2, 'edit'])]
    #[TestWith([1, 'show'])]
    #[TestWith([2, 'show'])]
    public function test_sm_confirmation_displays_only_memo_details_and_forwarding_recipient(int $version, string $page): void
    {
        [$memo, $sm] = $this->memoAwaitingStationManager($version);
        $this->withSession(['auth.station_id' => $memo->station_id]);

        $response = $this->actingAs($sm)->get($page === 'create'
            ? route('sdm-memos.create')
            : route('sdm-memos.'.$page, $memo))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $form = (new \DOMXPath($document))->query('//form[@data-confirmation-preview]')->item(0);
        $preview = json_decode($form->getAttribute('data-confirmation-preview'), true);
        $fields = json_decode($form->getAttribute('data-confirmation-fields'), true);

        $this->assertSame('false', $form->getAttribute('data-confirmation-show-action'));
        $this->assertSame('station-manager', $form->getAttribute('data-confirmation-layout'));
        $expectedLabels = [
            'Line', 'Station', 'Incident date', 'SDM type', 'Deficiencies',
            'Staff name', 'Staff employee number',
            ...($page === 'edit' ? [] : ['Forward to']),
        ];
        $actualLabels = array_column([...$preview, ...$fields], 'label');
        sort($expectedLabels);
        sort($actualLabels);

        $this->assertSame($expectedLabels, $actualLabels);
    }

    /** @return array{ServiceDeficiencyMemo, User, User, User} */
    private function memoAwaitingStationManager(int $version): array
    {
        $line = Line::query()->create(['code' => 'AM-OPEN', 'name' => 'AM Open Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'AM-OPEN-01', 'name' => 'AM Open Station', 'line_id' => $line->id, 'is_active' => true]);
        $creator = $this->user(UserRole::Station);
        $creator->update(['station_id' => $station->id]);
        $sm = $this->user(UserRole::StationManager);
        $am = $this->user(UserRole::AssistantManager);
        $contractor = Contractor::query()->create(['name' => 'AM Open Contractor', 'is_active' => true]);
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'AM-FIRST-OPEN',
            'station_id' => $station->id,
            'station_name' => $station->name,
            'line_name' => $line->name,
            'line_code' => $line->code,
            'staff_name' => 'Original staff',
            'employee_number' => 'OUT-ORIGINAL',
            'contractor_id' => $contractor->id,
            'incident_date' => '2026-08-18',
            'incident_time' => '10:30',
            'status' => $version === 2 ? MemoStatus::AwaitingStationManager->value : MemoStatus::Submitted->value,
            'workflow_version' => $version,
            'current_stage' => WorkflowStage::StationManager->value,
            'created_by' => $creator->id,
            'submitted_at' => now(),
        ]);
        $memo->deficiencies()->create(['type' => DeficiencyType::Other->value]);
        if ($version === 2) {
            $contract = ServiceContract::query()->create([
                'contract_group' => 'AM-FIRST-OPEN-CONTRACT',
                'contractor_id' => $contractor->id,
                'service_type' => SdmType::Cfs->value,
                'contract_number' => 'AM-OPEN-CONTRACT',
                'title' => 'AM Open Contract',
                'effective_from' => now()->subYear()->toDateString(),
                'effective_to' => now()->addYear()->toDateString(),
                'cmc_staff_id' => $this->user(UserRole::CmcStaff)->id,
                'status' => 'published',
            ]);
            $memo->update(['service_contract_id' => $contract->id, 'contractor_id' => $contractor->id]);
        }
        foreach ([WorkflowStage::StationManager, WorkflowStage::LineManager] as $index => $stage) {
            $assignee = $index === 0 ? $sm : $am;
            $attributes = [
                'role' => $version === 2 ? $stage->role()->value : $stage->value,
                'sequence' => $index + 1,
                'assigned_to' => $assignee->id,
                'assigned_name' => $assignee->name,
                'assigned_employee_number' => $assignee->employee_number,
                'decision' => 'pending',
            ];
            if ($version === 2) {
                $step = $memo->workflowSteps()->create([
                    ...$attributes,
                    'round' => 1,
                    'stage' => $index === 0 ? WorkflowStepType::StationManager->value : WorkflowStepType::LineReview->value,
                ]);
                if ($index === 0) {
                    $memo->update(['current_workflow_step_id' => $step->id]);
                }
            } else {
                $memo->approvals()->create($attributes);
            }
        }

        return [$memo, $sm, $am, $creator];
    }

    private function forward(ServiceDeficiencyMemo $memo, User $sm, User $am): void
    {
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'forward_to_employee_number' => $am->employee_number,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create(['employee_number' => 'EMP-'.(User::query()->count() + 1)]);
        $user->assignRole($role->value);

        return $user;
    }

    private function editData(string $staffName = 'Corrected after forwarding'): array
    {
        return [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => Contractor::query()->sole()->id,
            'incident_date' => '2026-08-18',
            'incident_time' => '10:30',
            'staff_name' => $staffName,
            'employee_number' => 'OUT-CORRECTED',
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::Other->value],
            'deficiency_remarks' => [DeficiencyType::Other->value => 'Updated before AM opened.'],
        ];
    }
}
