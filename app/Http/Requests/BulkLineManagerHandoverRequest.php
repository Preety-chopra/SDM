<?php

namespace App\Http\Requests;

use App\Models\ServiceDeficiencyMemo;
use Illuminate\Foundation\Http\FormRequest;

class BulkLineManagerHandoverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('bulkHandoverLineManager', ServiceDeficiencyMemo::class);
    }

    public function rules(): array
    {
        return [
            'memo_ids' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'memo_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'line_manager_employee_number' => ['required', 'string', 'max:100'],
        ];
    }

    /** @return list<int> */
    public function memoIds(): array
    {
        return array_map(intval(...), $this->validated('memo_ids'));
    }
}
