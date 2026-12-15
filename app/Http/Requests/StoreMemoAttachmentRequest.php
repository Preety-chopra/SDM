<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMemoAttachmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('uploadAttachments', $this->route('sdm_memo'));
    }

    public function rules(): array
    {
        return [
            'attachments' => ['required', 'array', 'min:1', 'max:5'],
            'attachments.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'attachments.required' => 'Select at least one supporting document.',
            'attachments.max' => 'A memo can contain no more than five attachments.',
            'attachments.*.max' => 'Each attachment must be 10 MB or smaller.',
        ];
    }
}
