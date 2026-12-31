<?php

namespace App\Http\Requests;

use App\Contracts\Repositories\ServiceContractRepositoryInterface;
use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Models\Contractor;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use App\Services\OpsStationMappingService;
use App\Support\DeficiencyCatalog;
use App\Support\OutsourcedStaffIdentifier;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class MemoRequest extends FormRequest
{
    abstract protected function isSubmission(): bool;

    protected function failedValidation(ValidatorContract $validator): void
    {
        $this->maskEmployeeIdentifier();
        parent::failedValidation($validator);
    }

    protected function passedValidation(): void
    {
        // Keep the validator's original value for server-side resolution, but never flash Aadhaar on a later workflow error.
        $this->maskEmployeeIdentifier();
    }

    private function maskEmployeeIdentifier(): void
    {
        $identifier = $this->input('employee_number');
        if (is_string($identifier)) {
            $input = ['employee_number' => OutsourcedStaffIdentifier::mask($identifier)];
            $this->merge($input);
            // Form requests are copied from the base request, which the exception handler flashes.
            $this->container->make('request')->merge($input);
        }
    }

    protected function prepareForValidation(): void
    {
        $memo = $this->route('sdm_memo');
        $stationId = $memo instanceof ServiceDeficiencyMemo
            ? $memo->station_id
            : $this->session()->get('auth.station_id', $this->user()?->station_id);

        if (! $this->requiresLineChoice() && $stationId !== null && ! $this->user()?->hasAnyRole([UserRole::Aft->value, UserRole::CmcStaff->value])) {
            $this->merge(['station_id' => $stationId]);
        }

        $incidentDate = $this->input('incident_date');
        if (is_string($incidentDate) && preg_match('/^(\d{2})-(\d{2})-(\d{4})$/D', $incidentDate, $parts) === 1) {
            $this->merge(['incident_date' => "{$parts[3]}-{$parts[2]}-{$parts[1]}"]);
        }

        $lateReporting = $this->input('late_reporting');
        if (is_array($lateReporting)) {
            foreach (['booked_shift_from', 'booked_shift_to', 'actual_reporting_time'] as $field) {
                $time = $lateReporting[$field] ?? null;
                if (is_string($time) && preg_match('/^\d{2}:\d{2}:00$/D', $time) === 1) {
                    $lateReporting[$field] = substr($time, 0, 5);
                }
            }

            $this->merge(['late_reporting' => $lateReporting]);
        }

        $cashCheckSelected = in_array(
            DeficiencyType::CashCheck->value,
            (array) $this->input('deficiencies', []),
            true,
        );

        if (SdmType::tryFrom($this->string('service_type')->toString()) !== SdmType::Ticketing || ! $cashCheckSelected) {
            $this->request->remove('cash_check');
        }
    }

    private function requiresLineChoice(): bool
    {
        return $this->route('sdm_memo') === null && $this->session()->has('sso.line_choice_name');
    }

    public function rules(): array
    {
        $strict = $this->requiresCompleteMemo();
        $types = $this->input('deficiencies', []);
        $shortDeploymentSelected = in_array(DeficiencyType::ShortDeployment->value, (array) $types, true);
        $otherRemarks = $this->input('deficiency_remarks.'.DeficiencyType::Other->value);
        $hasLegacyOtherRemarks = $this->missing('station_record_brief_remarks') && is_string($otherRemarks) && filled($otherRemarks);
        $requiresRemarks = $strict
            && in_array(DeficiencyType::Other->value, (array) $types, true)
            && ! $hasLegacyOtherRemarks;
        $serviceType = SdmType::tryFrom($this->string('service_type')->toString());
        $requiresPublicComplaint = $serviceType === SdmType::Ticketing
            && in_array(DeficiencyType::PublicComplaint->value, (array) $types, true);
        $requiresOverchargeAmount = $serviceType === SdmType::Ticketing
            && in_array(DeficiencyType::Overcharging->value, (array) $types, true);
        $memo = $this->route('sdm_memo');
        $deficiencyValues = DeficiencyCatalog::valuesFor($serviceType, $memo instanceof ServiceDeficiencyMemo && $memo->hasLegacyTomDeficiency());
        $isStationController = $this->isStationControllerUser();
        $isStationManager = $this->user()?->hasRole(UserRole::StationManager->value) ?? false;
        $rules = [
            'service_type' => ['required', Rule::enum(SdmType::class)],
            'is_urgent' => ['sometimes', 'boolean'],
            'contractor_id' => [$strict ? 'required' : 'nullable', Rule::exists(Contractor::class, 'id')->where(fn (Builder $query) => $query->where('is_active', true))],
            'station_id' => ['required', 'integer', Rule::exists(Station::class, 'id')->where('is_active', true)],
            'incident_date' => [$strict ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'incident_time' => [$strict ? 'required' : 'nullable', 'date_format:H:i'],
            'staff_name' => [$strict ? 'required' : 'nullable', 'string', 'max:255'],
            'employee_number' => [$strict ? 'required' : 'nullable', 'string', 'max:100'],
            'station_record_brief_remarks' => [Rule::requiredIf($requiresRemarks), 'nullable', 'string', 'max:5000'],
            'station_manager_employee_number' => [Rule::requiredIf($this->isSubmission() && $isStationController), 'nullable', 'string', 'max:100'],
            'line_manager_employee_number' => [Rule::requiredIf($this->isSubmission() && $isStationManager), 'nullable', 'string', 'max:100'],
            'deficiencies' => $strict ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'deficiencies.*' => [Rule::in($deficiencyValues), 'distinct'],
            'outsourced_staff_acknowledged' => [$strict && ! $this->user()?->hasRole(UserRole::CmcStaff->value) ? 'accepted' : 'nullable', 'boolean'],
            'deficiency_remarks' => ['nullable', 'array'],
            'deficiency_remarks.*' => ['nullable', 'string', 'max:5000'],
            'overcharge_amount' => [Rule::excludeIf(! in_array(DeficiencyType::Overcharging->value, (array) $types, true)), Rule::requiredIf($requiresOverchargeAmount), 'nullable', 'numeric', 'decimal:0,2', 'between:0,9999999999.99'],
            'number_of_days' => [
                Rule::excludeIf(! $shortDeploymentSelected),
                'bail',
                Rule::requiredIf($this->isSubmission() && $shortDeploymentSelected),
                'nullable',
                'integer',
                'min:1',
                'max:4294967295',
            ],
            'shortfall_count' => [
                Rule::excludeIf(! $shortDeploymentSelected),
                'bail',
                Rule::requiredIf($this->isSubmission() && $shortDeploymentSelected),
                'nullable',
                'integer',
                'min:1',
                'max:4294967295',
            ],
            'late_reporting' => ['nullable', 'array'],
            'late_reporting.booked_shift_from' => [Rule::requiredIf($strict && in_array(DeficiencyType::LateReporting->value, $types, true)), 'nullable', 'date_format:H:i'],
            'late_reporting.booked_shift_to' => [Rule::requiredIf($strict && in_array(DeficiencyType::LateReporting->value, $types, true)), 'nullable', 'date_format:H:i'],
            'late_reporting.actual_reporting_time' => [Rule::requiredIf($strict && in_array(DeficiencyType::LateReporting->value, $types, true)), 'nullable', 'date_format:H:i'],
            'public_complaint' => ['nullable', 'array'],
            'public_complaint.number' => [Rule::requiredIf($requiresPublicComplaint), 'nullable', 'string', 'max:100'],
            'public_complaint.station_id' => ['nullable', 'required_with:public_complaint.number', Rule::exists(Station::class, 'id')->where(fn (Builder $query) => $query->where('is_active', true))],
            'cash_check' => ['nullable', 'array'],
            'cash_check.tom_ccc_number' => ['nullable', 'string', 'max:100'],
            'cash_check.end_of_shift_receipt_number' => ['nullable', 'string', 'max:100'],
            'cash_check.check_date' => ['nullable', 'required_with:cash_check.check_time', 'date_format:Y-m-d', 'before_or_equal:today'],
            'cash_check.check_time' => ['nullable', 'required_with:cash_check.check_date', 'date_format:H:i'],
            'cash_check.difference_amount' => ['nullable', 'numeric', 'between:-9999999999.99,9999999999.99'],
            'cash_check.excess_amount' => ['bail', 'nullable', 'integer', 'min:1', 'max:9999999999'],
            'cash_check.short_amount' => ['bail', 'nullable', 'integer', 'min:1', 'max:9999999999'],
            'cash_check.amount_type' => ['nullable', 'required_with:cash_check.amount', 'string', Rule::in(['excess', 'short'])],
            'cash_check.amount' => ['bail', 'nullable', 'integer', 'min:1', 'max:9999999999'],
            'cash_check.hidden_cash_amount' => ['bail', 'nullable', 'integer', 'min:1', 'max:9999999999'],
            'cash_check.checking_official_name' => ['nullable', 'string', 'max:255'],
            'cash_check.checking_official_designation' => ['nullable', 'string', 'max:100'],
            'cash_check.checking_official_employee_number' => ['nullable', 'string', 'max:100'],
            'cash_check.remarks' => ['nullable', 'string', 'max:5000'],
            'attachments' => [
                Rule::requiredIf(fn (): bool => $requiresPublicComplaint
                    && ! ($memo instanceof ServiceDeficiencyMemo && $memo->attachments()->exists())),
                'nullable', 'array', 'max:5',
            ],
            'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'],
        ];

        if ($serviceType !== SdmType::Ticketing) {
            $rules['cash_check'] = ['prohibited'];
        }

        if ($this->requiresLineChoice()) {
            $choices = $this->container->make(OpsStationMappingService::class)
                ->memoChoices($this->session()->get('sso.line_choice_name'));
            $rules['station_id'] = ['bail', 'required', 'integer', Rule::in($choices->modelKeys())];
        } elseif ($this->user()?->hasRole(UserRole::CmcStaff->value)) {
            $rules['line_code'] = ['required', 'string', 'max:255'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            ...($this->requiresLineChoice() ? [
                'station_id.required' => 'Select the line where the incident occurred.',
                'station_id.in' => 'Select an approved line for your OPS station.',
            ] : []),
            'outsourced_staff_acknowledged.accepted' => 'Confirm that you have received acknowledgement from outsourced staff.',
            'station_record_brief_remarks.required' => 'Enter remarks for Other Discrepancy.',
            'public_complaint.number.required' => 'Enter the Public Complaint No. for Clause No. 6.',
            'attachments.required' => 'Attach at least one supporting document for Clause No. 6.',
            'attachments.max' => 'A memo can contain no more than five attachments.',
            'attachments.*.max' => 'Each attachment must be 10 MB or smaller.',
            'overcharge_amount.required' => 'Enter the Overcharged Amount for Clause No. 12.',
            'number_of_days.required' => 'Enter the number of days for short deployment.',
            'number_of_days.integer' => 'Enter a positive whole number for the number of days.',
            'number_of_days.min' => 'Enter a positive whole number for the number of days.',
            'shortfall_count.required' => 'Enter the number of staff shortfalls.',
            'shortfall_count.integer' => 'Enter a positive whole number for the staff shortfall.',
            'shortfall_count.min' => 'Enter a positive whole number for the staff shortfall.',
            'cash_check.*.integer' => 'Enter a whole number greater than 0.',
            'cash_check.*.min' => 'Enter a whole number greater than 0.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->requiresLineChoice() && $this->user()?->hasRole(UserRole::CmcStaff->value)
                && ! $validator->errors()->hasAny(['station_id', 'line_code'])) {
                $station = Station::query()->with(['metroLine', 'lineSection'])->find($this->integer('station_id'));
                if (! $station?->metroLine?->is_active
                    || ! in_array($this->input('line_code'), [$station->metroLine->code, $station->lineSection?->code], true)) {
                    $validator->errors()->add('station_id', 'Select an active station on the selected line.');
                }
            }

            $types = $this->input('deficiencies', []);
            $cashSelected = in_array(DeficiencyType::CashCheck->value, $types, true);

            $this->validateActualReportingTime($validator);

            if (! $validator->errors()->hasAny(['cash_check.excess_amount', 'cash_check.short_amount'])
                && (float) $this->input('cash_check.excess_amount', 0) > 0
                && (float) $this->input('cash_check.short_amount', 0) > 0) {
                foreach (['excess_amount', 'short_amount'] as $field) {
                    $validator->errors()->add('cash_check.'.$field, 'Enter either an excess amount or a short amount, not both.');
                }
            }

            if ($cashSelected && SdmType::tryFrom($this->string('service_type')->toString()) !== SdmType::Ticketing) {
                $validator->errors()->add('deficiencies', 'TOM / CCC Inspection is available only for Ticketing memos.');
            }

            if ($this->requiresCompleteMemo() && $cashSelected && $this->input('service_type') === SdmType::Ticketing->value) {
                $this->validateCashAmountPresent($validator);
            }

            if ($this->requiresContractWorkflow()
                && ! $validator->errors()->hasAny(['contractor_id', 'service_type', 'incident_date', 'station_id'])) {
                $matchingContracts = app(ServiceContractRepositoryInterface::class)->matchingForMemo(
                    $this->integer('contractor_id'),
                    SdmType::from($this->string('service_type')->toString()),
                    $this->string('incident_date')->toString(),
                    $this->integer('station_id'),
                )->count();

                if ($matchingContracts === 0) {
                    $validator->errors()->add('contractor_id', 'No active published contract matches this contractor, service type, and incident date.');
                } elseif ($matchingContracts > 1) {
                    $validator->errors()->add('contractor_id', 'More than one active contract matches these details. Ask an administrator to correct the contract dates.');
                }
            }

            if ($this->isSubmission()
                && $this->isStationControllerUser()
                && $this->filled('station_manager_employee_number')
                && ! $validator->errors()->has('station_manager_employee_number')) {
                $stationManager = User::query()
                    ->role(UserRole::StationManager->value)
                    ->where('employee_number', $this->string('station_manager_employee_number')->toString())
                    ->where('is_enabled', true)
                    ->exists();

                if (! $stationManager) {
                    $validator->errors()->add('station_manager_employee_number', 'Enter the employee number of an enabled Station Manager.');
                }
            }

            if ($this->isSubmission()
                && $this->user()?->hasRole(UserRole::StationManager->value)
                && $this->filled('line_manager_employee_number')
                && ! $validator->errors()->has('line_manager_employee_number')) {
                $lineManager = User::query()
                    ->role(UserRole::AssistantManager->value)
                    ->where('employee_number', $this->string('line_manager_employee_number')->toString())
                    ->where('is_enabled', true)
                    ->exists();

                if (! $lineManager) {
                    $validator->errors()->add('line_manager_employee_number', 'Enter the employee number of an enabled Manager/Assistant Manager (O)-Line.');
                }
            }

            $memo = $this->route('sdm_memo');
            $existing = $memo instanceof ServiceDeficiencyMemo ? $memo->attachments()->count() : 0;
            if ($existing + count($this->file('attachments', [])) > 5) {
                $validator->errors()->add('attachments', 'A memo can contain no more than five attachments.');
            }
        }];
    }

    private function validateCashAmountPresent(Validator $validator): void
    {
        if ($validator->errors()->hasAny([
            'cash_check', 'cash_check.amount', 'cash_check.hidden_cash_amount',
            'cash_check.excess_amount', 'cash_check.short_amount', 'cash_check.difference_amount',
        ])) {
            return;
        }

        // Match the service's input precedence so ignored legacy values cannot satisfy the requirement.
        $mismatchFields = match (true) {
            $this->hasAny(['cash_check.amount', 'cash_check.amount_type']) => ['amount'],
            $this->hasAny(['cash_check.excess_amount', 'cash_check.short_amount']) => ['excess_amount', 'short_amount'],
            default => ['difference_amount'],
        };
        $hasAmount = collect([...$mismatchFields, 'hidden_cash_amount'])
            ->contains(fn (string $field): bool => (float) $this->input('cash_check.'.$field, 0) !== 0.0);

        if (! $hasAmount) {
            $validator->errors()->add('cash_check.amount', 'Enter an excess amount, a short amount, or a hidden cash amount.');
        }
    }

    private function validateActualReportingTime(Validator $validator): void
    {
        if (! in_array(DeficiencyType::LateReporting->value, (array) $this->input('deficiencies', []), true)) {
            return;
        }

        foreach (['booked_shift_from', 'booked_shift_to', 'actual_reporting_time'] as $field) {
            if ($validator->errors()->has('late_reporting.'.$field) || ! $this->filled('late_reporting.'.$field)) {
                return;
            }
        }

        $start = $this->input('late_reporting.booked_shift_from');
        $end = $this->input('late_reporting.booked_shift_to');
        $actual = $this->input('late_reporting.actual_reporting_time');
        $withinShift = $start <= $end
            ? $actual >= $start && $actual <= $end
            : $actual >= $start || $actual <= $end;

        if (! $withinShift) {
            $validator->errors()->add('late_reporting.actual_reporting_time', 'Actual reporting time must be between the shift start and end times.');
        }
    }

    private function requiresCompleteMemo(): bool
    {
        $memo = $this->route('sdm_memo');

        return $this->isSubmission() || ($memo instanceof ServiceDeficiencyMemo && $memo->status !== MemoStatus::Draft);
    }

    private function requiresContractWorkflow(): bool
    {
        return $this->isSubmission() && (config('sdm.require_contract_workflow')
            || $this->user()?->hasAnyRole([UserRole::Aft->value, UserRole::CmcStaff->value]));
    }

    private function isStationControllerUser(): bool
    {
        $user = $this->user();

        return $user !== null
            && ! $user->hasRole(UserRole::StationManager->value)
            && ! $user->hasRole(UserRole::Administrator->value)
            && ! $user->hasRole(UserRole::Aft->value)
            && ! $user->hasRole(UserRole::CmcStaff->value)
            && $user->can(UserPermission::SubmitOwnDraftMemos->value);
    }
}
