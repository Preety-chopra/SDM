<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Http\Requests\Concerns\ValidatesAdditionalMemoDeficiencies;
use App\Http\Requests\Concerns\ValidatesMemoAssessment;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Services\MemoTimelineService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreMemoWorkflowActionRequest extends FormRequest
{
    use ValidatesAdditionalMemoDeficiencies;
    use ValidatesMemoAssessment;

    public function authorize(): bool
    {
        $memo = $this->route('sdm_memo');
        if ($this->input('action') === 'return' && $memo->workflow_version >= 2
            && $memo->currentWorkflowStep?->role === UserRole::CmcTeamLead->value) {
            return $this->user()->can('returnFromCmc', $memo);
        }

        $ability = match ($this->input('action')) {
            'return_to_line' => 'returnToLineManager',
            'return_to_cmc_manager' => 'returnToCmcManager',
            'return_to_cmc_sm' => 'returnToCmcTeamLead',
            default => 'act',
        };

        return $this->user()->can($ability, $this->route('sdm_memo'));
    }

    public function rules(): array
    {
        /** @var ServiceDeficiencyMemo $memo */
        $memo = $this->route('sdm_memo');
        if ($memo->workflow_version >= 2) {
            return $this->versionTwoRules($memo);
        }

        $action = $this->string('action')->toString();
        $stage = $memo->current_stage;
        $requiresRemarks = in_array($action, ['return', 'return_to_line', 'cancel', 'cancel_after_counselling'], true)
            || ($stage === WorkflowStage::StationManager && $action === 'request_cancellation');
        $allowedActions = match ($stage) {
            WorkflowStage::StationManager => ['forward', 'request_cancellation'],
            WorkflowStage::LineManager => ['forward', 'return', 'cancel', 'cancel_after_counselling'],
            WorkflowStage::OperationsManager => ['forward', 'approve', 'cancel', 'request_cancellation', 'return_to_line'],
            default => ['forward', 'approve', 'cancel', 'request_cancellation'],
        };

        return [
            'action' => ['required', Rule::in($allowedActions)],
            'forward_to_employee_number' => [
                Rule::requiredIf($stage === WorkflowStage::StationManager && in_array($action, ['forward', 'request_cancellation'], true)),
                'nullable',
                'string',
                'max:100',
            ],
            'remarks' => [Rule::requiredIf($requiresRemarks), 'nullable', 'string', 'max:5000'],
            ...$this->attachmentSharingRules($memo),
            'evidence' => ['nullable', 'array', 'max:10'],
            'evidence.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ];
    }

    private function versionTwoRules(ServiceDeficiencyMemo $memo): array
    {
        $action = $this->string('action')->toString();
        $stage = $memo->currentWorkflowStep?->stage;
        if (($action === 'return' && $this->user()->can('returnFromCmc', $memo))
            || ($action === 'return_to_cmc_manager' && $this->user()->can('returnToCmcManager', $memo))
            || ($action === 'return_to_line' && $this->user()->can('returnToLineManager', $memo))) {
            return [
                'action' => ['required', Rule::in(['return', 'return_to_line', 'return_to_cmc_manager'])],
                'remarks' => ['required', 'string', 'max:5000'],
                ...$this->attachmentSharingRules($memo),
            ];
        }
        if ($stage === WorkflowStepType::CmcAssignment) {
            return [
                'action' => ['required', Rule::in($memo->isAftInspection() ? ['assign'] : ['assign', 'verify'])],
                'cmc_staff_id' => [
                    Rule::requiredIf($action === 'assign'),
                    'nullable',
                    'integer',
                    Rule::exists(User::class, 'id')->where('is_enabled', true),
                ],
            ];
        }

        $isCmcInitiationReview = $stage === WorkflowStepType::CmcVerification && $memo->isCmcStaffInitiated();
        $requiresAssessment = (in_array($stage, [WorkflowStepType::LineReview, WorkflowStepType::CmcAssessment], true) || $isCmcInitiationReview)
            && $action === 'forward';
        $requiresCmcAssessment = ($stage === WorkflowStepType::CmcAssessment || $isCmcInitiationReview) && $action === 'forward';
        $requiresRemarks = in_array($action, ['return', 'return_to_line', 'return_to_cmc_sm', 'cancel', 'cancel_after_counselling'], true)
            || ($stage === WorkflowStepType::StationManager && $action === 'request_cancellation');
        $allowedActions = match ($stage) {
            WorkflowStepType::DgmAftReview, WorkflowStepType::DgmCmcToReview => ['forward'],
            WorkflowStepType::StationManager => ['forward', 'request_cancellation'],
            WorkflowStepType::LineReview => ['forward', 'return', 'cancel', 'cancel_after_counselling'],
            WorkflowStepType::AmCmcToScrutiny => ['forward', 'return_to_line'],
            WorkflowStepType::CmcAssessment => ['forward', 'return_to_cmc_sm'],
            WorkflowStepType::AmCmcToDgm => ['forward', 'return', 'return_to_line'],
            default => ['forward', 'approve', 'return', 'cancel', 'request_cancellation'],
        };

        return [
            'action' => ['required', Rule::in($allowedActions)],
            'forward_to_employee_number' => [
                Rule::requiredIf($stage === WorkflowStepType::StationManager && in_array($action, ['forward', 'request_cancellation'], true)),
                'nullable',
                'string',
                'max:100',
            ],
            'remarks' => [Rule::requiredIf($requiresRemarks), 'nullable', 'string', 'max:5000'],
            ...$this->assessmentRules($requiresAssessment, $requiresCmcAssessment),
            ...$this->additionalDeficiencyRules($memo, $requiresAssessment && $memo->created_by !== $this->user()->id),
            'cap_acknowledged' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return $this->assessmentMessages();
    }

    private function attachmentSharingRules(ServiceDeficiencyMemo $memo): array
    {
        if ($this->input('action') !== 'return_to_line') {
            return ['include_cmc_attachments' => ['prohibited']];
        }

        return ['include_cmc_attachments' => [
            Rule::requiredIf(app(MemoTimelineService::class)->hasCmcAttachments($memo)),
            'nullable', 'boolean',
        ]];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->validateAdditionalDeficiencyDetails($validator);
                if (! $this->filled('cmc_staff_id')) {
                    if ($this->filled('forward_to_employee_number')) {
                        $lineManager = User::query()
                            ->role(UserRole::AssistantManager->value)
                            ->where('employee_number', $this->string('forward_to_employee_number')->toString())
                            ->where('is_enabled', true)
                            ->exists();
                        if (! $lineManager) {
                            $validator->errors()->add('forward_to_employee_number', 'Enter the employee number of an enabled AM/Line user.');
                        }
                    }

                    return;
                }

                $cmcStaff = User::query()->find($this->integer('cmc_staff_id'));
                if ($cmcStaff && ! $cmcStaff->hasRole(UserRole::CmcStaff->value)) {
                    $validator->errors()->add('cmc_staff_id', 'Select an enabled CMC Staff user.');
                }
            },
        ];
    }
}
