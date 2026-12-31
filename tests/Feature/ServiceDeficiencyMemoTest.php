<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use App\Support\DeficiencyCatalog;
use App\Support\PenaltyClauseTemplates;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ServiceDeficiencyMemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sdm.require_contract_workflow', false);
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_create_form_loads_published_contractor_contracts_for_the_signed_in_station(): void
    {
        [$user, $line, $station] = $this->stationUserWithLine();
        $otherStation = Station::query()->create(['code' => 'OTHER', 'name' => 'Other station', 'line_id' => $line->id, 'is_active' => true]);
        $contractor = Contractor::query()->create(['name' => 'Ticketing Partner', 'is_active' => true]);
        $otherStationContractor = Contractor::query()->create(['name' => 'Other Station Partner', 'is_active' => true]);
        $draftContractor = Contractor::query()->create(['name' => 'Watch and Ward Partner', 'is_active' => true]);
        $inactive = Contractor::query()->create(['name' => 'Inactive Partner', 'is_active' => false]);
        $attributes = [
            'contract_group' => 'memo-contractor-lookup', 'version' => 1,
            'contractor_id' => $contractor->id, 'line_id' => $line->id, 'station_id' => $otherStation->id,
            'service_type' => SdmType::Ticketing, 'contract_number' => 'LOOKUP-1', 'title' => 'Ticketing contract',
            'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'status' => 'published',
        ];
        $mapped = ServiceContract::query()->create($attributes);
        $mapped->stations()->sync([$station->id]);
        ServiceContract::query()->create([...$attributes, 'contract_group' => 'unmapped', 'contract_number' => 'OTHER-STATION', 'contractor_id' => $otherStationContractor->id]);
        ServiceContract::query()->create([...$attributes, 'contract_group' => 'draft', 'contract_number' => 'DRAFT', 'station_id' => $station->id, 'status' => 'draft', 'contractor_id' => $draftContractor->id, 'service_type' => SdmType::WandW]);
        ServiceContract::query()->create([...$attributes, 'contract_group' => 'retired', 'contract_number' => 'RETIRED', 'station_id' => $station->id, 'status' => 'retired']);
        ServiceContract::query()->create([...$attributes, 'contract_group' => 'inactive', 'contract_number' => 'INACTIVE', 'station_id' => $station->id, 'contractor_id' => $inactive->id]);
        $legacy = ServiceContract::query()->create([...$attributes, 'contract_group' => 'legacy', 'contract_number' => 'LEGACY', 'station_id' => $station->id, 'service_type' => SdmType::Cfs]);
        $global = ServiceContract::query()->create([...$attributes, 'contract_group' => 'global', 'contract_number' => 'GLOBAL', 'station_id' => null]);
        $overridden = ServiceContract::query()->create([...$attributes, 'contract_group' => 'overridden', 'contract_number' => 'OVERRIDDEN', 'station_id' => $station->id]);
        $overridden->stations()->sync([$otherStation->id]);

        $response = $this->actingAs($user)->get(route('sdm-memos.create'))->assertOk();

        $contracts = $response->viewData('contractorContracts');
        $this->assertSame(collect([$mapped->id, $legacy->id, $global->id])->sort()->values()->all(), $contracts->pluck('id')->sort()->values()->all());
        $this->assertSame([
            'id' => $mapped->id,
            'contractor_id' => $contractor->id,
            'service_type' => 'token_vending',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
        ], $contracts->firstWhere('id', $mapped->id));
        $contractorIds = $response->viewData('contractorIdsByServiceType');
        $this->assertSame([$contractor->id, $otherStationContractor->id], $contractorIds->get(SdmType::Ticketing->value)->sort()->values()->all());
        $this->assertSame([$contractor->id], $contractorIds->get(SdmType::Cfs->value)->all());
        $this->assertSame([$draftContractor->id], $contractorIds->get(SdmType::WandW->value)->all());
        $response->assertSee('data-contractor-contracts=', false)
            ->assertSee('data-contractor-ids-by-service-type=', false)
            ->assertSee('x-model="contractorId"', false);
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_create_and_edit_forms_render_remarks_as_textareas(bool $stationManager, bool $editing): void
    {
        [$user, , $station] = $this->stationUserWithLine();
        if ($stationManager) {
            $user->syncRoles([UserRole::StationManager->value]);
        }
        $this->actingAs($user)->withSession(['auth.station_id' => $station->id]);
        $url = $editing
            ? route('sdm-memos.edit', $this->draft($user, SdmType::Cfs, 'REMARKS-TEST'))
            : route('sdm-memos.create');
        $remarksName = $stationManager ? 'deficiency_remarks[other]' : 'station_record_brief_remarks';

        $response = $this->get($url)->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $fields = (new \DOMXPath($document))->query('//textarea[@name="'.$remarksName.'"]');
        $this->assertSame(1, $fields->length, 'The remarks field must render as an editable textarea.');
        $this->assertSame('5000', $fields->item(0)->getAttribute('maxlength'));
        $response->assertSee('Maximum 5,000 characters.')
            ->assertDontSee('<x-remarks-input', false);
    }

    public function test_station_role_receives_memo_permissions_and_administrator_receives_all_permissions(): void
    {
        [$stationUser, , $station] = $this->stationUserWithLine();
        $stationManager = User::factory()->create();
        $stationManager->assignRole(UserRole::StationManager->value);
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);

        $this->assertTrue($stationUser->can(UserPermission::CreateMemos->value));
        $this->assertFalse($stationUser->can(UserPermission::ViewAllMemos->value));
        $this->assertTrue($stationManager->can(UserPermission::CreateMemos->value));
        $this->assertTrue($stationManager->can('create', ServiceDeficiencyMemo::class));
        $this->assertTrue($administrator->can(UserPermission::ViewAllMemos->value));
        $this->assertTrue($administrator->can(UserPermission::ManageLines->value));

        $this->withSession(['auth.station_id' => $station->id])
            ->actingAs($stationManager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Create SDM memo');

        $this->withSession(['auth.station_id' => $station->id])
            ->actingAs($stationManager)
            ->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee($station->code.' · '.$station->name);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_station_manager_can_create_and_submit_a_memo_for_the_station_selected_at_login(bool $fromDraft): void
    {
        [, $line, $station] = $this->stationUserWithLine();
        $stationManager = User::query()->role(UserRole::StationManager->value)->firstOrFail();
        $lineManager = User::query()->role(UserRole::AssistantManager->value)->firstOrFail();
        $inactiveLineManager = User::factory()->disabled()->create(['employee_number' => 'AM-INACTIVE']);
        $inactiveLineManager->assignRole(UserRole::AssistantManager->value);
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->post(route('login'), [
            'username' => $stationManager->name,
            'password' => 'password',
            'station_id' => $station->id,
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee($line->name)
            ->assertSee($station->code.' · '.$station->name)
            ->assertSee('name="line_manager_employee_number"', false)
            ->assertSee('x-data="employeeAutocomplete"', false)
            ->assertSee('data-candidates=', false)
            ->assertSee($lineManager->employee_number.' - '.$lineManager->name)
            ->assertDontSee($inactiveLineManager->employee_number.' - '.$inactiveLineManager->name)
            ->assertDontSee('name="station_manager_employee_number"', false)
            ->assertDontSee('name="station_record_brief_remarks"', false)
            ->assertSee('name="deficiency_remarks[misbehavior]"', false)
            ->assertDontSeeText('SM remarks');

        $memoData = [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-STAFF-1',
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::Misbehavior->value],
            'deficiency_remarks' => [DeficiencyType::Misbehavior->value => 'Test incident'],
        ];

        $this->post(route('sdm-memos.store-and-submit'), $memoData)
            ->assertSessionHasErrors('line_manager_employee_number');
        $this->post(route('sdm-memos.store-and-submit'), [...$memoData, 'line_manager_employee_number' => $inactiveLineManager->employee_number])
            ->assertSessionHasErrors('line_manager_employee_number');
        $this->post(route('sdm-memos.store-and-submit'), [...$memoData, 'line_manager_employee_number' => $stationManager->employee_number])
            ->assertSessionHasErrors('line_manager_employee_number');
        if ($fromDraft) {
            $draft = $this->draft($stationManager, SdmType::Cfs, 'SM-SUBMIT');
            $submissionUrl = route('sdm-memos.submit', $draft);
        } else {
            $submissionUrl = route('sdm-memos.store-and-submit');
        }

        $this->post($submissionUrl, [...$memoData, 'line_manager_employee_number' => $lineManager->employee_number])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHas('status', 'SDM submitted successfully.');

        $memo = ServiceDeficiencyMemo::query()->whereNotNull('submitted_at')->sole();
        $this->assertSame($station->id, $memo->station_id);
        $this->assertSame($line->name, $memo->line_name);
        $this->assertSame(MemoStatus::UnderReview, $memo->status);
        $this->assertSame(WorkflowStage::LineManager, $memo->current_stage);
        $this->assertSame($lineManager->id, $memo->approvals()->where('role', WorkflowStage::LineManager->value)->value('assigned_to'));
        $this->assertFalse($memo->created_by_station_controller);
        $this->assertSame('Test incident', $memo->deficiencies()->sole()->remarks);
        $this->actingAs($lineManager)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSeeText('Test incident')->assertDontSeeText('SM remarks');
    }

    public function test_station_login_selection_defaults_the_create_form_station_and_line(): void
    {
        [$user] = $this->stationUserWithLine();
        $line = Line::query()->create(['code' => 'BLUE', 'name' => 'Blue Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'BLUE-01', 'name' => 'Blue Station', 'line_id' => $line->id, 'is_active' => true]);

        $this->post(route('login'), ['username' => $user->name, 'password' => 'password'])
            ->assertSessionHasErrors('station_id');

        $this->post(route('login'), ['username' => $user->name, 'password' => 'password', 'station_id' => $station->id])
            ->assertRedirect(route('sdm-memos.create', absolute: false))
            ->assertSessionHas('auth.station_id', $station->id);
        $this->assertAuthenticatedAs($user);

        $this->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee($line->code.' · '.$line->name)
            ->assertSee($station->code.' · '.$station->name);
    }

    #[TestWith(['1', 'L-1'])]
    #[TestWith(['2', 'L-2'])]
    #[TestWith(['10', 'L-10'])]
    #[TestWith(['6N', 'L-6N'])]
    #[TestWith(['L-1', 'L-1'])]
    #[TestWith(['RED', 'RED'])]
    #[TestWith(['AEL', 'AEL'])]
    public function test_create_form_displays_the_line_code_and_station_name_beside_memo_details(string $lineCode, string $expectedLine): void
    {
        [$user, , $station] = $this->stationUserWithLine($lineCode);

        $this->actingAs($user)
            ->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSeeInOrder([
                'Memo details',
                'data-memo-location',
                '['.$expectedLine.' . '.$station->name.']',
            ], false);
    }

    public function test_cash_check_official_fields_default_to_the_logged_in_user_and_remain_editable(): void
    {
        [$user] = $this->stationUserWithLine();
        $user->update([
            'name' => 'Inspecting Officer',
            'designation' => 'Station Controller',
            'employee_number' => 'EMP-INSPECT-01',
        ]);

        $response = $this->actingAs($user)
            ->get(route('sdm-memos.create'))
            ->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);

        foreach ([
            'cash_check[checking_official_name]' => $user->name,
            'cash_check[checking_official_designation]' => $user->designation,
            'cash_check[checking_official_employee_number]' => $user->employee_number,
        ] as $name => $expectedValue) {
            $input = $xpath->query(sprintf('//input[@name="%s"]', $name))->item(0);

            $this->assertInstanceOf(\DOMElement::class, $input);
            $this->assertSame($expectedValue, $input->getAttribute('value'));
            $this->assertFalse($input->hasAttribute('readonly'));
            $this->assertFalse($input->hasAttribute('disabled'));
        }
    }

    public function test_cash_check_time_defaults_to_the_current_ist_time_on_the_create_form(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 10:07:30', 'UTC'));
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('id="cash_check_time" type="time" name="cash_check[check_time]" value="15:37"', false);
    }

    public function test_cash_check_time_preserves_previously_entered_input_on_the_create_form(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 10:07:30', 'UTC'));
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)
            ->withSession(['_old_input' => ['cash_check' => ['check_time' => '09:20']]])
            ->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('id="cash_check_time" type="time" name="cash_check[check_time]" value="09:20"', false);
    }

    public function test_cash_check_time_preserves_the_saved_time_on_the_edit_form(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 10:07:30', 'UTC'));
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Ticketing, 'CASH-TIME');
        $memo->cashCheck()->create(['checked_at' => '2026-11-04 08:25:00']);

        $this->actingAs($user)->get(route('sdm-memos.edit', $memo))
            ->assertOk()
            ->assertSee('id="cash_check_time" type="time" name="cash_check[check_time]" value="08:25"', false);
    }

    public function test_cash_check_form_has_one_amount_with_exclusive_excess_short_radios_and_separate_hidden_cash(): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('Excess amount')
            ->assertSee('Short amount')
            ->assertSee('Hidden cash amount')
            ->assertSee('name="cash_check[amount_type]" value="excess"', false)
            ->assertSee('name="cash_check[amount_type]" value="short"', false)
            ->assertSee('name="cash_check[amount]"', false)
            ->assertSee('name="cash_check[hidden_cash_amount]"', false)
            ->assertDontSee('name="cash_check[excess_amount]"', false)
            ->assertDontSee('name="cash_check[short_amount]"', false)
            ->assertDontSee('name="cash_check[difference_amount]"', false);

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(2, $xpath->query('//input[@type="radio" and @name="cash_check[amount_type]"]')->length);
        $this->assertSame(0, $xpath->query('//input[@name="cash_check[amount_type]" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//input[@type="number" and @name="cash_check[amount]"]')->length);
        $this->assertSame(1, $xpath->query('//button[@type="button" and normalize-space(.)="Clear selection"]')->length);
        foreach (['amount', 'hidden_cash_amount'] as $field) {
            $input = $xpath->query('//input[@name="cash_check['.$field.']"]')->item(0);
            $this->assertSame('1', $input->getAttribute('min'));
            $this->assertSame('1', $input->getAttribute('step'));
            $this->assertSame('9999999999', $input->getAttribute('max'));
        }
    }

    #[DataProvider('invalidPositiveWholeCashAmounts')]
    public function test_cash_amounts_reject_values_other_than_positive_whole_numbers(string $field, string $amount): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => 'short', $field => $amount],
        ])->assertSessionHasErrors('cash_check.'.$field);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.created']);
    }

    public static function invalidPositiveWholeCashAmounts(): array
    {
        $cases = [];
        foreach (['amount', 'hidden_cash_amount', 'excess_amount', 'short_amount'] as $field) {
            foreach (['0', '-1', '1.5', '1.0', '1e2', 'invalid', '10000000000'] as $amount) {
                $cases[$field.' = '.$amount] = [$field, $amount];
            }
        }

        return $cases;
    }

    #[TestWith([null])]
    #[TestWith([[]])]
    #[TestWith([['amount' => '', 'hidden_cash_amount' => '']])]
    #[TestWith([['amount_type' => 'excess']])]
    #[TestWith([['amount_type' => 'short']])]
    #[TestWith([['checking_official_name' => 'Checking Officer', 'remarks' => 'Inspection completed.']])]
    #[TestWith([['amount' => '', 'difference_amount' => '-50']])]
    public function test_cash_mismatch_draft_can_be_created_without_any_amount(?array $cash): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            ...($cash === null ? [] : ['cash_check' => $cash]),
        ])->assertSessionHasNoErrors();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $response->assertRedirectToRoute('sdm-memos.edit', $memo);
        $this->assertSame(MemoStatus::Draft, $memo->status);
        $this->assertNull($memo->cashCheck->difference_amount);
        $this->assertNull($memo->cashCheck->hidden_cash_amount);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.created', 'auditable_id' => $memo->id]);
    }

    #[TestWith(['sdm-memos.store-and-submit'])]
    #[TestWith(['sdm-memos.submit'])]
    public function test_cash_mismatch_requires_an_amount_when_submitting(string $route): void
    {
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Ticketing, 'CASH-REQUIRED');
        $memo->deficiencies()->create(['type' => DeficiencyType::CashCheck->value]);
        $memo->cashCheck()->create(['difference_amount' => '-50.00', 'hidden_cash_amount' => '25.00']);
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->actingAs($user)->post(route($route, $route === 'sdm-memos.submit' ? $memo : []), [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '09:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-CASH',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount' => '', 'hidden_cash_amount' => '', 'remarks' => 'Inspection completed.'],
        ])->assertSessionHasErrors([
            'cash_check.amount' => 'Enter an excess amount, a short amount, or a hidden cash amount.',
        ]);

        $memo->refresh();
        $this->assertSame(MemoStatus::Draft, $memo->status);
        $this->assertSame('-50.00', $memo->cashCheck->difference_amount);
        $this->assertSame('25.00', $memo->cashCheck->hidden_cash_amount);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.updated']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    public function test_cash_mismatch_amounts_can_all_be_cleared_when_updating_a_draft(): void
    {
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Ticketing, 'CASH-DRAFT-CLEAR');
        $memo->deficiencies()->create(['type' => DeficiencyType::CashCheck->value]);
        $memo->cashCheck()->create(['difference_amount' => '-50.00', 'hidden_cash_amount' => '25.00']);

        $this->actingAs($user)->from(route('sdm-memos.edit', $memo))->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => '', 'amount' => '', 'hidden_cash_amount' => ''],
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('sdm-memos.index');

        $memo->refresh();
        $this->assertSame(MemoStatus::Draft, $memo->status);
        $this->assertNull($memo->cashCheck->difference_amount);
        $this->assertNull($memo->cashCheck->hidden_cash_amount);
        $audit = $memo->auditLogs()->where('event', 'memo.updated')->sole();
        $this->assertSame('-50.00', data_get($audit->before_values, 'cash_check.difference_amount'));
        $this->assertNull(data_get($audit->after_values, 'cash_check.difference_amount'));
        $this->assertNull(data_get($audit->after_values, 'cash_check.hidden_cash_amount'));
    }

    #[TestWith([['amount_type' => 'excess', 'amount' => '25'], '25.00', null])]
    #[TestWith([['amount_type' => 'short', 'amount' => '25'], '-25.00', null])]
    #[TestWith([['hidden_cash_amount' => '25'], null, '25.00'])]
    #[TestWith([['amount' => '', 'hidden_cash_amount' => '25'], null, '25.00'])]
    #[TestWith([['excess_amount' => '25'], '25.00', null])]
    #[TestWith([['short_amount' => '25'], '-25.00', null])]
    public function test_cash_mismatch_accepts_any_one_cash_amount(array $cash, ?string $difference, ?string $hidden): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => $cash,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame($difference, $memo->cashCheck->difference_amount);
        $this->assertSame($hidden, $memo->cashCheck->hidden_cash_amount);
        $audit = AuditLog::query()->where('event', 'memo.created')->sole();
        $this->assertSame($difference, data_get($audit->after_values, 'cash_check.difference_amount'));
        $this->assertSame($hidden, data_get($audit->after_values, 'cash_check.hidden_cash_amount'));
    }

    public function test_invalid_cash_amount_errors_are_displayed_beside_the_amount_fields(): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->followingRedirects()->from(route('sdm-memos.create'))->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => 'excess', 'amount' => '1.5', 'hidden_cash_amount' => '0'],
        ])->assertOk()->assertViewHas('errors', fn ($errors): bool => $errors->has('cash_check.amount') && $errors->has('cash_check.hidden_cash_amount'));
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        foreach (['cash_check_amount_error', 'cash_check_hidden_cash_amount_error'] as $id) {
            $error = $xpath->query('//*[@id="'.$id.'"]')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $error);
            $this->assertSame('Enter a whole number greater than 0.', trim($error->textContent));
        }
    }

    public function test_clearing_a_saved_cash_mismatch_removes_its_type_and_amount_and_preserves_hidden_cash(): void
    {
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Ticketing, 'CASH-CLEAR');
        $memo->cashCheck()->create(['difference_amount' => '-50.00', 'hidden_cash_amount' => '25.00']);

        $this->actingAs($user)->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount' => '', 'hidden_cash_amount' => '25'],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $memo->refresh();
        $this->assertNull($memo->cashCheck->difference_amount);
        $this->assertNull($memo->cashCheck->amount_type);
        $this->assertSame('25.00', $memo->cashCheck->hidden_cash_amount);
        $audit = AuditLog::query()->where('event', 'memo.updated')->where('auditable_id', $memo->id)->sole();
        $this->assertSame('-50.00', data_get($audit->before_values, 'cash_check.difference_amount'));
        $this->assertNull(data_get($audit->after_values, 'cash_check.difference_amount'));
        $this->assertSame('25.00', data_get($audit->after_values, 'cash_check.hidden_cash_amount'));

        $response = $this->get(route('sdm-memos.edit', $memo))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//input[@name="cash_check[amount_type]" and @checked]')->length);
        $this->assertSame('', $xpath->query('//input[@name="cash_check[amount]"]')->item(0)->getAttribute('value'));
    }

    #[TestWith(['sdm-memos.update', 'amount'])]
    #[TestWith(['sdm-memos.update', 'hidden_cash_amount'])]
    #[TestWith(['sdm-memos.submit', 'amount'])]
    #[TestWith(['sdm-memos.submit', 'hidden_cash_amount'])]
    public function test_invalid_cash_amounts_cannot_update_or_submit_an_existing_memo(string $route, string $field): void
    {
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Ticketing, 'CASH-INVALID');
        $memo->deficiencies()->create(['type' => DeficiencyType::CashCheck->value]);
        $memo->cashCheck()->create(['difference_amount' => '-50.00', 'hidden_cash_amount' => '25.00']);
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->actingAs($user)->post(route($route, $memo), [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '09:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-CASH',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => 'short', 'amount' => '50', 'hidden_cash_amount' => '25', $field => '1.5'],
        ])->assertSessionHasErrors(['cash_check.'.$field => 'Enter a whole number greater than 0.']);

        $memo->refresh();
        $this->assertSame(MemoStatus::Draft, $memo->status);
        $this->assertSame('-50.00', $memo->cashCheck->difference_amount);
        $this->assertSame('25.00', $memo->cashCheck->hidden_cash_amount);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.updated']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    #[TestWith(['excess', '50', '50.00', '50.00', '', '50'])]
    #[TestWith(['short', '50', '-50.00', '', '50.00', '50'])]
    #[TestWith(['excess', '1', '1.00', '1.00', '', '1'])]
    #[TestWith(['short', '9999999999', '-9999999999.00', '', '9999999999.00', '9999999999'])]
    public function test_cash_amount_and_radio_choice_are_saved_audited_and_restored_on_edit(string $type, ?string $amount, ?string $difference, string $savedExcess, string $savedShort, string $savedAmount): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => $type, 'amount' => $amount, 'hidden_cash_amount' => '25'],
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame($difference, $memo->cashCheck->difference_amount);
        $this->assertSame('25.00', $memo->cashCheck->hidden_cash_amount);
        $audit = AuditLog::query()->where('auditable_type', ServiceDeficiencyMemo::class)->where('auditable_id', $memo->id)->latest('id')->firstOrFail();
        $this->assertSame($difference, data_get($audit->after_values, 'cash_check.difference_amount'));
        $this->assertSame('25.00', data_get($audit->after_values, 'cash_check.hidden_cash_amount'));
        $this->assertSame($savedExcess === '' ? null : $savedExcess, data_get($audit->after_values, 'cash_check.excess_amount'));
        $this->assertSame($savedShort === '' ? null : $savedShort, data_get($audit->after_values, 'cash_check.short_amount'));

        $edit = $this->get(route('sdm-memos.edit', $memo))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($edit->getContent());
        $xpath = new \DOMXPath($document);
        foreach (['amount' => $savedAmount, 'hidden_cash_amount' => '25'] as $field => $expected) {
            $input = $xpath->query(sprintf('//input[@name="cash_check[%s]"]', $field))->item(0);
            $this->assertInstanceOf(\DOMElement::class, $input);
            $this->assertSame($expected, $input->getAttribute('value'));
        }
        $radio = $xpath->query('//input[@name="cash_check[amount_type]" and @checked]');
        $this->assertSame(1, $radio->length);
        $this->assertSame($type, $radio->item(0)->getAttribute('value'));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    public function test_blank_cash_amount_does_not_require_or_restore_a_default_type(?string $amount): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount' => $amount, 'hidden_cash_amount' => '25'],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertNull($memo->cashCheck->difference_amount);
        $this->assertSame('25.00', $memo->cashCheck->hidden_cash_amount);
        $response = $this->get(route('sdm-memos.edit', $memo))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//input[@name="cash_check[amount_type]" and @checked]')->length);
    }

    #[TestWith(['excess_amount', '-1'])]
    #[TestWith(['short_amount', '-1'])]
    #[TestWith(['excess_amount', '10000000000'])]
    #[TestWith(['short_amount', 'invalid'])]
    public function test_invalid_cash_amounts_are_rejected(string $field, string $amount): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => [$field => $amount],
        ])->assertSessionHasErrors('cash_check.'.$field);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
    }

    public function test_excess_and_short_amounts_cannot_both_be_positive(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['excess_amount' => '10', 'short_amount' => '20'],
        ])->assertSessionHasErrors([
            'cash_check.excess_amount' => 'Enter either an excess amount or a short amount, not both.',
            'cash_check.short_amount' => 'Enter either an excess amount or a short amount, not both.',
        ]);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
    }

    public function test_cash_amount_edits_replace_the_previous_amount_and_audit_the_change(): void
    {
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Ticketing, 'CASH-EDIT');
        $memo->cashCheck()->create(['difference_amount' => '-50.25', 'hidden_cash_amount' => '25.75']);

        $this->actingAs($user)->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => 'excess', 'amount' => '12', 'hidden_cash_amount' => null],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $memo->refresh();
        $this->assertSame('12.00', $memo->cashCheck->difference_amount);
        $this->assertNull($memo->cashCheck->hidden_cash_amount);
        $audit = AuditLog::query()->where('event', 'memo.updated')->where('auditable_id', $memo->id)->sole();
        $this->assertSame('50.25', data_get($audit->before_values, 'cash_check.short_amount'));
        $this->assertSame('12.00', data_get($audit->after_values, 'cash_check.excess_amount'));
        $this->assertNull(data_get($audit->after_values, 'cash_check.short_amount'));

        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSeeInOrder(['Excess amount', '12.00', 'Short amount', 'Hidden cash amount']);
    }

    public function test_invalid_cash_amount_submission_preserves_the_amount_radio_choice_and_hidden_cash(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->from(route('sdm-memos.create'))->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => 'short', 'amount' => '-20.50', 'hidden_cash_amount' => '30.75'],
        ])->assertRedirect(route('sdm-memos.create'))->assertSessionHasErrors('cash_check.amount');

        $response = $this->get(route('sdm-memos.create'))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        foreach (['amount' => '-20.50', 'hidden_cash_amount' => '30.75'] as $field => $expected) {
            $input = $xpath->query(sprintf('//input[@name="cash_check[%s]"]', $field))->item(0);
            $this->assertInstanceOf(\DOMElement::class, $input);
            $this->assertSame($expected, $input->getAttribute('value'));
        }
        $radio = $xpath->query('//input[@name="cash_check[amount_type]" and @checked]');
        $this->assertSame(1, $radio->length);
        $this->assertSame('short', $radio->item(0)->getAttribute('value'));
    }

    #[TestWith(['excess', '-1', 'cash_check.amount'])]
    #[TestWith(['short', '10000000000', 'cash_check.amount'])]
    #[TestWith(['short', 'invalid', 'cash_check.amount'])]
    #[TestWith(['both', '10', 'cash_check.amount_type'])]
    #[TestWith([null, '10', 'cash_check.amount_type'])]
    #[TestWith([null, '0', 'cash_check.amount_type'])]
    #[TestWith(['', '10', 'cash_check.amount_type'])]
    #[TestWith([['excess', 'short'], '10', 'cash_check.amount_type'])]
    public function test_cash_amount_requires_a_valid_single_type_and_positive_whole_amount(string|array|null $type, string $amount, string $error): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => ['amount_type' => $type, 'amount' => $amount],
        ])->assertSessionHasErrors($error);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
    }

    public function test_create_form_provides_every_ssc_penalty_clause_for_each_sdm_type(): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)
            ->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('data-deficiency-options=', false)
            ->assertViewHas('deficiencyOptionsByType');

        $optionsByType = $response->viewData('deficiencyOptionsByType');
        foreach (SdmType::cases() as $type) {
            $expectedDescriptions = collect(PenaltyClauseTemplates::for($type))
                ->pluck('description')
                ->map(fn (string $description): string => match ($description) {
                    'Public complaint on any account in a proved case of deficiency' => 'Proved Public complaint on any account',
                    'Overcharging in proved cases' => 'Proved Overcharging cases',
                    default => $description,
                });
            if ($type !== SdmType::BaggageHandling) {
                $expectedDescriptions->splice(3, 1, [
                    'Late reporting',
                    'Leaving duty before scheduled time or leaving without informing the on-duty SM/SC',
                ]);
            }
            if ($type === SdmType::Ticketing) {
                $expectedDescriptions->splice(14, 1, ['Working at TOM with personal cash', 'Indulgence in malpractices']);
            }
            $expectedDescriptions = $expectedDescriptions->push(DeficiencyType::Other->label())->all();
            $options = collect($optionsByType[$type->value] ?? []);

            $this->assertSame(
                $expectedDescriptions,
                $options->pluck('label')->all(),
                "Unexpected deficiency labels for {$type->value}.",
            );
        }
    }

    public function test_a_deficiency_must_belong_to_the_selected_sdm_type(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'deficiencies' => ['undervalued_tickets'],
        ])->assertSessionHasErrors('deficiencies.0');

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => ['undervalued_tickets'],
        ])->assertRedirect();

        $this->assertSame('undervalued_tickets', ServiceDeficiencyMemo::query()->sole()->deficiencies()->sole()->type->value);
    }

    #[TestWith([SdmType::Cfs])]
    #[TestWith([SdmType::Ticketing])]
    #[TestWith([SdmType::WandW])]
    #[TestWith([SdmType::Marshal])]
    public function test_leaving_duty_is_separate_from_late_reporting_and_can_be_submitted_without_reporting_times(SdmType $type): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Duty Partner', 'is_active' => true]);

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertViewHas('deficiencyOptionsByType', function (array $options) use ($type): bool {
                return array_slice($options[$type->value], 3, 2) === [
                    ['value' => 'late_reporting', 'label' => 'Late reporting', 'serial_number' => 4],
                    ['value' => 'leaving_duty', 'label' => 'Leaving duty before scheduled time or leaving without informing the on-duty SM/SC', 'serial_number' => 4],
                ];
            });

        $this->post(route('sdm-memos.store-and-submit'), [
            'service_type' => $type->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '16:30',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-DUTY',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => ['leaving_duty'],
            'deficiency_remarks' => ['leaving_duty' => 'Left without informing the on-duty SM.'],
        ])->assertRedirect(route('sdm-memos.index'))->assertSessionHasNoErrors();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $deficiency = $memo->deficiencies()->sole();
        $this->assertSame('leaving_duty', $deficiency->type->value);
        $this->assertSame('Left without informing the on-duty SM.', $deficiency->remarks);
        $this->assertNull($deficiency->lateReporting);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.submitted', 'auditable_id' => $memo->id]);
        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Leaving duty before scheduled time or leaving without informing the on-duty SM/SC');
    }

    public function test_existing_ticketing_draft_can_keep_its_original_combined_deficiency(): void
    {
        [$user] = $this->stationUserWithLine();
        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
        ])->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $legacyType = DeficiencyType::PersonalCashOrMalpractice->value;
        $memo->deficiencies()->create(['type' => $legacyType, 'remarks' => 'Original incident wording.']);

        $this->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertSee('Working at TOM with personal cash or indulgence in malpractices');
        $this->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => [$legacyType],
            'deficiency_remarks' => [$legacyType => 'Original incident wording.'],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('memo_deficiencies', [
            'memo_id' => $memo->id,
            'type' => $legacyType,
            'remarks' => 'Original incident wording.',
        ]);
    }

    public function test_station_user_can_save_a_draft_with_every_available_deficiency(): void
    {
        Storage::fake('local');
        [$user, , $station] = $this->stationUserWithLine();
        $types = DeficiencyCatalog::valuesFor(SdmType::Ticketing);

        $response = $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => $types,
            'public_complaint' => ['number' => 'PC-6', 'station_id' => $station->id],
            'attachments' => [UploadedFile::fake()->create('complaint.pdf', 10, 'application/pdf')],
            'overcharge_amount' => '25.50',
        ]);

        $response->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $response->assertRedirect(route('sdm-memos.edit', $memo));
        $this->assertSame($types, $memo->deficiencies()->orderBy('id')->pluck('type')->map(fn (DeficiencyType $type): string => $type->value)->all());
    }

    public function test_station_user_can_save_partial_draft_but_submission_is_strict(): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'CFS-100',
        ]);
        $memo = ServiceDeficiencyMemo::query()->sole();
        $response->assertRedirect(route('sdm-memos.edit', $memo));
        $this->assertSame(MemoStatus::Draft, $memo->status);

        $this->actingAs($user)->from(route('sdm-memos.edit', $memo))->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Cfs->value,
            'staff_name' => '',
            'employee_number' => '',
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [],
        ])->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));
        $this->assertDatabaseHas('service_deficiency_memos', [
            'id' => $memo->id,
            'status' => MemoStatus::Draft->value,
            'staff_name' => null,
            'employee_number' => null,
        ]);

        $this->actingAs($user)->post(route('sdm-memos.submit', $memo), [
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'CFS-100',
        ])->assertSessionHasErrors([
            'contractor_id', 'incident_date', 'incident_time', 'staff_name', 'employee_number',
            'deficiencies', 'outsourced_staff_acknowledged', 'station_manager_employee_number',
        ]);
    }

    public function test_station_controller_can_create_a_draft_without_a_serial_number(): void
    {
        [$stationController] = $this->stationUserWithLine();

        $response = $this->actingAs($stationController)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
        ]);

        $memo = ServiceDeficiencyMemo::query()->sole();

        $response->assertRedirect(route('sdm-memos.edit', $memo));
        $this->assertNull($memo->serial_number);
    }

    public function test_creator_can_delete_a_draft_and_its_stored_attachments(): void
    {
        Storage::fake('local');
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'CFS-DELETE-1',
            'attachments' => [UploadedFile::fake()->create('draft-proof.pdf', 25, 'application/pdf')],
        ])->assertRedirect();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $attachmentPath = $memo->attachments()->sole()->storage_path;
        Storage::disk('local')->assertExists($attachmentPath);

        $this->actingAs($user)->get(route('sdm-memos.edit', $memo))
            ->assertOk()
            ->assertSee('Delete draft')
            ->assertSee(route('sdm-memos.destroy', $memo), false);

        $this->actingAs($user)->delete(route('sdm-memos.destroy', $memo))
            ->assertRedirect(route('sdm-memos.drafts'))
            ->assertSessionHas('status', 'Draft deleted.');

        $this->assertNull(ServiceDeficiencyMemo::withTrashed()->find($memo->id));
        Storage::disk('local')->assertMissing($attachmentPath);
    }

    public function test_station_manager_can_delete_their_own_draft(): void
    {
        [, , $station] = $this->stationUserWithLine();
        $stationManager = User::query()->role(UserRole::StationManager->value)->firstOrFail();
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'OWN-SM-DRAFT',
            'station_id' => $station->id,
            'station_name' => $station->name,
            'status' => MemoStatus::Draft->value,
            'created_by' => $stationManager->id,
        ]);

        $otherStationManager = User::factory()->create();
        $otherStationManager->assignRole(UserRole::StationManager->value);
        ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'OTHER-SM-DRAFT',
            'station_id' => $station->id,
            'station_name' => $station->name,
            'status' => MemoStatus::Draft->value,
            'created_by' => $otherStationManager->id,
        ]);

        $this->withSession(['auth.station_id' => $station->id])
            ->actingAs($stationManager)
            ->get(route('sdm-memos.index', ['status' => 'drafts_own']))
            ->assertOk()
            ->assertSee('OWN-SM-DRAFT')
            ->assertDontSee('OTHER-SM-DRAFT')
            ->assertSee('href="'.route('sdm-memos.edit', $memo).'"', false)
            ->assertSee(route('sdm-memos.destroy', $memo), false)
            ->assertSee('Cancel');

        $this->actingAs($stationManager)
            ->delete(route('sdm-memos.destroy', $memo))
            ->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHas('status', 'Draft deleted.');

        $this->assertNull(ServiceDeficiencyMemo::withTrashed()->find($memo->id));
    }

    public function test_another_user_and_the_creator_after_submission_cannot_delete_the_memo(): void
    {
        [$owner] = $this->stationUserWithLine('RED');
        [$other] = $this->stationUserWithLine('GREEN');
        $memo = $this->draft($owner, SdmType::Cfs, 'CFS-DELETE-2');

        $this->actingAs($other)->delete(route('sdm-memos.destroy', $memo))->assertForbidden();
        $this->assertModelExists($memo);

        $memo->update(['status' => MemoStatus::Submitted->value]);

        $this->actingAs($owner)->delete(route('sdm-memos.destroy', $memo))->assertForbidden();
        $this->assertModelExists($memo);
    }

    public function test_station_user_can_submit_a_complete_memo_without_saving_a_draft_first(): void
    {
        $this->travelTo(Carbon::parse('2026-09-25 10:30:00'));

        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $response = $this->actingAs($user)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-10',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::Other->value],
            'station_record_brief_remarks' => 'Other service deficiency.',
        ]);

        $memo = ServiceDeficiencyMemo::query()->sole();
        $response->assertRedirect(route('sdm-memos.index'));
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertNotNull($memo->submitted_at);
        $this->assertSame($user->id, $memo->created_by);
        $this->assertSame('14:25', $memo->incident_time);
        $this->assertSame('RED/RED-01/CFA/2026/09/01', $memo->serial_number);
        $this->assertSame('Other service deficiency.', $memo->station_record_brief_remarks);

        $this->actingAs($user)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('Incident time (IST)')
            ->assertSee('14:25');
    }

    public function test_submitted_memo_shows_the_selected_deficiency_wording_in_view_all_and_details(): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        $deficiencies = [
            DeficiencyType::DressCode->value => 'Poor dress code',
            DeficiencyType::MobilePhoneOnDuty->value => 'Carrying a mobile phone on duty or listening to music on mobile/other devices',
            DeficiencyType::PublicComplaint->value => 'Proved Public complaint on any account',
            DeficiencyType::PossessionOfLiveTickets->value => 'Possession of live QR tickets or CSCs',
        ];

        $this->actingAs($user)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-10',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => array_keys($deficiencies),
        ])->assertRedirect(route('sdm-memos.index'));

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSeeText(array_values($deficiencies));
        $this->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSeeText(array_values($deficiencies));
    }

    public function test_submission_and_updates_keep_the_selected_deficiencies(): void
    {
        Storage::fake('local');
        [$user, , $station] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        $deficiencies = [
            DeficiencyType::PublicComplaint->value => 'Proved Public complaint on any account',
            DeficiencyType::Overcharging->value => 'Proved Overcharging cases',
            DeficiencyType::DressCode->value => 'Poor dress code',
        ];
        $data = [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-10',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => array_keys($deficiencies),
            'public_complaint' => ['number' => 'PC-6', 'station_id' => $station->id],
            'overcharge_amount' => '25.50',
        ];

        $draft = $this->actingAs($user)->post(route('sdm-memos.store'), [
            ...$data, 'attachments' => [UploadedFile::fake()->create('complaint.pdf', 10, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $edit = route('sdm-memos.edit', $memo);
        $draft->assertRedirect($edit);

        $data['staff_name'] = 'Updated Staff';
        $this->from($edit)->post(route('sdm-memos.update', $memo), $data)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHas('status', 'Draft saved.');
        $editPage = $this->get($edit)->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($editPage->getContent());
        $selected = (new \DOMXPath($document))->evaluate('string(//form/@data-selected-deficiencies)');
        $this->assertEqualsCanonicalizing(array_keys($deficiencies), json_decode($selected, true, flags: JSON_THROW_ON_ERROR));
        $this->get(route('sdm-memos.drafts'))->assertOk()->assertSeeText(array_values($deficiencies));

        $this->post(route('sdm-memos.submit', $memo), $data)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('sdm-memos.index'));
        $memo->refresh();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertSame(array_keys($deficiencies), $memo->deficiencies()->orderBy('id')->pluck('type')->map->value->all());

        $this->from($edit)->post(route('sdm-memos.update', $memo), [...$data, 'staff_name' => 'Corrected Staff'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHas('status', 'SDM updated.');
        $this->assertSame('Corrected Staff', $memo->refresh()->staff_name);
        $this->get(route('sdm-memos.index'))->assertOk()->assertSeeText(array_values($deficiencies));
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSeeText(array_values($deficiencies));
    }

    #[TestWith([false, []])]
    #[TestWith([false, ['station_record_brief_remarks' => '   ']])]
    #[TestWith([false, ['deficiency_remarks' => [DeficiencyType::DressCode->value => 'Uniform was incomplete.']]])]
    #[TestWith([true, []])]
    public function test_other_discrepancy_cannot_be_submitted_without_remarks(bool $fromDraft, array $remarks): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        $data = [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-OTHER',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::DressCode->value, DeficiencyType::Other->value],
        ];
        $this->actingAs($user);
        $memo = null;

        if ($fromDraft) {
            $this->post(route('sdm-memos.store'), $data)->assertSessionHasNoErrors();
            $memo = ServiceDeficiencyMemo::query()->sole();
        }

        $form = $memo ? route('sdm-memos.edit', $memo) : route('sdm-memos.create');
        $submit = $memo ? route('sdm-memos.submit', $memo) : route('sdm-memos.store-and-submit');

        $this->from($form)->post($submit, [...$data, ...$remarks])
            ->assertRedirect($form)
            ->assertSessionHasErrors(['station_record_brief_remarks' => 'Enter remarks for Other Discrepancy.']);

        if ($memo) {
            $this->assertSame(MemoStatus::Draft, $memo->refresh()->status);
        } else {
            $this->assertDatabaseCount('service_deficiency_memos', 0);
        }

        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    #[TestWith([false, [], 'Enter the number of staff shortfalls.'])]
    #[TestWith([true, [], 'Enter the number of staff shortfalls.'])]
    #[TestWith([false, ['shortfall_count' => '0'], 'Enter a positive whole number for the staff shortfall.'])]
    #[TestWith([false, ['shortfall_count' => '1.5'], 'Enter a positive whole number for the staff shortfall.'])]
    public function test_short_deployment_requires_a_positive_shortfall_count_for_submission(bool $fromDraft, array $shortfall, string $message): void
    {
        $data = $this->shortDeploymentMemoData();
        $memo = null;

        if ($fromDraft) {
            $this->post(route('sdm-memos.store'), $data)->assertSessionHasNoErrors();
            $memo = ServiceDeficiencyMemo::query()->sole();
        }

        $form = $memo ? route('sdm-memos.edit', $memo) : route('sdm-memos.create');
        $submit = $memo ? route('sdm-memos.submit', $memo) : route('sdm-memos.store-and-submit');

        $this->from($form)->post($submit, [...$data, ...$shortfall])
            ->assertRedirect($form)
            ->assertSessionHasErrors(['shortfall_count' => $message]);

        if ($memo) {
            $this->assertSame(MemoStatus::Draft, $memo->refresh()->status);
        } else {
            $this->assertDatabaseCount('service_deficiency_memos', 0);
        }

        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    #[TestWith([false, null, 'Enter the number of days for short deployment.'])]
    #[TestWith([true, '', 'Enter the number of days for short deployment.'])]
    #[TestWith([false, '0', 'Enter a positive whole number for the number of days.'])]
    #[TestWith([false, '-1', 'Enter a positive whole number for the number of days.'])]
    #[TestWith([false, '1.5', 'Enter a positive whole number for the number of days.'])]
    #[TestWith([false, 'invalid', 'Enter a positive whole number for the number of days.'])]
    #[TestWith([false, '4294967296', 'The number of days field must not be greater than 4294967295.'])]
    public function test_short_deployment_requires_positive_whole_days_for_submission(bool $fromDraft, ?string $days, string $message): void
    {
        $data = [...$this->shortDeploymentMemoData(), 'shortfall_count' => '3'];
        $memo = null;
        if ($fromDraft) {
            $this->post(route('sdm-memos.store'), [...$data, 'number_of_days' => null])->assertSessionHasNoErrors();
            $memo = ServiceDeficiencyMemo::query()->sole();
        }
        $form = $memo ? route('sdm-memos.edit', $memo) : route('sdm-memos.create');
        $submit = $memo ? route('sdm-memos.submit', $memo) : route('sdm-memos.store-and-submit');

        $this->from($form)->post($submit, [...$data, 'number_of_days' => $days])
            ->assertRedirect($form)
            ->assertSessionHasErrors(['number_of_days' => $message]);

        if ($memo) {
            $this->assertSame(MemoStatus::Draft, $memo->refresh()->status);
        } else {
            $this->assertDatabaseCount('service_deficiency_memos', 0);
        }
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    #[TestWith([SdmType::Cfs, false])]
    #[TestWith([SdmType::Cfs, true])]
    #[TestWith([SdmType::Ticketing, false])]
    #[TestWith([SdmType::Ticketing, true])]
    #[TestWith([SdmType::WandW, false])]
    #[TestWith([SdmType::WandW, true])]
    #[TestWith([SdmType::Marshal, false])]
    #[TestWith([SdmType::Marshal, true])]
    public function test_shortfall_count_is_saved_and_shown_on_a_submitted_memo(SdmType $serviceType, bool $fromDraft): void
    {
        $data = [...$this->shortDeploymentMemoData(), 'service_type' => $serviceType->value, 'shortfall_count' => '3'];
        $memo = null;
        if ($fromDraft) {
            $this->post(route('sdm-memos.store'), $data)->assertSessionHasNoErrors();
            $memo = ServiceDeficiencyMemo::query()->sole();
        }
        $submit = $memo ? route('sdm-memos.submit', $memo) : route('sdm-memos.store-and-submit');

        $this->post($submit, $data)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('sdm-memos.index'));

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertSame(3, $memo->deficiencies()->where('type', DeficiencyType::ShortDeployment->value)->sole()->shortfall_count);
        $this->assertSame(2, $memo->deficiencies()->where('type', DeficiencyType::ShortDeployment->value)->sole()->number_of_days);
        $this->assertNull($memo->deficiencies()->where('type', DeficiencyType::DressCode->value)->sole()->shortfall_count);
        $this->assertNull($memo->deficiencies()->where('type', DeficiencyType::DressCode->value)->sole()->number_of_days);
        $this->assertSame(3, AuditLog::query()->where('event', 'memo.submitted')->sole()->after_values['deficiencies'][1]['shortfall_count']);
        $this->assertSame(2, AuditLog::query()->where('event', 'memo.submitted')->sole()->after_values['deficiencies'][1]['number_of_days']);
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSeeText('Staff short by: 3')->assertSeeText('Number of days: 2');
    }

    public function test_shortfall_count_is_restored_when_editing_a_draft(): void
    {
        $data = $this->shortDeploymentMemoData();
        $this->post(route('sdm-memos.store'), [...$data, 'shortfall_count' => '3'])->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();

        $this->get(route('sdm-memos.edit', $memo))
            ->assertOk()
            ->assertSeeText('Number of days')
            ->assertSeeText('Staff short by')
            ->assertSee('name="number_of_days" type="number"', false)
            ->assertSee('value="2" :disabled="!has(\'short_deployment\')"', false)
            ->assertSee('name="shortfall_count" type="number"', false)
            ->assertSee('value="3" :disabled="!has(\'short_deployment\')"', false);
    }

    public function test_submission_ignores_the_shortfall_count_without_short_deployment(): void
    {
        $data = $this->shortDeploymentMemoData();

        $this->post(route('sdm-memos.store-and-submit'), [
            ...$data,
            'deficiencies' => [DeficiencyType::DressCode->value],
            'shortfall_count' => 'invalid hidden value',
            'number_of_days' => 'invalid hidden value',
        ])->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertNull($memo->deficiencies()->sole()->shortfall_count);
        $this->assertNull($memo->deficiencies()->sole()->number_of_days);
    }

    public function test_submission_requires_outsourced_staff_acknowledgement(): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->actingAs($user)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-ACKNOWLEDGEMENT',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'deficiencies' => [DeficiencyType::Other->value],
        ])->assertSessionHasErrors('outsourced_staff_acknowledged');

        $this->assertDatabaseCount('service_deficiency_memos', 0);
    }

    #[TestWith(['1', '5', 'L-1/RHE/CFA/2026/09/01', 'L-5/APMN/TVS/2026/09/02'])]
    #[TestWith(['1E', '6N', 'L-1E/RHE/CFA/2026/09/01', 'L-6N/APMN/TVS/2026/09/02'])]
    #[TestWith(['L-1E', 'L-5', 'L-1E/RHE/CFA/2026/09/01', 'L-5/APMN/TVS/2026/09/02'])]
    #[TestWith(['RED', 'AEL', 'RED/RHE/CFA/2026/09/01', 'AEL/APMN/TVS/2026/09/02'])]
    public function test_submission_generates_a_unique_monthly_sdm_serial_number(string $firstCode, string $secondCode, string $firstSerial, string $secondSerial): void
    {
        $this->travelTo('2026-09-25 10:30:00');

        [$firstUser, $firstLine, $firstStation] = $this->stationUserWithLine($firstCode);
        $firstStation->update(['code' => 'RHE']);
        [$secondUser, $secondLine, $secondStation] = $this->stationUserWithLine($secondCode);
        $secondStation->update(['code' => 'APMN']);
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->actingAs($firstUser)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '25-09-2026',
            'incident_time' => '09:00',
            'staff_name' => 'First Staff Member',
            'employee_number' => 'EMP-101',
            'station_manager_employee_number' => $firstCode.'-SM-1',
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::Other->value],
            'deficiency_remarks' => [DeficiencyType::Other->value => 'First deficiency.'],
        ])->assertRedirect(route('sdm-memos.index'));

        $this->actingAs($secondUser)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '25-09-2026',
            'incident_time' => '09:15',
            'staff_name' => 'Second Staff Member',
            'employee_number' => 'EMP-102',
            'station_manager_employee_number' => $secondCode.'-SM-1',
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::Other->value],
            'deficiency_remarks' => [DeficiencyType::Other->value => 'Second deficiency.'],
        ])->assertRedirect(route('sdm-memos.index'));

        $this->assertSame($firstCode, $firstLine->fresh()->code);
        $this->assertSame($secondCode, $secondLine->fresh()->code);
        $this->assertSame([$firstSerial, $secondSerial], ServiceDeficiencyMemo::query()->orderBy('id')->pluck('serial_number')->all());
        $this->assertSame([$firstSerial, $secondSerial], AuditLog::query()->where('event', 'memo.submitted')->orderBy('id')->get()->pluck('after_values.serial_number')->all());

        $memo = ServiceDeficiencyMemo::query()->whereBelongsTo($firstUser, 'creator')->sole();
        $this->actingAs($firstUser)->get(route('sdm-memos.index'))->assertOk()->assertSee($firstSerial);
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSeeInOrder(['SDM Serial Number:', $firstSerial]);
    }

    public function test_memo_details_display_the_line_code_and_name_separated_by_a_comma(): void
    {
        [$user, $line] = $this->stationUserWithLine('RED');
        $memo = $this->draft($user, SdmType::Cfs, 'CFS-LINE-1');
        $line->update(['code' => 'BLUE', 'name' => 'Blue Line']);

        $this->actingAs($user)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('RED, RED Line');
    }

    public function test_memo_details_display_the_late_reporting_delay_in_minutes(): void
    {
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Cfs, 'CFS-DELAY-1');
        $deficiency = $memo->deficiencies()->create(['type' => DeficiencyType::LateReporting->value]);
        $deficiency->lateReporting()->create([
            'booked_shift_from' => '09:00',
            'booked_shift_to' => '17:00',
            'actual_reporting_time' => '09:25',
        ]);

        $this->actingAs($user)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('Delay: 25 minutes');

        $deficiency->lateReporting->update(['actual_reporting_time' => '10:25']);
        $this->actingAs($user)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('Delay: 1 hour 25 minutes');
    }

    #[TestWith(['PC-10', 'Existing complaint details.'])]
    #[TestWith(['PC-9', null])]
    public function test_complete_ticketing_memo_persists_conditional_sections_and_private_attachment(string $previousComplaintNumber, ?string $expectedComplaintRemarks): void
    {
        Storage::fake('local');
        [$user, , $station] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        $complaintStation = Station::query()->create(['code' => 'CMP', 'name' => 'Complaint Station', 'line_id' => $station->line_id, 'is_active' => true]);
        $memo = $this->draft($user, SdmType::Ticketing, 'TV-100');
        $memo->publicComplaint()->create([
            'complaint_serial_number' => $previousComplaintNumber,
            'station_id' => $complaintStation->id,
            'station_name' => $complaintStation->name,
            'remarks' => 'Existing complaint details.',
        ]);

        $response = $this->actingAs($user)->post(route('sdm-memos.submit', $memo), [
            'service_type' => SdmType::Ticketing->value,
            'serial_number' => 'TV-100',
            'contractor_id' => $contractor->id,
            'incident_date' => '17-08-2026',
            'incident_time' => '21:35',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-9',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::LateReporting->value, DeficiencyType::DressCode->value, DeficiencyType::CashCheck->value],
            'deficiency_remarks' => [DeficiencyType::DressCode->value => 'Uniform was incomplete.'],
            'late_reporting' => ['booked_shift_from' => '09:00', 'booked_shift_to' => '17:00', 'actual_reporting_time' => '09:25'],
            'public_complaint' => ['number' => 'PC-10', 'station_id' => $complaintStation->id],
            'cash_check' => [
                'tom_ccc_number' => 'TOM-2',
                'end_of_shift_receipt_number' => 'EOS-25',
                'check_date' => '2026-08-17',
                'check_time' => '21:35',
                'difference_amount' => '-50.00',
                'hidden_cash_amount' => '100',
                'checking_official_name' => 'Checking Officer',
                'checking_official_designation' => 'Manager',
                'checking_official_employee_number' => 'EMP-55',
                'remarks' => 'Verified at the end of shift.',
            ],
            'attachments' => [UploadedFile::fake()->create('proof.pdf', 100, 'application/pdf')],
        ]);

        $response->assertRedirect(route('sdm-memos.index'));
        $memo->refresh();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertSame('Metro Services', $memo->contractor_name);
        $this->assertCount(3, $memo->deficiencies);
        $this->assertSame('PC-10', $memo->publicComplaint->complaint_serial_number);
        $this->assertSame($expectedComplaintRemarks, $memo->publicComplaint->remarks);
        $this->assertSame('-50.00', $memo->cashCheck->difference_amount);
        $this->assertSame('17-08-2026 21:35', $memo->cashCheck->checked_at->format('d-m-Y H:i'));
        $this->assertSame('Checking Officer', $memo->cashCheck->checking_official_name);
        $this->assertSame('100.00', $memo->cashCheck->hidden_cash_amount);
        Storage::disk('local')->assertExists($memo->attachments()->sole()->storage_path);
    }

    public function test_saved_late_reporting_times_can_be_resubmitted_with_database_seconds(): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        $memo = $this->draft($user, SdmType::Cfs, 'CFS-LATE-REPORTING');
        $deficiency = $memo->deficiencies()->create(['type' => DeficiencyType::LateReporting->value]);
        $deficiency->lateReporting()->create([
            'booked_shift_from' => '09:00:00',
            'booked_shift_to' => '17:00:00',
            'actual_reporting_time' => '09:25:00',
        ]);

        $this->actingAs($user)->get(route('sdm-memos.edit', $memo))
            ->assertOk()
            ->assertSee('value="09:00"', false)
            ->assertDontSee('value="09:00:00"', false);

        $this->actingAs($user)->post(route('sdm-memos.submit', $memo), [
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'CFS-LATE-REPORTING',
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '09:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-LATE',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => '09:00:00',
                'booked_shift_to' => '17:00:00',
                'actual_reporting_time' => '09:25:00',
            ],
        ])->assertRedirect(route('sdm-memos.index'));

        $memo->refresh();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertSame('09:25', $memo->deficiencies()->sole()->lateReporting->actual_reporting_time);
    }

    public function test_ticketing_late_reporting_submission_ignores_hidden_cash_check_defaults(): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->actingAs($user)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Ticketing->value,
            'serial_number' => 'TV-LATE-REPORTING',
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '09:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-LATE-TV',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => '09:00',
                'booked_shift_to' => '17:00',
                'actual_reporting_time' => '09:25',
            ],
            'cash_check' => [
                'check_date' => '2026-08-18',
                'check_time' => '09:25',
            ],
        ])->assertRedirect();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertNull($memo->cashCheck);
    }

    public function test_create_form_exposes_visible_multi_selection_and_requested_cash_check_fields(): void
    {
        $this->travelTo(Carbon::parse('2026-08-18 10:00:00', 'UTC'));
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('<title>Create Service Deficiency Memo</title>', false)
            ->assertSee('RED · RED Line')
            ->assertSee('data-selected-deficiencies', false)
            ->assertSee(route('sdm-memos.store-and-submit'), false)
            ->assertSee('Submit memo')
            ->assertSee('data-sdm-confirm', false)
            ->assertSee('Are you sure you want to proceed?')
            ->assertDontSee('SDM number')
            ->assertDontSee('name="serial_number"', false)
            ->assertSee('Proceed')
            ->assertSee('id="incident_date" type="date" name="incident_date"', false)
            ->assertSee('Time of incident (HH:MM, IST)')
            ->assertSee('id="incident_time" type="time" name="incident_time"', false)
            ->assertSee('value="15:30"', false)
            ->assertSee('required', false)
            ->assertSee('cash_check[check_date]', false)
            ->assertSee('type="date"', false)
            ->assertSee('max="2026-08-18"', false)
            ->assertSee('value="2026-08-18"', false)
            ->assertSee('cash_check[check_time]', false)
            ->assertSee('Cash-check remarks (if any)')
            ->assertDontSee('cash_check[operator_name]', false)
            ->assertDontSee('cash_check[checked_at]', false);
    }

    public function test_create_form_requires_general_remarks_when_other_discrepancy_is_selected(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('(required for Other Discrepancy)')
            ->assertSee('name="station_record_brief_remarks"', false)
            ->assertSee(':required="has(\'other\')"', false)
            ->assertDontSee('name="deficiency_remarks', false)
            ->assertDontSee('Poor Dress Code / Failure to Follow Instructions remarks')
            ->assertDontSee('Misbehavior with Customer / Staff remarks');
    }

    public function test_submission_fields_and_conditional_cash_checks_expose_frontend_validation(): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->get(route('sdm-memos.create'))->assertOk();
        $document = new \DOMDocument;
        // The HTML4 parser cannot read Alpine's @ event shorthand.
        @$document->loadHTML(preg_replace('/\s@([a-z][\w.:-]*)=/i', ' x-on:$1=', $response->getContent()));
        $xpath = new \DOMXPath($document);
        foreach (['contractor_id', 'incident_date', 'employee_number', 'staff_name'] as $name) {
            $this->assertSame(1, $xpath->query('//*[@name="'.$name.'" and @required]')->length, $name);
        }
        $this->assertSame(1, $xpath->query('//form[@data-sdm-requires-deficiencies="true"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="cash_check[check_time]" and @data-required-with="cash_check[check_date]"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="cash_check[check_date]" and @data-required-with="cash_check[check_time]"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="late_reporting[actual_reporting_time]" and @data-shift-start]')->length);
        $cashAmount = $xpath->query('//input[@name="cash_check[amount]"]')->item(0);
        $this->assertSame("serviceType === 'token_vending' && has('cash_check') && !hiddenCashAmount", $cashAmount->getAttribute(':required'));
    }

    public function test_dress_code_and_misbehavior_can_be_submitted_without_deficiency_specific_remarks(): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $response = $this->actingAs($user)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-OPTIONAL-REMARKS',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [
                DeficiencyType::DressCode->value,
                DeficiencyType::Misbehavior->value,
            ],
            'station_record_brief_remarks' => 'General optional context for the SDM.',
        ]);

        $memo = ServiceDeficiencyMemo::query()->sole();

        $response->assertRedirect(route('sdm-memos.index'));
        $this->assertSame('General optional context for the SDM.', $memo->station_record_brief_remarks);
        $this->assertTrue($memo->deficiencies->every(fn ($deficiency): bool => $deficiency->remarks === null));
    }

    public function test_create_form_shows_complaint_details_and_supporting_documents_before_acknowledgement(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSeeInOrder([
                'Deficiencies',
                'Complaint details',
                'Supporting documents',
                'I have received acknowledgement from outsourced staff',
                'Forwarding on submission',
            ])
            ->assertSeeInOrder([
                'id="outsourced_staff_acknowledged"',
                'name="outsourced_staff_acknowledged"',
                'type="checkbox"',
                'value="1"',
                'required',
                'aria-required="true"',
            ], false)
            ->assertSee('formnovalidate', false)
            ->assertSee('x-show="has(\'public_complaint\')"', false)
            ->assertSee('x-cloak', false);
    }

    public function test_public_complaint_station_defaults_to_the_login_station_and_lists_the_login_options(): void
    {
        [$controller, $homeLine, $homeStation] = $this->stationUserWithLine('2');
        $line = Line::query()->create(['code' => '1', 'name' => 'Line 1', 'is_active' => true]);
        $loginStation = $line->stations()->create(['code' => 'L1-Z', 'name' => 'Zulu', 'sequence_no' => 1, 'is_active' => true]);
        $alternate = $line->stations()->create(['code' => 'L1-A', 'name' => 'Alpha', 'sequence_no' => 2, 'is_active' => true]);
        $homeLine->stations()->create(['code' => 'L2-I', 'name' => 'Inactive', 'is_active' => false]);

        $response = $this->actingAs($controller)
            ->withSession(['auth.station_id' => $loginStation->id])
            ->get(route('sdm-memos.create'))
            ->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $select = '//select[@name="public_complaint[station_id]"]';
        $options = [];
        foreach ($xpath->query($select.'/option[@value != ""]') as $option) {
            $options[$option->getAttribute('value')] = $option->textContent;
        }

        $this->assertSame((string) $loginStation->id, $xpath->evaluate('string('.$select.'/option[@selected]/@value)'));
        $this->assertSame([
            $loginStation->id => 'L-1 Zulu',
            $alternate->id => 'L-1 Alpha',
            $homeStation->id => 'L-2 2 Station',
        ], $options);
        $this->assertSame(1, $xpath->query($select.'[not(@disabled)]')->length);
    }

    public function test_public_complaint_station_preserves_the_choice_after_validation(): void
    {
        [$controller, $line, $loginStation] = $this->stationUserWithLine();
        $chosenStation = $line->stations()->create(['code' => 'ALT', 'name' => 'Alternate', 'is_active' => true]);

        $this->actingAs($controller)
            ->withSession([
                'auth.station_id' => $loginStation->id,
                '_old_input' => ['public_complaint' => ['station_id' => $chosenStation->id]],
            ])
            ->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('<option value="'.$chosenStation->id.'" selected>RED Alternate</option>', false);
    }

    public function test_public_complaint_station_preserves_the_saved_choice_when_editing(): void
    {
        [$controller, $line, $loginStation] = $this->stationUserWithLine();
        $complaintStation = $line->stations()->create(['code' => 'CMP', 'name' => 'Complaint Station', 'is_active' => true]);
        $memo = $this->draft($controller, SdmType::Cfs, 'COMPLAINT-STATION');
        $memo->publicComplaint()->create([
            'complaint_serial_number' => 'PC-10',
            'station_id' => $complaintStation->id,
            'station_name' => $complaintStation->name,
        ]);

        $this->actingAs($controller)
            ->withSession(['auth.station_id' => $loginStation->id])
            ->get(route('sdm-memos.edit', $memo))
            ->assertOk()
            ->assertSee('<option value="'.$complaintStation->id.'" selected>RED Complaint Station</option>', false);
    }

    public function test_station_controller_create_form_has_a_clear_submit_forwarding_prompt(): void
    {
        [$user] = $this->stationUserWithLine();
        $stationManager = User::query()->role(UserRole::StationManager->value)->firstOrFail();
        $lineManager = User::query()->role(UserRole::AssistantManager->value)->firstOrFail();
        $inactiveStationManager = User::factory()->disabled()->create(['employee_number' => 'SM-INACTIVE']);
        $inactiveStationManager->assignRole(UserRole::StationManager->value);

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('Forwarding on submission')
            ->assertSee('Enter the employee number of the SM who should receive this SDM immediately after submission.')
            ->assertSee('name="station_manager_employee_number"', false)
            ->assertSee('data-employee-autocomplete', false)
            ->assertSee($stationManager->employee_number.' - '.$stationManager->name)
            ->assertDontSee($inactiveStationManager->employee_number.' - '.$inactiveStationManager->name)
            ->assertDontSee($lineManager->employee_number.' - '.$lineManager->name)
            ->assertSee(route('sdm-memos.store-and-submit'), false);
    }

    public function test_custom_station_controller_role_sees_the_submit_forwarding_prompt(): void
    {
        [, , $station] = $this->stationUserWithLine();
        $role = Role::findOrCreate('station_controller');
        $role->givePermissionTo([
            UserPermission::CreateMemos->value,
            UserPermission::ViewOwnMemos->value,
            UserPermission::UpdateOwnDraftMemos->value,
            UserPermission::SubmitOwnDraftMemos->value,
        ]);
        $controller = User::factory()->create(['station_id' => $station->id]);
        $controller->assignRole($role->name);

        $this->actingAs($controller)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('Forwarding on submission')
            ->assertSee('name="station_manager_employee_number"', false);
    }

    #[DataProvider('missingTicketingClauseFields')]
    public function test_ticketing_clause_fields_are_required_before_creation(string $route, array $fields, array $errors): void
    {
        [$user, , $station] = $this->stationUserWithLine();
        Storage::fake('local');
        $contractor = Contractor::query()->create(['name' => 'Ticketing Partner', 'is_active' => true]);

        $this->actingAs($user)->post(route($route), [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '2026-08-18',
            'incident_time' => '10:30',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-CLAUSE',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            ...$fields,
            'public_complaint' => ['station_id' => $station->id, ...($fields['public_complaint'] ?? [])],
        ])->assertRedirect()->assertSessionHasErrors($errors);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseCount('memo_attachments', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.created']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function missingTicketingClauseFields(): array
    {
        $cases = [];
        foreach (['sdm-memos.store', 'sdm-memos.store-and-submit'] as $route) {
            $cases[$route.' complaint fields'] = [$route, ['deficiencies' => ['public_complaint']], [
                'public_complaint.number' => 'Enter the Public Complaint No. for Clause No. 6.',
                'attachments' => 'Attach at least one supporting document for Clause No. 6.',
            ]];
            $cases[$route.' whitespace complaint number'] = [$route, [
                'deficiencies' => ['public_complaint'], 'public_complaint' => ['number' => '   '],
            ], ['public_complaint.number']];
            $cases[$route.' complaint number without an attachment'] = [$route, [
                'deficiencies' => ['public_complaint'], 'public_complaint' => ['number' => 'PC-6'], 'attachments' => [],
            ], ['attachments' => 'Attach at least one supporting document for Clause No. 6.']];
            $cases[$route.' overcharged amount'] = [$route, ['deficiencies' => ['overcharging']], [
                'overcharge_amount' => 'Enter the Overcharged Amount for Clause No. 12.',
            ]];
            $cases[$route.' blank overcharged amount'] = [$route, [
                'deficiencies' => ['overcharging'], 'overcharge_amount' => '',
            ], ['overcharge_amount']];
        }

        return $cases;
    }

    #[TestWith(['sdm-memos.update'])]
    #[TestWith(['sdm-memos.submit'])]
    public function test_ticketing_clause_fields_are_required_when_updating_or_submitting_a_draft(string $route): void
    {
        [$user] = $this->stationUserWithLine();
        $memo = $this->draft($user, SdmType::Ticketing, 'CLAUSE-DRAFT');
        $contractor = Contractor::query()->create(['name' => 'Ticketing Partner', 'is_active' => true]);

        $this->post(route($route, $memo), [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '2026-08-18',
            'incident_time' => '10:30',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-CLAUSE',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => ['public_complaint', 'overcharging'],
        ])->assertRedirect()->assertSessionHasErrors(['public_complaint.number', 'attachments', 'overcharge_amount']);

        $this->assertSame(MemoStatus::Draft, $memo->refresh()->status);
        $this->assertDatabaseCount('memo_deficiencies', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.updated']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    public function test_ticketing_public_complaint_accepts_an_existing_attachment_on_update_and_submission(): void
    {
        [$user, , $station] = $this->stationUserWithLine();
        Storage::fake('local');
        $contractor = Contractor::query()->create(['name' => 'Ticketing Partner', 'is_active' => true]);
        $data = [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '2026-08-18',
            'incident_time' => '10:30',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-CLAUSE',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => ['public_complaint', 'overcharging'],
            'public_complaint' => ['number' => 'PC-6', 'station_id' => $station->id],
            'overcharge_amount' => '25.50',
        ];

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            ...$data, 'attachments' => [UploadedFile::fake()->create('complaint.pdf', 10, 'application/pdf')],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->post(route('sdm-memos.update', $memo), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('sdm-memos.submit', $memo), $data)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(MemoStatus::Submitted, $memo->refresh()->status);
        $this->assertSame('PC-6', $memo->publicComplaint->complaint_serial_number);
        $this->assertSame('25.50', $memo->deficiencies()->where('type', 'overcharging')->sole()->overcharge_amount);
        Storage::disk('local')->assertExists($memo->attachments()->sole()->storage_path);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.submitted', 'auditable_id' => $memo->id]);
    }

    #[TestWith(['customer_facilitation'])]
    #[TestWith(['watch_and_ward'])]
    #[TestWith(['marshal'])]
    public function test_non_ticketing_public_complaints_do_not_require_ticketing_clause_fields(string $type): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => $type, 'deficiencies' => ['public_complaint'],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseCount('service_deficiency_memos', 1);
    }

    public function test_overcharging_exposes_a_conditional_amount_text_field(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->get(route('sdm-memos.create'))->assertOk()
            ->assertSee('x-show="has(\'overcharging\')"', false)
            ->assertSee('Overcharged amount (₹)')
            ->assertSee('name="overcharge_amount"', false)
            ->assertSee(':disabled="!has(\'overcharging\')"', false);
    }

    public function test_ticketing_clause_fields_have_conditional_browser_validation(): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->get(route('sdm-memos.create'))->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame("has('overcharging')", $xpath->evaluate('string(//input[@name="overcharge_amount"]/@*[name()=":required"])'));
        $this->assertSame("serviceType === 'token_vending' && has('public_complaint')", $xpath->evaluate('string(//input[@name="public_complaint[number]"]/@*[name()=":required"])'));
        $this->assertSame("serviceType === 'token_vending' && has('public_complaint')", $xpath->evaluate('string(//input[@name="attachments[]"]/@*[name()=":required"])'));
    }

    #[TestWith(['125.50', '125.50'])]
    #[TestWith(['0', '0.00'])]
    #[TestWith(['9999999999.99', '9999999999.99'])]
    public function test_overcharged_amount_is_saved_restored_displayed_and_audited(string $amount, string $expected): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => ['overcharging'],
            'overcharge_amount' => $amount,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame($expected, $memo->deficiencies()->sole()->overcharge_amount);
        $this->assertSame($expected, AuditLog::query()->where('event', 'memo.created')->sole()->after_values['deficiencies'][0]['overcharge_amount']);
        $this->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertSee('value="'.$expected.'"', false);
        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Overcharged amount: ₹'.number_format((float) $amount, 2));
    }

    #[TestWith(['-1'])]
    #[TestWith(['not an amount'])]
    #[TestWith(['10000000000'])]
    #[TestWith(['1.234'])]
    public function test_invalid_overcharged_amount_cannot_be_saved(string $amount): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->from(route('sdm-memos.create'))->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'deficiencies' => ['overcharging'],
            'overcharge_amount' => $amount,
        ])->assertRedirect(route('sdm-memos.create'))->assertSessionHasErrors('overcharge_amount');

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.created']);
        $this->get(route('sdm-memos.create'))->assertOk()->assertSee('value="'.$amount.'"', false);
    }

    public function test_overcharged_amount_is_retained_when_a_memo_is_submitted(): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Ticketing Partner', 'is_active' => true]);

        $this->actingAs($user)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Ticketing->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '10:30',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-OVERCHARGE',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => ['overcharging'],
            'overcharge_amount' => '25.75',
        ])->assertRedirect(route('sdm-memos.index'))->assertSessionHasNoErrors();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(MemoStatus::Submitted, $memo->status);
        $this->assertSame('25.75', $memo->deficiencies()->sole()->overcharge_amount);
        $this->assertSame('25.75', AuditLog::query()->where('event', 'memo.submitted')->sole()->after_values['deficiencies'][0]['overcharge_amount']);
    }

    public function test_overcharged_amount_can_be_edited_and_only_cleared_by_removing_its_deficiency(): void
    {
        [$user] = $this->stationUserWithLine();
        $data = ['service_type' => SdmType::Ticketing->value, 'deficiencies' => ['overcharging']];
        $this->actingAs($user)->post(route('sdm-memos.store'), [...$data, 'overcharge_amount' => '25.50'])->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();

        $this->post(route('sdm-memos.update', $memo), [...$data, 'overcharge_amount' => '50.75'])->assertSessionHasNoErrors();
        $this->assertSame('50.75', $memo->deficiencies()->sole()->overcharge_amount);
        $this->post(route('sdm-memos.update', $memo), $data)->assertSessionHasErrors('overcharge_amount');
        $this->assertSame('50.75', $memo->deficiencies()->sole()->overcharge_amount);
        $this->post(route('sdm-memos.update', $memo), [...$data, 'overcharge_amount' => ''])->assertSessionHasErrors('overcharge_amount');
        $this->assertSame('50.75', $memo->deficiencies()->sole()->overcharge_amount);
        $this->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Ticketing->value, 'deficiencies' => ['overcharging', 'other'], 'overcharge_amount' => '25',
        ])->assertSessionHasNoErrors();
        $this->assertNull($memo->deficiencies()->where('type', 'other')->sole()->overcharge_amount);
        $this->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Ticketing->value, 'deficiencies' => ['other'], 'overcharge_amount' => 'invalid hidden value',
        ])->assertSessionHasNoErrors();
        $this->assertSame(DeficiencyType::Other, $memo->deficiencies()->sole()->type);
        $this->assertNull($memo->deficiencies()->sole()->overcharge_amount);
    }

    #[TestWith(['09:15', '18:15'])]
    #[TestWith(['23:45', '08:45'])]
    #[TestWith(['09:00', '17:30'])]
    public function test_late_reporting_shift_times_are_saved_restored_and_audited(string $start, string $end): void
    {
        [$user] = $this->stationUserWithLine();

        $response = $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => $start,
                'booked_shift_to' => $end,
                'actual_reporting_time' => $start,
            ],
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $lateReporting = $memo->deficiencies()->sole()->lateReporting;
        $this->assertSame($start, $lateReporting->booked_shift_from);
        $this->assertSame($end, $lateReporting->booked_shift_to);
        $audit = AuditLog::query()->where('event', 'memo.created')->sole();
        $this->assertSame($start, $audit->after_values['deficiencies'][0]['late_reporting']['booked_shift_from']);
        $this->assertSame($end, $audit->after_values['deficiencies'][0]['late_reporting']['booked_shift_to']);
        $this->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertSee('data-booked-shift-from="'.$start.'"', false)
            ->assertSee('data-booked-shift-to="'.$end.'"', false);
    }

    #[TestWith(['09:00', '17:00', '08:59'])]
    #[TestWith(['09:00', '17:00', '17:01'])]
    #[TestWith(['22:00', '06:00', '21:59'])]
    #[TestWith(['22:00', '06:00', '06:01'])]
    public function test_late_reporting_rejects_actual_reporting_times_outside_the_shift(string $start, string $end, string $actual): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => $start,
                'booked_shift_to' => $end,
                'actual_reporting_time' => $actual,
            ],
        ])->assertSessionHasErrors([
            'late_reporting.actual_reporting_time' => 'Actual reporting time must be between the shift start and end times.',
        ]);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.created']);
    }

    #[TestWith(['09:00', '17:00', '17:00'])]
    #[TestWith(['22:00', '06:00', '22:30'])]
    #[TestWith(['22:00', '06:00', '00:30'])]
    #[TestWith(['22:00', '06:00', '06:00'])]
    public function test_late_reporting_accepts_actual_reporting_times_within_the_shift(string $start, string $end, string $actual): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => $start,
                'booked_shift_to' => $end,
                'actual_reporting_time' => $actual,
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame($actual, $memo->deficiencies()->sole()->lateReporting->actual_reporting_time);
        $this->assertSame($actual, AuditLog::query()->where('event', 'memo.created')->sole()->after_values['deficiencies'][0]['late_reporting']['actual_reporting_time']);
    }

    #[TestWith(['sdm-memos.update'])]
    #[TestWith(['sdm-memos.submit'])]
    public function test_late_reporting_outside_the_shift_cannot_update_or_submit_an_existing_memo(string $route): void
    {
        [$user] = $this->stationUserWithLine();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        $memo = $this->draft($user, SdmType::Cfs, 'CFS-INVALID-REPORTING');
        $deficiency = $memo->deficiencies()->create(['type' => DeficiencyType::LateReporting->value]);
        $detail = $deficiency->lateReporting()->create([
            'booked_shift_from' => '09:00', 'booked_shift_to' => '17:00', 'actual_reporting_time' => '09:25',
        ]);

        $this->actingAs($user)->post(route($route, $memo), [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '09:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-LATE',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => '09:00', 'booked_shift_to' => '17:00', 'actual_reporting_time' => '17:01',
            ],
        ])->assertSessionHasErrors('late_reporting.actual_reporting_time');

        $this->assertSame(MemoStatus::Draft, $memo->fresh()->status);
        $this->assertSame('09:25', $detail->fresh()->actual_reporting_time);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.updated']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    public function test_late_reporting_drafts_can_still_be_saved_without_reporting_times(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::Draft, ServiceDeficiencyMemo::query()->sole()->status);
    }

    public function test_late_reporting_rejects_malformed_times_before_comparing_the_shift(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => 'invalid', 'booked_shift_to' => '17:00', 'actual_reporting_time' => '09:25',
            ],
        ])->assertSessionHasErrors('late_reporting.booked_shift_from')
            ->assertSessionDoesntHaveErrors('late_reporting.actual_reporting_time');

        $this->assertDatabaseCount('service_deficiency_memos', 0);
    }

    public function test_late_reporting_validation_error_is_displayed_beside_the_actual_reporting_time(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->from(route('sdm-memos.create'))->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Cfs->value,
            'deficiencies' => [DeficiencyType::LateReporting->value],
            'late_reporting' => [
                'booked_shift_from' => '09:00', 'booked_shift_to' => '17:00', 'actual_reporting_time' => '17:01',
            ],
        ])->assertRedirect(route('sdm-memos.create'));

        $this->get(route('sdm-memos.create'))->assertOk()->assertSeeInOrder([
            'id="actual_reporting_time"',
            'aria-invalid="true" aria-describedby="actual_reporting_time_error"',
            'id="actual_reporting_time_error"',
            'Actual reporting time must be between the shift start and end times.',
        ], false);
    }

    public function test_late_reporting_uses_custom_times_and_displays_the_calculated_delay(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertDontSee('Morning shift')
            ->assertDontSee('Evening shift')
            ->assertDontSee('name="late_reporting_shift_preset"', false)
            ->assertSee('x-model="bookedShiftFrom"', false)
            ->assertSee('x-model="actualReportingTime"', false)
            ->assertSee('x-text="delayLabel"', false)
            ->assertSee('late_reporting[booked_shift_from]', false)
            ->assertSee('late_reporting[booked_shift_to]', false);
    }

    public function test_operator_phone_and_signature_upload_are_not_shown_or_required(): void
    {
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertDontSee('name="staff_mobile"', false)
            ->assertDontSee('name="staff_signature"', false);
    }

    public function test_cash_check_date_cannot_be_after_the_current_date(): void
    {
        $this->travelTo(Carbon::parse('2026-08-18 10:00:00'));
        [$user] = $this->stationUserWithLine();

        $this->actingAs($user)->post(route('sdm-memos.store'), [
            'service_type' => SdmType::Ticketing->value,
            'serial_number' => 'TV-FUTURE-CASH-CHECK',
            'deficiencies' => [DeficiencyType::CashCheck->value],
            'cash_check' => [
                'check_date' => '2026-08-19',
                'check_time' => '12:30',
            ],
        ])->assertSessionHasErrors('cash_check.check_date');

        $this->assertDatabaseMissing('service_deficiency_memos', [
            'serial_number' => 'TV-FUTURE-CASH-CHECK',
        ]);
    }

    public function test_serial_number_is_visible_in_the_owners_submitted_list_and_to_authorized_viewers(): void
    {
        [$owner] = $this->stationUserWithLine('RED');
        [$other] = $this->stationUserWithLine('GREEN');
        $viewerWithoutMemoPermissions = User::factory()->create();
        $memo = $this->draft($owner, SdmType::Cfs, 'SAME-1');

        $memo->update(['status' => MemoStatus::Submitted->value, 'submitted_at' => now()]);
        $this->actingAs($owner)->get(route('sdm-memos.index'))->assertOk()->assertSee($memo->serial_number);
        $this->actingAs($other)->get(route('sdm-memos.index'))->assertOk()->assertDontSee($memo->serial_number);
        $this->actingAs($other)->get(route('sdm-memos.show', $memo))->assertForbidden();
        $this->actingAs($other)->get(route('sdm-memos.edit', $memo))->assertForbidden();
        $this->actingAs($viewerWithoutMemoPermissions)->get(route('dashboard'))->assertOk()->assertSee('Service Deficiency Memo (SDM)');
        $this->actingAs($viewerWithoutMemoPermissions)->get(route('sdm-memos.index'))->assertOk()->assertDontSee($memo->serial_number);
        $this->actingAs($viewerWithoutMemoPermissions)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSeeInOrder(['SDM Serial Number:', $memo->serial_number]);
    }

    public function test_draft_is_visible_only_to_the_user_who_created_it(): void
    {
        [$creator] = $this->stationUserWithLine('DRAFT-OWNER');
        $draft = $this->draft($creator, SdmType::Cfs, 'PRIVATE-DRAFT-101');
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);

        $this->actingAs($administrator)
            ->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => collect($memos->items())->doesntContain('id', $draft->id))
            ->assertDontSee($draft->serial_number);

        $this->actingAs($administrator)
            ->get(route('sdm-memos.show', $draft))
            ->assertForbidden();

        $this->actingAs($creator)
            ->get(route('sdm-memos.edit', $draft))
            ->assertOk();
    }

    public function test_memo_index_can_filter_by_type_station_line_incident_date_and_status(): void
    {
        [$user, $targetLine, $targetStation] = $this->stationUserWithLine('FILTER-RED');
        [$otherUser] = $this->stationUserWithLine('FILTER-GREEN');
        $viewer = User::factory()->create();
        $target = $this->draft($user, SdmType::Cfs, 'FILTER-TARGET-101');
        $target->update([
            'incident_date' => '2026-09-10',
            'status' => MemoStatus::Submitted->value,
        ]);
        $other = $this->draft($otherUser, SdmType::Ticketing, 'OTHER-MEMO-202');
        $other->update(['incident_date' => '2026-09-11']);

        $this->actingAs($viewer)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSee('name="service_type"', false)
            ->assertSee('name="serial_number"', false)
            ->assertSee('name="station_id"', false)
            ->assertSee('name="line_code"', false)
            ->assertSee('name="incident_date"', false)
            ->assertSee('name="status"', false);

        $filters = [
            ['service_type' => SdmType::Cfs->value],
            ['station_id' => $targetStation->id],
            ['line_code' => $targetLine->code],
            ['incident_date' => '2026-09-10'],
            ['status' => MemoStatus::Submitted->value],
        ];

        foreach ($filters as $filter) {
            $this->actingAs($viewer)->get(route('sdm-memos.index', $filter))
                ->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => collect($memos->items())->pluck('id')->all() === [$target->id])
                ->assertDontSee($target->serial_number)
                ->assertDontSee($other->serial_number);
        }
    }

    public function test_administrator_can_manage_master_data_and_referenced_records_cannot_be_deleted(): void
    {
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);

        $this->actingAs($administrator)->post(route('lines.store'), ['code' => 'YELLOW', 'name' => 'Yellow Line', 'is_active' => '1'])->assertRedirect();
        $line = Line::query()->where('code', 'YELLOW')->sole();
        Station::query()->create(['code' => 'YS1', 'name' => 'Yellow Station', 'line_id' => $line->id, 'is_active' => true]);

        $this->actingAs($administrator)->delete(route('lines.destroy', $line))->assertSessionHasErrors('line');
        $this->assertModelExists($line);
    }

    public function test_line_names_may_repeat_but_line_codes_must_remain_unique(): void
    {
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);

        $this->actingAs($administrator)->post(route('lines.store'), [
            'code' => 'BLUE-1',
            'name' => 'Blue Line',
            'is_active' => '1',
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->actingAs($administrator)->post(route('lines.store'), [
            'code' => 'BLUE-2',
            'name' => 'Blue Line',
            'is_active' => '1',
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->assertSame(2, Line::query()->where('name', 'Blue Line')->count());

        $this->actingAs($administrator)->post(route('lines.store'), [
            'code' => 'BLUE-1',
            'name' => 'Another Blue Line',
            'is_active' => '1',
        ])->assertSessionHasErrors('code');
    }

    public function test_existing_stations_are_displayed_linewise(): void
    {
        $administrator = User::factory()->create();
        $administrator->assignRole(UserRole::Administrator->value);
        $zuluCodeLine = Line::query()->create(['code' => 'ZULU', 'name' => 'Alpha Line', 'is_active' => true]);
        $alphaCodeLine = Line::query()->create(['code' => 'ALPHA', 'name' => 'Zulu Line', 'is_active' => true]);

        Station::query()->create(['code' => 'ZULU-02', 'name' => 'Zulu Second', 'line_id' => $zuluCodeLine->id, 'is_active' => true]);
        Station::query()->create(['code' => 'ALPHA-01', 'name' => 'Alpha First', 'line_id' => $alphaCodeLine->id, 'is_active' => true]);
        Station::query()->create(['code' => 'ZULU-01', 'name' => 'Zulu First', 'line_id' => $zuluCodeLine->id, 'is_active' => true]);

        $this->actingAs($administrator)->get(route('stations.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'data-line-code="ALPHA"',
                'Alpha First',
                'data-line-code="ZULU"',
                'Zulu First',
                'Zulu Second',
            ], false);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_sc_and_sm_create_forms_always_offer_supporting_document_uploads(bool $stationManager): void
    {
        [$user, , $station] = $this->stationUserWithLine();
        if ($stationManager) {
            $user->syncRoles([UserRole::StationManager->value]);
        }

        $response = $this->actingAs($user)->withSession(['auth.station_id' => $station->id])
            ->get(route('sdm-memos.create'))->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//input[@type="file" and @name="attachments[]"]')->length);
        $this->assertSame(0, $xpath->query('//input[@name="attachments[]"]/ancestor::*[@x-show or @x-cloak or @hidden]')->length, 'Supporting documents must be available without selecting a public complaint.');
        $this->assertSame('.pdf,.jpg,.jpeg,.png', $xpath->evaluate('string(//input[@name="attachments[]"]/@accept)'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_sc_and_sm_can_save_supported_document_types_without_a_public_complaint(bool $stationManager): void
    {
        $data = $this->attachmentMemoData($stationManager);
        Storage::fake('local');

        $this->post(route('sdm-memos.store'), [
            ...$data,
            'attachments' => [
                UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->image('photo.jpg'),
                UploadedFile::fake()->image('photo.jpeg'),
                UploadedFile::fake()->image('scan.png'),
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame(4, $memo->attachments()->count());
        $this->assertCount(4, Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.created', 'auditable_id' => $memo->id]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_sc_and_sm_supporting_documents_reject_unsupported_file_types(bool $stationManager): void
    {
        $data = $this->attachmentMemoData($stationManager);
        Storage::fake('local');

        $this->post(route('sdm-memos.store'), [
            ...$data,
            'attachments' => [UploadedFile::fake()->create('unsupported.zip', 10, 'application/zip')],
        ])->assertRedirect()->assertSessionHasErrors(['attachments.0' => 'The attachments.0 field must be a file of type: pdf, jpg, jpeg, png.']);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseCount('memo_attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_attachment_count_is_rejected_for_sc_and_sm_creation(bool $stationManager, bool $submit): void
    {
        $data = $this->attachmentMemoData($stationManager);
        Storage::fake('local');
        $data['attachments'] = array_map(fn (int $index) => UploadedFile::fake()->create("proof-{$index}.pdf", 10, 'application/pdf'), range(1, 6));

        $this->post(route($submit ? 'sdm-memos.store-and-submit' : 'sdm-memos.store'), $data)
            ->assertRedirect()
            ->assertSessionHasErrors(['attachments' => 'A memo can contain no more than five attachments.']);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseCount('memo_attachments', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.created']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_oversized_attachment_is_rejected_for_sc_and_sm_creation(bool $stationManager, bool $submit): void
    {
        $data = $this->attachmentMemoData($stationManager);
        Storage::fake('local');
        $data['attachments'] = [UploadedFile::fake()->create('oversized.pdf', 10241, 'application/pdf')];

        $this->post(route($submit ? 'sdm-memos.store-and-submit' : 'sdm-memos.store'), $data)
            ->assertRedirect()
            ->assertSessionHasErrors(['attachments.0' => 'Each attachment must be 10 MB or smaller.']);

        $this->assertDatabaseCount('service_deficiency_memos', 0);
        $this->assertDatabaseCount('memo_attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function test_five_attachments_at_the_size_limit_are_accepted_for_sc_and_sm_creation(bool $stationManager, bool $submit): void
    {
        $data = $this->attachmentMemoData($stationManager);
        Storage::fake('local');
        $data['attachments'] = array_map(fn (int $index) => UploadedFile::fake()->create("proof-{$index}.pdf", 10240, 'application/pdf'), range(1, 5));

        $this->post(route($submit ? 'sdm-memos.store-and-submit' : 'sdm-memos.store'), $data)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame($submit ? ($stationManager ? MemoStatus::UnderReview : MemoStatus::Submitted) : MemoStatus::Draft, $memo->status);
        $this->assertSame(5, $memo->attachments()->count());
        $this->assertCount(5, Storage::disk('local')->allFiles());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_saved_attachments_count_toward_the_limit_on_edit(bool $stationManager): void
    {
        $data = $this->attachmentMemoData($stationManager);
        Storage::fake('local');
        $this->post(route('sdm-memos.store'), [
            ...$data,
            'attachments' => array_map(fn (int $index) => UploadedFile::fake()->create("proof-{$index}.pdf", 10, 'application/pdf'), range(1, 4)),
        ])->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();

        $this->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertSee('data-existing-attachments="4"', false)
            ->assertSee('data-max-files="5"', false)
            ->assertSee('data-max-file-size="10485760"', false)
            ->assertSee('@change="validateAttachments($el)"', false);

        $this->post(route('sdm-memos.update', $memo), [
            ...$data,
            'attachments' => [UploadedFile::fake()->create('fifth.pdf', 10, 'application/pdf'), UploadedFile::fake()->create('sixth.pdf', 10, 'application/pdf')],
        ])->assertSessionHasErrors(['attachments' => 'A memo can contain no more than five attachments.']);

        $this->assertSame(4, $memo->attachments()->count());
        $this->assertCount(4, Storage::disk('local')->allFiles());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_creators_can_replace_discrepancies_during_edit_and_validation_preserves_an_empty_selection(bool $stationManager): void
    {
        $data = $this->attachmentMemoData($stationManager);
        $this->post(route('sdm-memos.store-and-submit'), $data)->assertSessionHasNoErrors();
        $memo = ServiceDeficiencyMemo::query()->sole();
        $editUrl = route('sdm-memos.edit', $memo);
        $data['deficiencies'] = [DeficiencyType::MobilePhoneOnDuty->value];

        $this->post(route('sdm-memos.update', $memo), $data)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('memo_deficiencies', ['memo_id' => $memo->id, 'type' => DeficiencyType::MobilePhoneOnDuty->value]);
        $this->assertDatabaseMissing('memo_deficiencies', ['memo_id' => $memo->id, 'type' => DeficiencyType::DressCode->value]);
        $edit = $memo->auditLogs()->whereIn('event', ['memo.updated', 'memo.station_manager.edited'])->sole();
        $this->assertSame(DeficiencyType::DressCode->value, $edit->before_values['deficiencies'][0]['type']);
        $this->assertSame(DeficiencyType::MobilePhoneOnDuty->value, $edit->after_values['deficiencies'][0]['type']);
        $this->get($editUrl)->assertOk()->assertSee('data-selected-deficiencies=\'["mobile_phone_on_duty"]\'', false);

        unset($data['deficiencies']);
        $this->from($editUrl)->post(route('sdm-memos.update', $memo), $data)
            ->assertRedirect($editUrl)->assertSessionHasErrors('deficiencies');
        $this->get($editUrl)->assertOk()->assertSee("data-selected-deficiencies='[]'", false);
        $this->assertSame(DeficiencyType::MobilePhoneOnDuty, $memo->deficiencies()->sole()->type);
    }

    private function attachmentMemoData(bool $stationManager): array
    {
        [$user, , $station] = $this->stationUserWithLine();
        if ($stationManager) {
            $user->syncRoles([UserRole::StationManager->value]);
        }
        $this->actingAs($user)->withSession(['auth.station_id' => $station->id]);
        $contractor = Contractor::query()->create(['name' => 'Attachment Test Partner', 'is_active' => true]);

        return [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-ATTACHMENT',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'line_manager_employee_number' => User::query()->role(UserRole::AssistantManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::DressCode->value],
        ];
    }

    private function stationUser(): User
    {
        [$user] = $this->stationUserWithLine();

        return $user;
    }

    private function shortDeploymentMemoData(): array
    {
        $user = $this->stationUser();
        $this->actingAs($user);
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        return [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => '18-08-2026',
            'incident_time' => '14:25',
            'staff_name' => 'Test Staff',
            'employee_number' => 'EMP-SHORT',
            'number_of_days' => '2',
            'station_manager_employee_number' => User::query()->role(UserRole::StationManager->value)->value('employee_number'),
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::DressCode->value, DeficiencyType::ShortDeployment->value],
        ];
    }

    private function stationUserWithLine(string $code = 'RED'): array
    {
        $line = Line::query()->create(['code' => $code, 'name' => $code.' Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => $code.'-01', 'name' => $code.' Station', 'line_id' => $line->id, 'is_active' => true]);
        $user = User::factory()->create(['station_id' => $station->id]);
        $user->assignRole(UserRole::Station->value);
        $stationManager = User::factory()->create(['employee_number' => $code.'-SM-1']);
        $stationManager->assignRole(UserRole::StationManager->value);
        $lineManager = User::factory()->create(['employee_number' => $code.'-AM-1']);
        $lineManager->assignRole(UserRole::AssistantManager->value);
        if (! User::query()->role(UserRole::ManagerOperations->value)->exists()) {
            $operationsManager = User::factory()->create();
            $operationsManager->assignRole(UserRole::ManagerOperations->value);
        }

        if (! User::query()->role(UserRole::DeputyGeneralManager->value)->exists()) {
            $dgm = User::factory()->create();
            $dgm->assignRole(UserRole::DeputyGeneralManager->value);
        }

        return [$user, $line, $station];
    }

    private function draft(User $user, SdmType $type, string $serial): ServiceDeficiencyMemo
    {
        $this->actingAs($user)->post(route('sdm-memos.store'), ['service_type' => $type->value])->assertRedirect();

        $memo = ServiceDeficiencyMemo::query()->whereBelongsTo($user, 'creator')->latest('id')->firstOrFail();
        $memo->update(['serial_number' => $serial]);

        return $memo;
    }
}
