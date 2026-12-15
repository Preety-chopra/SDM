<?php

namespace App\Http\Requests;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\StationManagerDashboardStatus;
use App\Enums\UserRole;
use App\Services\CmcSdmMovementLogService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DashboardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $statusRule = match (true) {
            $this->user()?->hasRole(UserRole::AssistantManager->value) => Rule::in(array_column(MemoStatus::lineManagerFilterCases(), 'value')),
            $this->isStationController() => Rule::in([
                MemoStatus::Draft->value,
                MemoStatus::AwaitingStationManager->value,
                MemoStatus::LineReview->value,
            ]),
            default => Rule::enum($this->user()?->hasRole(UserRole::StationManager->value)
                ? StationManagerDashboardStatus::class
                : MemoStatus::class),
        };

        return [
            ...self::summaryFilterRules(),
            'serial_number' => ['nullable', 'string', 'max:100'],
            'log_sort' => ['sometimes', Rule::in(array_keys(CmcSdmMovementLogService::COLUMNS))],
            'log_direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'service_type' => ['nullable', Rule::enum(SdmType::class)],
            'status' => ['nullable', $statusRule],
            'aging' => ['nullable', Rule::in(['0_2', '3_7', '8_15', 'over_15'])],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_array($types = $this->input('summary_types'))) {
            $this->merge(['summary_types' => array_values(array_filter(
                $types, fn (mixed $type): bool => $type !== null && $type !== '',
            ))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public static function summaryFilterRules(): array
    {
        return [
            'summary_months' => ['sometimes', 'array', 'min:1'],
            'summary_months.*' => ['bail', 'required', 'string', 'date_format:Y-m', 'regex:/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/'],
            'summary_types' => ['sometimes', 'array', 'min:1'],
            'summary_types.*' => ['bail', 'required', 'string', Rule::enum(SdmType::class)],
        ];
    }

    public function messages(): array
    {
        return ['summary_types.min' => 'Select at least one SDM type.'];
    }

    /** @return list<SdmType> */
    public function summaryTypes(): array
    {
        return collect($this->validated('summary_types', array_column(SdmType::cases(), 'value')))
            ->unique()->map(fn (string $type): SdmType => SdmType::from($type))->values()->all();
    }

    /** @return list<string> */
    public function summaryMonths(): array
    {
        return collect($this->validated('summary_months', [CarbonImmutable::now()->format('Y-m')]))
            ->unique()->sort()->values()->all();
    }

    public function dateFrom(): CarbonImmutable
    {
        $value = $this->validated('date_from');

        return filled($value)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $value)
            : $this->defaultDateFrom();
    }

    public function dateTo(): CarbonImmutable
    {
        $value = $this->validated('date_to');

        return filled($value)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $value)->endOfDay()
            : $this->defaultDateTo();
    }

    public function serviceType(): ?SdmType
    {
        return SdmType::tryFrom($this->string('service_type')->toString());
    }

    public function status(): ?MemoStatus
    {
        return MemoStatus::tryFrom($this->string('status')->toString());
    }

    public function stationManagerStatus(): ?StationManagerDashboardStatus
    {
        return StationManagerDashboardStatus::tryFrom($this->string('status')->toString());
    }

    public function aging(): ?string
    {
        $aging = $this->string('aging')->toString();

        return $aging !== '' ? $aging : null;
    }

    private function isStationController(): bool
    {
        return $this->user()?->getRoleNames()->contains(
            fn (string $role): bool => in_array($role, [UserRole::Station->value, 'station_controller'], true),
        ) ?? false;
    }

    private function defaultDateFrom(): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        if (! $this->usesHalfMonthlyReportingWindow() || $now->day <= 15) {
            return $now->startOfMonth();
        }

        return $now->startOfMonth()->addDays(15);
    }

    private function defaultDateTo(): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        if (! $this->usesHalfMonthlyReportingWindow() || $now->day > 15) {
            return $now->endOfMonth();
        }

        return $now->startOfMonth()->addDays(14)->endOfDay();
    }

    private function usesHalfMonthlyReportingWindow(): bool
    {
        return $this->user()?->hasAnyRole([
            UserRole::StationManager->value,
            UserRole::AssistantManager->value,
        ]) ?? false;
    }
}
