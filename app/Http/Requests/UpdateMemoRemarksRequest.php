<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMemoRemarksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('updateRemarks', $this->route('sdm_memo'));
    }

    public function rules(): array
    {
        return [
            'sm_remarks' => ['present', 'nullable', 'string', 'max:5000'],
        ];
    }

    public function attributes(): array
    {
        return ['sm_remarks' => 'SM remarks'];
    }
}
