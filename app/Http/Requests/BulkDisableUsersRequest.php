<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkDisableUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('changeAnyStatus', User::class);
    }

    public function rules(): array
    {
        return [
            'scope' => ['required', Rule::in(['selected', 'all'])],
            'user_ids' => ['exclude_unless:scope,selected', 'required', 'array', 'list', 'min:1'],
            'user_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['enabled', 'disabled'])],
        ];
    }
}
