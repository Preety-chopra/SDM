<?php

namespace App\Http\Requests;

use App\Enums\UserRole;

class CmcSdmSummaryRequest extends DashboardRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAnyRole(UserRole::cmcRoles()) ?? false;
    }

    public function rules(): array
    {
        return self::summaryFilterRules();
    }
}
