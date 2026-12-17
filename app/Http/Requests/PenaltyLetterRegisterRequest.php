<?php

namespace App\Http\Requests;

use App\Models\ServiceDeficiencyMemo;
use App\Support\PenaltyLetterRegister;
use App\Support\TablePagination;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PenaltyLetterRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewPenaltyLetterRegister', ServiceDeficiencyMemo::class);
    }

    public function rules(): array
    {
        $keys = array_keys(PenaltyLetterRegister::COLUMNS);

        return [
            'tab' => ['sometimes', 'in:pending,processed'],
            'contractor_id' => ['nullable', 'integer', 'min:1', 'exists:contractors,id'],
            'direction' => ['sometimes', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000000'],
            'per_page' => ['sometimes', 'integer', Rule::in(TablePagination::OPTIONS)],
            'filters' => ['sometimes', Rule::array($keys)],
            'filters.*' => ['nullable', 'string', 'max:200'],
            'filters.sequence' => ['nullable', 'integer', 'min:1'],
            'filters.penalty' => ['nullable', 'numeric', 'min:0'],
            'columns' => [
                Rule::requiredIf($this->has('choose_columns') && ! $this->routeIs('penalty-letters.index')),
                'array', 'list', 'min:1', 'max:'.count($keys),
            ],
            'columns.*' => ['required', 'string', 'distinct', Rule::in($keys)],
        ];
    }

    public function messages(): array
    {
        return [
            'columns.required' => 'Select at least one column to print or download.',
            'columns.min' => 'Select at least one column to print or download.',
            'filters.sequence.integer' => 'Enter a whole number for S.No.',
            'filters.penalty.numeric' => 'Enter a penalty amount in rupees.',
        ];
    }

    public function criteria(): array
    {
        return [
            'tab' => $this->validated('tab', 'pending'),
            'direction' => $this->validated('direction', 'desc'),
            'contractor_id' => $this->integer('contractor_id') ?: null,
            'page' => $this->integer('page', 1),
            'per_page' => $this->integer('per_page', 10),
            'filters' => array_filter($this->validated('filters', []), filled(...)),
            'columns' => $this->validated('columns', $this->has('choose_columns') ? [] : array_keys(PenaltyLetterRegister::COLUMNS)),
        ];
    }
}
