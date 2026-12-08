<?php

namespace App\Http\Requests\Concerns;

use App\Enums\DeficiencyType;
use App\Enums\SdmType;
use App\Models\ServiceDeficiencyMemo;
use App\Support\DeficiencyCatalog;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait ValidatesAdditionalMemoDeficiencies
{
    private function additionalDeficiencyRules(ServiceDeficiencyMemo $memo, bool $allowed): array
    {
        $available = array_diff(DeficiencyCatalog::valuesFor($memo->service_type), $memo->deficiencies->pluck('type')->map->value->all());
        $rules = [
            'additional_deficiencies' => [Rule::prohibitedIf(! $allowed), 'nullable', 'array', 'max:25'],
            'additional_deficiencies.*' => ['array:type,remarks,overcharge_amount,shortfall_count,booked_shift_from,booked_shift_to,actual_reporting_time,complaint_number,complaint_station_id,amount_type,amount,hidden_cash_amount,tom_ccc_number,end_of_shift_receipt_number,check_date,check_time'],
            'additional_deficiencies.*.type' => ['required', 'string', 'distinct', Rule::in($available)],
            'additional_deficiencies.*.remarks' => ['nullable', 'string', 'max:5000'],
            'deficiency_attachments' => [Rule::prohibitedIf(! $allowed), 'nullable', 'array', 'max:'.max(0, 5 - $memo->attachments()->count())],
            'deficiency_attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'],
        ];

        foreach (DeficiencyCatalog::valuesFor($memo->service_type) as $type) {
            if (! is_array($this->input('additional_deficiencies.'.$type))) {
                continue;
            }
            $key = 'additional_deficiencies.'.$type.'.';
            $rules[$key.'type'] = ['required', Rule::in([$type]), Rule::in($available)];
            if ($type === DeficiencyType::Other->value) {
                $rules[$key.'remarks'] = ['required', 'string', 'max:5000'];
            }
            if ($type === DeficiencyType::Overcharging->value) {
                $rules[$key.'overcharge_amount'] = ['required', 'numeric', 'decimal:0,2', 'between:0,9999999999.99'];
            }
            if ($type === DeficiencyType::ShortDeployment->value) {
                $rules[$key.'shortfall_count'] = ['required', 'integer', 'min:1', 'max:4294967295'];
            }
            if ($type === DeficiencyType::LateReporting->value) {
                foreach (['booked_shift_from', 'booked_shift_to', 'actual_reporting_time'] as $field) {
                    $rules[$key.$field] = ['required', 'date_format:H:i'];
                }
            }
            if ($type === DeficiencyType::PublicComplaint->value && $memo->service_type === SdmType::Ticketing) {
                $rules[$key.'complaint_number'] = ['required', 'string', 'max:100'];
                $rules[$key.'complaint_station_id'] = ['required', 'integer', Rule::exists('stations', 'id')->where('is_active', true)];
                $rules['deficiency_attachments'][] = Rule::requiredIf(! $memo->attachments()->exists());
            }
            if ($type === DeficiencyType::CashCheck->value) {
                $rules[$key.'amount'] = ['nullable', 'required_without:'.$key.'hidden_cash_amount', 'integer', 'min:1', 'max:9999999999'];
                $rules[$key.'amount_type'] = ['nullable', 'required_with:'.$key.'amount', Rule::in(['excess', 'short'])];
                $rules[$key.'hidden_cash_amount'] = ['nullable', 'integer', 'min:1', 'max:9999999999'];
                foreach (['tom_ccc_number', 'end_of_shift_receipt_number'] as $field) {
                    $rules[$key.$field] = ['nullable', 'string', 'max:100'];
                }
                $rules[$key.'check_date'] = ['nullable', 'required_with:'.$key.'check_time', 'date_format:Y-m-d', 'before_or_equal:today'];
                $rules[$key.'check_time'] = ['nullable', 'required_with:'.$key.'check_date', 'date_format:H:i'];
            }
        }

        return $rules;
    }

    private function validateAdditionalDeficiencyDetails(Validator $validator): void
    {
        foreach ((array) $this->input('additional_deficiencies', []) as $type => $details) {
            if (! is_array($details) || ($details['type'] ?? null) !== $type) {
                $validator->errors()->add('additional_deficiencies', 'Select a valid additional deficiency.');
            }
        }
        $key = 'additional_deficiencies.'.DeficiencyType::LateReporting->value.'.';
        $fields = ['booked_shift_from', 'booked_shift_to', 'actual_reporting_time'];
        foreach ($fields as $field) {
            if (! $this->filled($key.$field) || $validator->errors()->has($key.$field)) {
                return;
            }
        }
        [$start, $end, $actual] = array_map(fn (string $field): string => $this->input($key.$field), $fields);
        $withinShift = $start <= $end ? $actual >= $start && $actual <= $end : $actual >= $start || $actual <= $end;
        if (! $withinShift) {
            $validator->errors()->add($key.'actual_reporting_time', 'Actual reporting time must be between the shift start and end times.');
        }
    }
}
