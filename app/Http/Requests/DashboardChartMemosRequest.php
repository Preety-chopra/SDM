<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Support\AssessmentColumnFilters;

class DashboardChartMemosRequest extends DashboardRequest
{
    public function rules(): array
    {
        return [...parent::rules(), ...AssessmentColumnFilters::rules()];
    }

    public function authorize(): bool
    {
        $user = $this->user();

        return $user?->getRoleNames()->contains(
            fn (string $role): bool => in_array($role, [
                UserRole::Station->value,
                'station_controller',
                UserRole::ManagerOperations->value,
                UserRole::CmcTeamLead->value,
                UserRole::CmcStaff->value,
                UserRole::DeputyGeneralManager->value,
            ], true),
        ) ?? false;
    }
}
