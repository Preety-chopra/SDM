<?php

namespace App\Http\Requests;

use App\Enums\UserPermission;
use App\Models\AftCashCheckReport;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\Station;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveAftCashCheckReportRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $entries = $this->input('entries');
        if (! is_array($entries)) {
            return;
        }
        foreach ($entries as &$entry) {
            if (! is_array($entry) || ! is_string($entry['check_date'] ?? null)
                || ! preg_match('/^\d{2}-\d{2}-\d{4}$/', $entry['check_date'])) {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!d-m-Y', $entry['check_date']);
            if ($date && $date->format('d-m-Y') === $entry['check_date']) {
                $entry['check_date'] = $date->format('Y-m-d');
            }
        }
        $this->merge(['entries' => $entries]);
    }

    public function authorize(): bool
    {
        $report = $this->route('aft_cash_check_report');
        $submitting = $this->input('action') === 'submit';

        return ($report instanceof AftCashCheckReport
            ? $this->user()->can($submitting ? 'submit' : 'update', $report)
            : $this->user()->can('create', AftCashCheckReport::class))
            && (! $submitting || $this->user()->can(UserPermission::SubmitOwnDraftMemos->value));
    }

    public function rules(): array
    {
        $required = $this->input('action') === 'submit' ? 'required' : 'nullable';
        $rules = [
            'action' => ['required', Rule::in(['save', 'submit'])],
            'entries' => ['required', 'array', 'min:1', 'max:100'],
            'entries.*' => ['required', 'array'],
            'entries.*.check_date' => [$required, 'date_format:Y-m-d', 'before_or_equal:'.now()->toDateString()],
            'entries.*.check_time' => ['nullable', 'date_format:H:i'],
            'entries.*.line_id' => [$required, 'integer', Rule::exists(Line::class, 'id')->where('is_active', true)],
            'entries.*.station_id' => [$required, 'integer', Rule::exists(Station::class, 'id')->where(fn (Builder $query) => $query
                ->where('is_active', true)->whereIn('line_id', Line::query()->select('id')->where('is_active', true)))],
            'entries.*.operator_name' => [$required, 'string', 'max:255'],
            'entries.*.check_type' => [$required, Rule::in(['SURP'])],
            'entries.*.employer' => [$required, 'string', 'max:100', Rule::in(['DMRC', ...Contractor::query()->where('is_active', true)->pluck('name')->all()])],
            'entries.*.eos_number' => ['nullable', 'string', 'max:100'],
            'entries.*.hidden_amount' => ['nullable', ...self::wholeCashRules()],
            'entries.*.overcharge_amount' => ['nullable', ...self::wholeCashRules()],
            'entries.*.aft_remarks' => ['nullable', 'string', 'max:5000'],
            'entries.*.remarks' => ['prohibited'],
            'entries.*.cumulative_negative_points' => ['prohibited'],
            'entries.*.penalty_amount' => ['prohibited'],
        ];
        foreach (['tom_number', 'employee_number'] as $field) {
            $rules['entries.*.'.$field] = [$required, 'string', 'max:100'];
        }
        foreach (['cash_as_per_eos', 'actual_cash'] as $field) {
            $rules['entries.*.'.$field] = [$required, ...self::wholeCashRules()];
        }
        foreach (is_array($this->input('entries')) ? $this->input('entries') : [] as $index => $entry) {
            if (is_array($entry) && is_scalar($entry['line_id'] ?? null) && ctype_digit((string) $entry['line_id'])) {
                $rules['entries.'.$index.'.station_id'] = [$required, 'integer', Rule::exists(Station::class, 'id')
                    ->where('is_active', true)->where('line_id', $entry['line_id'])
                    ->whereIn('line_id', Line::query()->select('id')->where('is_active', true))];
            }
        }

        return $rules;
    }

    public static function amountRules(): array
    {
        return ['nullable', 'numeric', 'between:0,999999999999.99', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/'];
    }

    private static function wholeCashRules(): array
    {
        return ['numeric', 'between:0,999999999999', 'regex:/^\d{1,12}$/'];
    }

    public function messages(): array
    {
        return [
            'entries.*.station_id.exists' => 'Choose an active station on the selected active line.',
            'entries.*.line_id.exists' => 'Choose an active line.',
            'entries.*.employer.in' => 'Choose DMRC or an active contractor agency.',
            'entries.*.check_type.in' => 'The type of check must be SURP.',
            'entries.*.check_date.date_format' => 'Enter the date in dd-mm-yyyy format.',
            'entries.*.check_date.before_or_equal' => 'The check date must be today or earlier.',
            'entries.*.cash_as_per_eos.regex' => 'Enter cash as per EOS in whole numbers.',
            'entries.*.actual_cash.regex' => 'Enter actual cash in whole numbers.',
            'entries.*.hidden_amount.regex' => 'Enter the hidden amount in whole numbers.',
            'entries.*.overcharge_amount.regex' => 'Enter the overcharge amount in whole numbers.',
            'entries.*.aft_remarks.max' => 'AFT remarks must not exceed 5,000 characters.',
            'entries.*.remarks.prohibited' => 'Remarks are completed by CMC Staff during review.',
            'entries.*.cumulative_negative_points.prohibited' => 'Cumulative negative points are completed by CMC Staff during review.',
            'entries.*.penalty_amount.prohibited' => 'Penalty amounts are completed by CMC Staff during review.',
        ];
    }
}
