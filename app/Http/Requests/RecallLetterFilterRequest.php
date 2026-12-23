<?php

namespace App\Http\Requests;

use App\Enums\UserPermission;
use App\Models\Contractor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecallLetterFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can($this->routeIs('recall-letters.index')
            ? UserPermission::ViewRecallLetters->value
            : UserPermission::ManageRecallLetters->value);
    }

    public function rules(): array
    {
        return [
            ...$this->dateRules(),
            'contractor_id' => ['nullable', 'integer', Rule::exists(Contractor::class, 'id')],
        ];
    }

    protected function dateRules(): array
    {
        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::when($this->filled('date_from'), ['after_or_equal:date_from']),
            ],
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->isMethod('get') ? route('recall-letters.index') : parent::getRedirectUrl();
    }
}
