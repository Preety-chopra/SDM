<?php

namespace App\Http\Requests;

class EmployeeHistorySuggestionRequest extends EmployeeHistoryRequest
{
    public function rules(): array
    {
        return [
            'contractor_id' => ['nullable', 'integer', 'exists:contractors,id'],
            'term' => ['required', 'string', 'max:100'],
        ];
    }
}
