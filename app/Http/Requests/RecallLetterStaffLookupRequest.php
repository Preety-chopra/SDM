<?php

namespace App\Http\Requests;

class RecallLetterStaffLookupRequest extends RecallLetterFilterRequest
{
    public function rules(): array
    {
        return [
            ...$this->dateRules(),
            'memo_id' => ['required', 'integer', 'min:1'],
            'staff_identifier' => ['required', 'string', 'max:100'],
        ];
    }
}
