<?php

namespace App\Http\Requests;

use App\Models\ServiceDeficiencyMemo;
use App\Support\AssessmentColumnFilters;
use Illuminate\Foundation\Http\FormRequest;

class EmployeeHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewEmployeeHistory', ServiceDeficiencyMemo::class);
    }

    public function rules(): array
    {
        $identity = $this->routeIs('employee-history.download', 'employee-history.print') ? 'required' : 'nullable';
        $searching = $this->hasAny(['contractor_id', 'employee_number']) && ! $this->routeIs('sdm-memos.employee-history');

        return [
            ...AssessmentColumnFilters::rules(),
            'serial_number' => ['nullable', 'string', 'max:100'],
            'contractor_id' => [$identity, ...($searching ? ['required_without:employee_number'] : []), 'integer', 'exists:contractors,id'],
            'employee_number' => [$identity, ...($searching ? ['required_without:contractor_id'] : []), 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'memos_page' => ['nullable', 'integer', 'min:1'],
            'historical_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'contractor_id.required_without' => 'Select a contractor or enter an employee number.',
            'employee_number.required_without' => 'Select a contractor or enter an employee number.',
        ];
    }
}
