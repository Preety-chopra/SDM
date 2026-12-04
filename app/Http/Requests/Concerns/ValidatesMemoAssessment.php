<?php

namespace App\Http\Requests\Concerns;

use App\Enums\StaffAction;
use Illuminate\Validation\Rule;

trait ValidatesMemoAssessment
{
    private function assessmentRules(bool $requiresItems, bool $requiresCmcFields): array
    {
        return [
            'items' => [Rule::requiredIf($requiresItems), 'nullable', 'array', 'min:1'],
            'items.*.contract_penalty_clause_id' => ['required', 'integer', 'distinct', 'exists:contract_penalty_clauses,id'],
            'items.*.proposed_amount' => ['required', 'numeric', 'min:0', 'multiple_of:1'],
            'items.*.justification' => ['nullable', 'string', 'max:5000'],
            'items.*.calculation_inputs' => ['nullable', 'array'],
            'items.*.calculation_inputs.days' => ['nullable', 'integer', 'min:0'],
            'items.*.calculation_inputs.workers' => ['nullable', 'integer', 'min:0'],
            'items.*.calculation_inputs.additional_cost' => ['nullable', 'numeric', 'min:0', 'multiple_of:1'],
            'proposed_total' => [Rule::requiredIf($requiresCmcFields), 'nullable', 'numeric', 'min:0', 'multiple_of:1'],
            'negative_points' => [Rule::requiredIf($requiresCmcFields), 'nullable', 'integer', 'min:0'],
            'staff_action' => [Rule::requiredIf($requiresCmcFields), 'nullable', Rule::in([...array_column(StaffAction::cases(), 'value'), 'final_warning'])],
            'bill_month' => ['nullable', 'date_format:Y-m'],
            'monthly_bill_value' => ['nullable', 'numeric', 'gt:0'],
            'assessment_pdf' => [
                Rule::prohibitedIf(! $requiresCmcFields),
                'nullable',
                'file',
                'mimes:pdf',
                'mimetypes:application/pdf',
                'max:10240',
            ],
        ];
    }

    private function assessmentMessages(): array
    {
        return [
            'items.*.proposed_amount.multiple_of' => 'Enter the proposed amount in whole rupees.',
            'items.*.calculation_inputs.additional_cost.multiple_of' => 'Enter the loss or damage cost in whole rupees.',
            'proposed_total.multiple_of' => 'Enter the total proposed amount in whole rupees.',
        ];
    }
}
