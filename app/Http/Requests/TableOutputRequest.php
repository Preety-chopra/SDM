<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TableOutputRequest extends FormRequest
{
    public function authorize(): bool
    {
        // This formats the caller's displayed text; it never retrieves records.
        return $this->user() !== null && $this->user()->is_enabled;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('payload'))) {
            $payload = json_decode($this->input('payload'), true);
            if (is_array($payload)) {
                $this->merge(collect($payload)->only(['title', 'columns', 'rows'])->all());
            }
        }
    }

    public function rules(): array
    {
        $columns = $this->input('columns');

        return [
            'format' => ['required', 'in:excel,print'],
            'title' => ['required', 'string', 'max:150'],
            'columns' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'columns.*' => ['required', 'string', 'max:300'],
            'rows' => ['present', 'array', 'list', 'max:500'],
            'rows.*' => ['array', 'list', 'size:'.(is_array($columns) ? count($columns) : 0)],
            'rows.*.*' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function messages(): array
    {
        return [
            'columns.required' => 'Select at least one column.',
            'rows.max' => 'A table output can contain up to 500 displayed rows.',
            'rows.*.size' => 'Each row must match the selected columns.',
        ];
    }
}
