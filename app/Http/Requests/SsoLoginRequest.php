<?php

namespace App\Http\Requests;

use App\Http\Middleware\SsoResponseHeaders;
use App\Services\AuditService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class SsoLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['token' => ['required', 'string', 'max:10000']];
    }

    protected function failedValidation(Validator $validator): never
    {
        // FormRequest's failure hook is not invoked through container method injection.
        $this->container->make(AuditService::class)->record(null, null, 'sso.failed', after: ['reason' => 'invalid_request']);

        throw new HttpResponseException(response('SSO authentication failed.', 401, SsoResponseHeaders::HEADERS));
    }
}
