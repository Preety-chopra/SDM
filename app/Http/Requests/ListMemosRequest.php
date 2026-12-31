<?php

namespace App\Http\Requests;

use App\Enums\AmCmcMemoCategory;
use App\Enums\AmCmcReceivedSdmTab;
use App\Enums\CmcTeamLeadMemoCategory;
use App\Enums\CmcVerificationSdmTab;
use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\StationControllerMemoStatus;
use App\Enums\StationManagerMemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Models\Line;
use App\Models\LineSection;
use App\Support\AssessmentColumnFilters;
use App\Support\CmcSdmTableRow;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMemosRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $statusEnum = match (true) {
            $this->user()?->isStationController() && ! in_array($this->input('category'), ['pending_action', 'urgent_pending_action'], true) => StationControllerMemoStatus::class,
            $this->isStationManager() => StationManagerMemoStatus::class,
            default => MemoStatus::class,
        };

        return [
            ...AssessmentColumnFilters::rules(),
            'serial_number' => ['nullable', 'string', 'max:100'],
            'contractor_name' => ['nullable', 'string', 'max:255'],
            'staff_name' => ['nullable', 'string', 'max:255'],
            'employee_number' => ['nullable', 'string', 'max:100'],
            'pending_stage' => ['nullable', Rule::enum(WorkflowStage::class)],
            'category' => ['nullable', Rule::in($this->allowedCategories())],
            'received_tab' => ['nullable', 'prohibited_unless:category,'.AmCmcMemoCategory::ReceivedFromLines->value, Rule::enum(AmCmcReceivedSdmTab::class)],
            'verification_tab' => ['nullable', 'prohibited_unless:category,'.CmcTeamLeadMemoCategory::ProcessedByStaff->value, Rule::enum(CmcVerificationSdmTab::class)],
            'service_type' => ['nullable', Rule::enum(SdmType::class)],
            'deficiency_type' => ['nullable', Rule::enum(DeficiencyType::class)],
            'station_id' => ['nullable', 'integer', Rule::exists('stations', 'id')],
            'line_code' => ['nullable', 'string', 'max:30', function (string $attribute, mixed $value, Closure $fail): void {
                if (! Line::query()->where('code', $value)->exists() && ! LineSection::query()->where('code', $value)->exists()) {
                    $fail('Select a valid line or section.');
                }
            }],
            'incident_date' => ['nullable', 'date_format:Y-m-d'],
            'updated_date' => ['nullable', 'date_format:Y-m-d'],
            'incident_date_from' => ['nullable', 'date_format:Y-m-d'],
            'incident_date_to' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::when($this->filled('incident_date_from'), ['after_or_equal:incident_date_from']),
            ],
            'submitted_date_from' => ['nullable', 'date_format:Y-m-d'],
            'submitted_date_to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('submitted_date_from'), ['after_or_equal:submitted_date_from'])],
            'submitted_to' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', $this->user()?->hasRole(UserRole::AssistantManager->value)
                ? Rule::in(array_column(MemoStatus::lineManagerFilterCases(), 'value'))
                : Rule::enum($statusEnum)],
            'acknowledge_notifications' => ['nullable', 'boolean'],
        ];
    }

    public function shouldAcknowledgeNotifications(): bool
    {
        return $this->boolean('acknowledge_notifications');
    }

    public function pendingStage(): ?WorkflowStage
    {
        return WorkflowStage::tryFrom($this->string('pending_stage')->toString());
    }

    public function category(): ?string
    {
        if ($this->isCmcTeamLeadPendingAssignmentLink()) {
            return CmcTeamLeadMemoCategory::PendingStaffAssignment->value;
        }

        return $this->validated('category');
    }

    public function receivedTab(): ?AmCmcReceivedSdmTab
    {
        if ($this->category() !== AmCmcMemoCategory::ReceivedFromLines->value) {
            return null;
        }

        return $this->enum('received_tab', AmCmcReceivedSdmTab::class) ?? AmCmcReceivedSdmTab::Pending;
    }

    public function verificationTab(): ?CmcVerificationSdmTab
    {
        if ($this->category() !== CmcTeamLeadMemoCategory::ProcessedByStaff->value) {
            return null;
        }

        return $this->enum('verification_tab', CmcVerificationSdmTab::class) ?? CmcVerificationSdmTab::Pending;
    }

    /** @return array<string, int|string> */
    public function filters(): array
    {
        return array_filter(
            $this->safe()->only([
                ...array_keys(CmcSdmTableRow::ASSESSMENT_COLUMNS),
                'serial_number',
                'contractor_name',
                'staff_name',
                'employee_number',
                'service_type',
                'deficiency_type',
                'station_id',
                'line_code',
                'incident_date',
                'updated_date',
                'incident_date_from',
                'incident_date_to',
                'submitted_date_from',
                'submitted_date_to',
                'submitted_to',
                'status',
            ]),
            fn (mixed $value): bool => filled($value),
        );
    }

    private function isStationManager(): bool
    {
        return $this->user()?->hasRole(UserRole::StationManager->value) ?? false;
    }

    private function isCmcTeamLeadPendingAssignmentLink(): bool
    {
        $user = $this->user();

        return $this->query('category') === AmCmcMemoCategory::ReceivedFromLines->value
            && $this->query('received_tab') === AmCmcReceivedSdmTab::Pending->value
            && $user?->hasRole(UserRole::CmcTeamLead->value)
            && ! $user->hasRole(UserRole::ManagerOperations->value);
    }

    /** @return list<string> */
    private function allowedCategories(): array
    {
        $categories = ['pending', 'transferred', 'pending_action', 'urgent_pending_action', 'reverted'];

        if ($this->user()?->hasRole(UserRole::CmcStaff->value)) {
            $categories[] = 'processed';
        }

        if ($this->user()?->hasRole(UserRole::ManagerOperations->value)) {
            $categories = [...$categories, ...array_column(AmCmcMemoCategory::cases(), 'value')];
        }

        if ($this->user()?->hasRole(UserRole::CmcTeamLead->value)) {
            $categories = [...$categories, ...array_column(CmcTeamLeadMemoCategory::cases(), 'value'), AmCmcMemoCategory::ApprovedByDgmCmc->value];

            if ($this->isCmcTeamLeadPendingAssignmentLink()) {
                $categories[] = AmCmcMemoCategory::ReceivedFromLines->value;
            }
        }

        return $categories;
    }
}
