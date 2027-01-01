<?php

namespace App\Http\Controllers;

use App\Enums\AmCmcMemoCategory;
use App\Enums\AmCmcReceivedSdmTab;
use App\Enums\CmcTeamLeadMemoCategory;
use App\Enums\CmcVerificationSdmTab;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\StationControllerMemoStatus;
use App\Enums\StationManagerMemoStatus;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Http\Requests\BulkLineManagerHandoverRequest;
use App\Http\Requests\BulkVerifyMemosRequest;
use App\Http\Requests\ListMemosRequest;
use App\Http\Requests\StoreAndSubmitMemoRequest;
use App\Http\Requests\StoreMemoRequest;
use App\Http\Requests\SubmitMemoRequest;
use App\Http\Requests\UpdateMemoLineManagerRequest;
use App\Http\Requests\UpdateMemoRemarksRequest;
use App\Http\Requests\UpdateMemoRequest;
use App\Http\Requests\UpdateMemoStationManagerRequest;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Services\EmployeeHistoryService;
use App\Services\LineTopologyService;
use App\Services\MasterDataService;
use App\Services\MemoAssessmentService;
use App\Services\MemoTimelineService;
use App\Services\OpsStationMappingService;
use App\Services\ServiceContractService;
use App\Services\ServiceDeficiencyMemoService;
use App\Services\UserService;
use App\Support\DeficiencyCatalog;
use App\Support\LineCode;
use App\Support\StationOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ServiceDeficiencyMemoController extends Controller
{
    public function __construct(
        private ServiceDeficiencyMemoService $memos,
        private MasterDataService $masterData,
        private UserService $users,
        private MemoAssessmentService $assessments,
        private MemoTimelineService $timeline,
        private ServiceContractService $contracts,
        private LineTopologyService $lineTopology,
        private OpsStationMappingService $stationMappings,
    ) {}

    public function index(ListMemosRequest $request): View
    {
        Gate::authorize('viewAny', ServiceDeficiencyMemo::class);

        if ($request->shouldAcknowledgeNotifications()) {
            $request->session()->put('memo_notifications_acknowledged_by', $request->user()->id);
        }

        $category = $request->category();
        $filters = $request->filters();
        $deficiencyOptions = DeficiencyCatalog::filterOptions(
            isset($filters['service_type']) ? SdmType::from($filters['service_type']) : null,
        );

        if ($request->user()->isStationController() && ! in_array($category, ['pending_action', 'urgent_pending_action'], true)) {
            return view('sdm-memos.station-controller.index', [
                'memos' => $this->memos->paginateSubmittedBy($request->user(), $filters, $category),
                'category' => $category,
                'filters' => $filters,
                'deficiencyOptions' => $deficiencyOptions,
                'sdmTypes' => SdmType::cases(),
                'statuses' => StationControllerMemoStatus::cases(),
                'stations' => $this->masterData->stations(),
                'lines' => $this->lineTopology->filterOptions($this->masterData->lines(true)),
            ]);
        }

        $pendingStage = $request->pendingStage();
        $isStationManager = $request->user()->hasRole(UserRole::StationManager->value);
        $isLineManager = $request->user()->hasRole(UserRole::AssistantManager->value);
        $isAmCmc = $request->user()->hasRole(UserRole::ManagerOperations->value);
        $isCmcTeamLead = $request->user()->hasRole(UserRole::CmcTeamLead->value);
        $isCmcStaff = $request->user()->hasRole(UserRole::CmcStaff->value);
        $usesHeaderFilterTable = $request->user()->hasAnyRole([
            UserRole::Aft->value,
            UserRole::DgmAft->value,
            UserRole::StationManager->value,
            UserRole::AssistantManager->value,
            UserRole::ManagerOperations->value,
            UserRole::CmcTeamLead->value,
            UserRole::CmcStaff->value,
            UserRole::DeputyGeneralManager->value,
        ]);
        $isDownstreamWorkflowUser = $request->user()->hasAnyRole([
            UserRole::DgmAft->value,
            UserRole::ManagerOperations->value,
            UserRole::CmcTeamLead->value,
            UserRole::CmcStaff->value,
            UserRole::DeputyGeneralManager->value,
        ]);
        $statuses = match (true) {
            $isStationManager => StationManagerMemoStatus::cases(),
            $isLineManager => MemoStatus::lineManagerFilterCases(),
            $isDownstreamWorkflowUser => collect(MemoStatus::cases())
                ->reject(fn (MemoStatus $status): bool => $status === MemoStatus::Draft)
                ->values()
                ->all(),
            default => MemoStatus::cases(),
        };
        $memoCategoryTabs = [['category' => null, 'label' => 'All SDMs']];

        if (! $isAmCmc && ! $isCmcTeamLead) {
            $memoCategoryTabs[] = [
                'category' => in_array($category, ['pending_action', 'urgent_pending_action'], true) ? 'pending_action' : 'pending',
                'label' => 'Pending SDMs',
            ];
        }

        if ($isCmcStaff) {
            $memoCategoryTabs[] = ['category' => 'processed', 'label' => 'Processed SDMs'];
        }

        if (! $isDownstreamWorkflowUser) {
            $memoCategoryTabs[] = ['category' => 'transferred', 'label' => 'Transferred SDMs'];
        }

        if ($isCmcTeamLead) {
            foreach (CmcTeamLeadMemoCategory::cases() as $teamLeadCategory) {
                $memoCategoryTabs[] = ['category' => $teamLeadCategory->value, 'label' => $teamLeadCategory->label()];
            }
        }

        if ($isAmCmc) {
            foreach (AmCmcMemoCategory::cases() as $amCmcCategory) {
                $memoCategoryTabs[] = ['category' => $amCmcCategory->value, 'label' => $amCmcCategory->label()];
            }
        } elseif ($isCmcTeamLead) {
            $approvalCategory = AmCmcMemoCategory::ApprovedByDgmCmc;
            $memoCategoryTabs[] = ['category' => $approvalCategory->value, 'label' => $approvalCategory->label()];
        }

        if (! $request->user()->can(UserPermission::ActOnRoutedMemos->value)) {
            $memoCategoryTabs = [$memoCategoryTabs[0]];
        }

        if (! $request->user()->hasRole(UserRole::DeputyGeneralManager->value)) {
            $memoCategoryTabs[] = ['category' => 'reverted', 'label' => 'Reverted SDMs'];
        }

        $cmcStaffAssignmentTab = $category === CmcTeamLeadMemoCategory::PendingStaffAssignment->value;
        $showSdmTypeTabs = $cmcStaffAssignmentTab || $category === CmcTeamLeadMemoCategory::AssignedToStaff->value;
        $verificationTab = $request->verificationTab();
        $receivedTab = $request->receivedTab();
        $memos = $this->memos->paginateFor($request->user(), $filters, $pendingStage, $category, $receivedTab, $verificationTab);
        $cmcReturnAttachments = $isAmCmc
            ? $memos->getCollection()->mapWithKeys(fn (ServiceDeficiencyMemo $memo): array => [
                $memo->id => $this->timeline->hasCmcAttachments($memo),
            ])
            : collect();
        $sentTransfers = $category === 'transferred'
            ? $this->memos->transferredMemoDetails($memos->getCollection(), $request->user())
            : collect();
        $lineManagerHandoverActions = $category !== 'transferred' && $request->user()->can('bulkHandoverLineManager', ServiceDeficiencyMemo::class)
            ? $memos->getCollection()->mapWithKeys(fn (ServiceDeficiencyMemo $memo): array => [
                (string) $memo->id => $request->user()->can('handoverLineManager', $memo) ? ['handover'] : [],
            ])
            : collect();
        $bulkLineManagerHandover = $lineManagerHandoverActions->contains(['handover']);
        $canBulkAmCmcAction = $isAmCmc && $request->user()->can('bulkAmCmcAction', ServiceDeficiencyMemo::class);
        $bulkForwardLineReceipts = $receivedTab === AmCmcReceivedSdmTab::Pending && $canBulkAmCmcAction;
        $bulkAmCmcReview = $category === AmCmcMemoCategory::ProcessedByCmc->value && $canBulkAmCmcAction;
        $lineReceiptDestinations = $bulkForwardLineReceipts
            ? $memos->getCollection()
                ->filter(fn (ServiceDeficiencyMemo $memo): bool => $memo->workflow_version >= 2
                    && $memo->currentWorkflowStep?->assigned_to === $request->user()->id)
                ->mapWithKeys(fn (ServiceDeficiencyMemo $memo): array => [(string) $memo->id => WorkflowStepType::AmCmcToScrutiny->value])
            : collect();
        $bulkCmcSmActions = ($cmcStaffAssignmentTab || $verificationTab === CmcVerificationSdmTab::Pending)
            && $request->user()->can('bulkCmcAction', ServiceDeficiencyMemo::class);
        $bulkCmcStaffVerification = in_array($category, BulkVerifyMemosRequest::PENDING_CATEGORIES, true)
            && $request->user()->can('bulkVerify', ServiceDeficiencyMemo::class);
        $bulkCmcActionsEnabled = $bulkCmcSmActions || $bulkAmCmcReview || $bulkCmcStaffVerification;
        $bulkCmcActions = $bulkCmcActionsEnabled
            ? $memos->getCollection()->mapWithKeys(function (ServiceDeficiencyMemo $memo) use ($request, $bulkAmCmcReview, $bulkCmcStaffVerification): array {
                $step = $memo->currentWorkflowStep;
                $actions = match (true) {
                    $step?->assigned_to !== $request->user()->id || $step?->decision !== 'pending' => [],
                    $bulkCmcStaffVerification => $memo->workflow_version >= 2
                        && $step->stage === WorkflowStepType::CmcAssessment
                        && $step->role === UserRole::CmcStaff->value ? ['verify'] : [],
                    $bulkAmCmcReview => ['forward', 'return'],
                    $step->stage === WorkflowStepType::CmcAssignment => ['assign'],
                    $step->stage === WorkflowStepType::CmcVerification => ['forward', 'return'],
                    default => [],
                };

                return [(string) $memo->id => $actions];
            })
            : collect();
        $showActionColumn = ! $isStationManager
            && ! $isLineManager
            && ! ($isCmcTeamLead && ($category === null || $showSdmTypeTabs || $verificationTab !== null))
            && $memos->getCollection()->contains(
                fn (ServiceDeficiencyMemo $memo): bool => $this->hasVisibleTableAction(
                    $request->user(),
                    $memo,
                    $isCmcTeamLead,
                ),
            );

        return view('sdm-memos.index', [
            'memos' => $memos,
            'cmcReturnAttachments' => $cmcReturnAttachments,
            'pendingStage' => $pendingStage,
            'category' => $category,
            'filters' => $filters,
            'stationManagerStatusView' => $isStationManager,
            'lineManagerStatusView' => $isLineManager,
            'sentTransfers' => $sentTransfers,
            'cmcTeamLeadTable' => $isCmcTeamLead,
            'cmcSdmTable' => $request->user()->hasAnyRole(UserRole::cmcRoles()),
            'assessmentFilterOptions' => $request->user()->hasAnyRole(UserRole::cmcRoles())
                ? $this->memos->assessmentFilterOptionsFor($request->user(), $filters, $pendingStage, $category, $receivedTab, $verificationTab)
                : [],
            'operatorFilterOptions' => $request->user()->hasAnyRole(UserRole::cmcRoles())
                ? $this->memos->operatorFilterOptionsFor($request->user(), $filters, $pendingStage, $category, $receivedTab, $verificationTab)
                : [],
            'headerFilterTable' => $usesHeaderFilterTable,
            'sdmTypes' => SdmType::cases(),
            'deficiencyOptions' => $deficiencyOptions,
            'statuses' => $statuses,
            'stations' => $this->masterData->stations(),
            'lines' => $this->lineTopology->filterOptions($this->masterData->lines(true)),
            'bulkCmcActionsEnabled' => $bulkCmcActionsEnabled,
            'bulkLineManagerHandover' => $bulkLineManagerHandover,
            'lineManagerHandoverActions' => $lineManagerHandoverActions,
            'lineManagerHandoverCandidates' => $bulkLineManagerHandover
                ? $this->users->enabledForRole(UserRole::AssistantManager)
                    ->filter(fn (User $user): bool => filled($user->employee_number) && $user->id !== $request->user()->id)
                    ->values()
                : collect(),
            'bulkCmcActions' => $bulkCmcActions,
            'bulkCmcStaffVerification' => $bulkCmcStaffVerification,
            'showActionColumn' => $showActionColumn,
            'cmcStaffUsers' => $bulkCmcSmActions && $cmcStaffAssignmentTab
                ? $this->users->enabledForRole(UserRole::CmcStaff)
                : collect(),
            'memoCategoryTabs' => $memoCategoryTabs,
            'cmcStaffAssignmentTab' => $cmcStaffAssignmentTab,
            'showSdmTypeTabs' => $showSdmTypeTabs,
            'verificationTab' => $verificationTab,
            'verificationTabs' => CmcVerificationSdmTab::cases(),
            'receivedTab' => $receivedTab,
            'receivedTabs' => AmCmcReceivedSdmTab::cases(),
            'bulkForwardLineReceipts' => $bulkForwardLineReceipts,
            'bulkAmCmcReview' => $bulkAmCmcReview,
            'lineReceiptDestinations' => $lineReceiptDestinations,
        ]);
    }

    private function hasVisibleTableAction(User $user, ServiceDeficiencyMemo $memo, bool $isCmcTeamLead): bool
    {
        $currentStep = $memo->currentWorkflowStep;

        if ($isCmcTeamLead
            && $currentStep?->assigned_to === $user->id
            && $currentStep->decision === 'pending'
            && in_array($currentStep->stage, [WorkflowStepType::CmcAssignment, WorkflowStepType::CmcVerification], true)) {
            return true;
        }

        if ($user->can('delete', $memo) || $user->can('returnToLineManager', $memo)) {
            return true;
        }

        $isDirectCancellationStage = $memo->workflow_version >= 2
            ? $currentStep?->stage === WorkflowStepType::LineReview
            : $memo->current_stage === WorkflowStage::LineManager;

        return $isDirectCancellationStage && $user->can('act', $memo);
    }

    public function drafts(ListMemosRequest $request): View
    {
        Gate::authorize('viewAny', ServiceDeficiencyMemo::class);
        Gate::authorize('create', ServiceDeficiencyMemo::class);

        $filters = array_filter($request->safe()->only(['updated_date']), filled(...));

        return view('sdm-memos.station-controller.drafts', [
            'memos' => $this->memos->paginateDraftsBy($request->user(), $filters),
            'filters' => $filters,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', ServiceDeficiencyMemo::class);

        return $this->formView($request);
    }

    public function store(StoreMemoRequest $request): RedirectResponse
    {
        $memo = $this->memos->createDraft($request->user(), $request->validated());

        return redirect()->route('sdm-memos.edit', $memo)->with('status', 'Draft saved.');
    }

    public function storeAndSubmit(StoreAndSubmitMemoRequest $request): RedirectResponse
    {
        $this->memos->createSubmitted($request->user(), $request->validated());

        return redirect()->route('sdm-memos.index')->with('status', 'SDM submitted successfully.');
    }

    public function show(Request $request, ServiceDeficiencyMemo $sdmMemo, EmployeeHistoryService $employeeHistory): View
    {
        Gate::authorize('view', $sdmMemo);
        $sdmMemo = $this->memos->recordStationManagerOpen($sdmMemo, $request->user());
        $sdmMemo = $this->memos->recordLineManagerOpen($sdmMemo, $request->user());
        $sdmMemo->load([
            'creator:id,name,employee_number', 'deficiencies.lateReporting', 'publicComplaint.station', 'cashCheck', 'attachments.uploader.roles',
            'approvals.assignee', 'approvals.actor', 'approvals.attachments', 'serviceContract.penaltyClauses',
            'staffAcknowledgement', 'workflowSteps.assignee', 'currentWorkflowStep', 'cmcStaff', 'assessments.items',
            'assessments.proposer:id,name,employee_number',
            'penaltyLetters', 'currentPenaltyLetter', 'objections', 'deduction',
            'cancellationApproval', 'cancellationWorkflowStep', 'handovers',
            'latestRevertedWorkflowStep', 'latestWorkflowHandoffStep', 'latestLineReturnAudit.actor:id,name',
            ...($sdmMemo->workflow_version < 2 ? ['legacyWorkflowReturns.actor:id,name'] : []),
        ]);

        $sdmMemo->setRelation('attachments', $this->timeline->visibleAttachments($sdmMemo, $request->user()));
        $timelineSteps = $this->timeline->visibleSteps($sdmMemo, $request->user());
        $isLineManagerViewer = $request->user()->hasRole(UserRole::AssistantManager->value);
        $isStationViewer = $request->user()->isStationController() || $request->user()->hasRole(UserRole::StationManager);
        if ($isLineManagerViewer) {
            $sdmMemo->setRelation('assessments', $sdmMemo->assessments->where('source_stage', WorkflowStepType::LineReview->value));
        } elseif ($isStationViewer) {
            $sdmMemo->setRelation('assessments', collect());
        }

        $timelineApprovals = $this->timeline->visibleApprovals($sdmMemo, $request->user());
        $legacyTimelineHistory = $sdmMemo->workflow_version < 2
            ? $this->timeline->legacyHistory($sdmMemo, $request->user(), $timelineApprovals)
            : collect();
        $deficiencyLabels = $sdmMemo->deficiencyLabels();

        $memoConfirmationPreview = [
            ['label' => 'Line', 'value' => collect([LineCode::display($sdmMemo->line_code), $sdmMemo->line_name])->filter()->join(' · ') ?: '—'],
            ['label' => 'Station', 'value' => $sdmMemo->station_name ?: '—'],
            ['label' => 'Incident date', 'value' => $sdmMemo->incident_date?->format('d-m-Y') ?? '—'],
            ['label' => 'SDM type', 'value' => $sdmMemo->service_type->label()],
            ['label' => 'Deficiencies', 'value' => $deficiencyLabels->join(', ') ?: '—'],
            ['label' => 'Staff name', 'value' => $sdmMemo->staff_name ?: '—', 'highlight' => true],
            ['label' => 'Staff employee number', 'value' => $sdmMemo->employee_number ?: '—', 'highlight' => true],
        ];
        $nextStep = $sdmMemo->workflow_version >= 2
            ? $sdmMemo->workflowSteps->where('decision', 'pending')
                ->where('sequence', '>', $sdmMemo->currentWorkflowStep?->sequence)->sortBy('sequence')->first()
            : $sdmMemo->approvals->firstWhere('role', $sdmMemo->current_stage?->next());
        $forwardingRecipient = collect([
            $nextStep?->assignee?->name ?? $nextStep?->assigned_name,
            $nextStep?->assignee?->employee_number ?? $nextStep?->assigned_employee_number,
        ])->filter()->join(' · ');

        return view('sdm-memos.show', [
            'memo' => $sdmMemo,
            'hasCmcReturnAttachments' => ! $isStationViewer && ! $isLineManagerViewer
                && $this->timeline->hasCmcAttachments($sdmMemo),
            'sharedCmcApprovalAttachments' => $isLineManagerViewer
                ? $this->timeline->cmcApprovalAttachments($sdmMemo)->whereNotNull('shared_with_line_at')
                : collect(),
            'isStationViewer' => $isStationViewer,
            'deficiencyLabels' => $deficiencyLabels,
            'timelineSteps' => $timelineSteps,
            'isLineManagerViewer' => $isLineManagerViewer,
            'memoStatusLabel' => $sdmMemo->revertedStageLabel($request->user()) ?? match (true) {
                $request->user()->isStationController() => $sdmMemo->stationControllerStatusLabel(),
                $isStationViewer => $sdmMemo->stationManagerStatusLabel(),
                $isLineManagerViewer => $sdmMemo->lineManagerStatusLabel(),
                default => $sdmMemo->cancellationLabel() ?? str($sdmMemo->status->value)->headline(),
            },
            'visibleAssessments' => $isLineManagerViewer
                ? $sdmMemo->assessments->where('source_stage', WorkflowStepType::LineReview->value)
                : $sdmMemo->assessments,
            'caseTimelineEntries' => $this->timeline->withHandovers($sdmMemo, $timelineSteps),
            'timelineApprovals' => $timelineApprovals,
            'legacyTimelineHistory' => $legacyTimelineHistory,
            'legacyTimelineEntries' => $this->timeline->withHandovers($sdmMemo, $legacyTimelineHistory),
            'workflowRemarks' => $this->timeline->workflowRemarks($sdmMemo, $request->user()),
            'memoConfirmationPreview' => $memoConfirmationPreview,
            'forwardingRecipient' => $forwardingRecipient,
            'staffAssessmentTotals' => $employeeHistory->staffAssessmentTotals($sdmMemo, $request->user()),
            'assessmentDeficiencyOptions' => $this->assessments->additionalDeficiencyOptions($sdmMemo),
            'assessmentClauseLabels' => $this->assessments->recordedClauseLabels($sdmMemo),
            'assessmentClauseOptions' => $this->assessments->clauseInputOptions($sdmMemo),
            'assessmentNegativePoints' => $this->assessments->negativePointsPrefill($sdmMemo),
            'showStaffRecallWarning' => $this->memos->showStaffRecallWarning($sdmMemo, $request->user()),
            'proposedStaffAction' => ($sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::CmcAssessment
                || ($sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::CmcVerification && $sdmMemo->isCmcStaffInitiated()))
                ? $this->assessments->proposedStaffAction($sdmMemo)
                : null,
            'showContractAssessment' => ! $request->user()->isStationController()
                && ! $request->user()->hasRole(UserRole::StationManager->value)
                && $sdmMemo->assessments->isNotEmpty(),
            'showCmcStaffDetails' => $request->user()->hasAnyRole([
                UserRole::ManagerOperations->value,
                UserRole::CmcTeamLead->value,
                UserRole::CmcStaff->value,
                UserRole::DeputyGeneralManager->value,
            ]),
            'lineReviewPenaltyPrefillItems' => ($sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::LineReview
                || ($sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::CmcVerification && $sdmMemo->isCmcStaffInitiated()))
                ? $this->assessments->lineReviewPrefill($sdmMemo)
                : collect(),
            'cmcNegativePointsPrefill' => ($sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::CmcAssessment
                || ($sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::CmcVerification && $sdmMemo->isCmcStaffInitiated()))
                ? $this->assessments->negativePointsPrefill($sdmMemo)
                : null,
            'stationManagerCandidates' => $request->user()->can('reassignStationManager', $sdmMemo)
                ? $this->users->enabledForRole(UserRole::StationManager)
                    ->filter(fn (User $user): bool => filled($user->employee_number)
                        && $user->id !== $request->user()->id
                        && $user->id !== ($sdmMemo->workflow_version >= 2
                            ? $sdmMemo->currentWorkflowStep?->assigned_to
                            : $sdmMemo->approvals->firstWhere('role', WorkflowStage::StationManager)?->assigned_to))
                    ->values()
                : collect(),
            'lineManagerCandidates' => ($sdmMemo->current_stage === WorkflowStage::StationManager
                || $sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::StationManager)
                && $request->user()->can('act', $sdmMemo)
                    ? $this->users->enabledForRole(UserRole::AssistantManager)
                        ->filter(fn (User $user): bool => filled($user->employee_number))
                        ->values()
                    : collect(),
            'lineManagerHandoverCandidates' => $request->user()->can('handoverLineManager', $sdmMemo)
                ? $this->users->enabledForRole(UserRole::AssistantManager)
                    ->filter(fn (User $user): bool => filled($user->employee_number) && $user->id !== $request->user()->id)
                    ->values()
                : collect(),
            'cmcTeamLeadCandidates' => $request->user()->can('reassignCmcTeamLead', $sdmMemo)
                ? $this->users->enabledForRole(UserRole::CmcTeamLead)
                    ->reject(fn (User $user): bool => $user->id === $sdmMemo->currentWorkflowStep?->assigned_to)
                    ->values()
                : collect(),
            'cmcStaffUsers' => ($sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::CmcAssignment
                && $request->user()->can('act', $sdmMemo)) || $request->user()->can('assignCmcStaff', $sdmMemo)
                ? $this->users->enabledForRole(UserRole::CmcStaff)
                : collect(),
        ]);
    }

    public function edit(Request $request, ServiceDeficiencyMemo $sdmMemo): View
    {
        Gate::authorize('view', $sdmMemo);
        Gate::authorize('update', $sdmMemo);
        $sdmMemo = $this->memos->recordStationManagerOpen($sdmMemo, $request->user());
        $sdmMemo->load(['deficiencies.lateReporting', 'publicComplaint', 'cashCheck', 'attachments.uploader.roles']);
        $sdmMemo->setRelation('attachments', $this->timeline->visibleAttachments($sdmMemo, $request->user()));

        return $this->formView($request, $sdmMemo);
    }

    public function update(UpdateMemoRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $wasSubmitted = $sdmMemo->submitted_at !== null;
        $this->memos->updateDraft($sdmMemo, $request->user(), $request->validated());

        return redirect()->route('sdm-memos.index')->with('status', $wasSubmitted ? 'SDM updated.' : 'Draft saved.');
    }

    public function updateRemarks(UpdateMemoRemarksRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->memos->updateRemarks($sdmMemo, $request->user(), $request->validated('sm_remarks'));

        return redirect()->route('sdm-memos.show', $sdmMemo)->with('status', 'SM remarks saved.');
    }

    public function markUrgent(Request $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->memos->markUrgent($sdmMemo, $request->user());

        return back()->with('status', 'SDM marked as urgent.');
    }

    public function updateStationManager(UpdateMemoStationManagerRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->memos->reassignStationManager(
            $sdmMemo,
            $request->user(),
            $request->string('station_manager_employee_number')->toString(),
        );

        if ($request->user()->hasRole(UserRole::StationManager->value)) {
            return redirect()->route('sdm-memos.index')->with('status', 'Pending SDM handed over successfully.');
        }

        return redirect()->route('sdm-memos.show', $sdmMemo)->with('status', 'Forwarded Station Manager changed.');
    }

    public function bulkHandoverLineManager(BulkLineManagerHandoverRequest $request): RedirectResponse
    {
        $count = $this->memos->bulkHandoverLineManager(
            $request->user(),
            $request->memoIds(),
            $request->string('line_manager_employee_number')->toString(),
        );

        return redirect()->route('sdm-memos.index', ['category' => 'pending'])
            ->with('status', $count.' '.($count === 1 ? 'SDM' : 'SDMs').' handed over successfully.');
    }

    public function updateLineManager(UpdateMemoLineManagerRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->memos->handoverLineManager(
            $sdmMemo,
            $request->user(),
            $request->string('line_manager_employee_number')->toString(),
        );

        return redirect()->route('sdm-memos.index', ['category' => 'pending'])->with('status', 'Pending SDM handed over successfully.');
    }

    public function submit(SubmitMemoRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->memos->submit($sdmMemo, $request->user(), $request->validated());

        return redirect()->route('sdm-memos.index')->with('status', 'SDM submitted successfully.');
    }

    public function destroy(ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        Gate::authorize('delete', $sdmMemo);
        $this->memos->deleteDraft($sdmMemo);

        if (request()->user()->isStationController()) {
            return redirect()->route('sdm-memos.drafts')->with('status', 'Draft deleted.');
        }

        return redirect()->route('sdm-memos.index')->with('status', 'Draft deleted.');
    }

    private function formView(Request $request, ?ServiceDeficiencyMemo $memo = null): View
    {
        $stations = $this->masterData->stations(true);
        $isAft = $request->user()->hasRole(UserRole::Aft->value);
        $isCmcStaff = $request->user()->hasRole(UserRole::CmcStaff->value);
        if ($isCmcStaff) {
            $stations = $stations->filter(fn ($station): bool => (bool) $station->metroLine?->is_active)->values();
        }
        abort_if($isAft && $stations->isEmpty(), 422, 'No active stations are available for inspection.');
        $interchangeName = $memo === null ? $request->session()->get('sso.line_choice_name') : null;
        $lineChoices = $interchangeName !== null ? $this->stationMappings->memoChoices($interchangeName) : null;
        $loginStationId = $isCmcStaff || $lineChoices !== null ? null : $request->session()->get('auth.station_id', $request->user()->station_id);
        $selectedStationId = $memo?->station_id ?? ($isCmcStaff ? $request->old('station_id') : $loginStationId);
        $station = $stations->firstWhere('id', (int) $selectedStationId);
        abort_unless($lineChoices !== null || $isAft || $isCmcStaff || $station, 422, 'Select an active station when signing in.');

        $forwardingRole = match (true) {
            $isAft || $isCmcStaff => null,
            $request->user()->hasRole(UserRole::StationManager->value) => UserRole::AssistantManager,
            ! $request->user()->hasRole(UserRole::Administrator->value)
                && $request->user()->can(UserPermission::SubmitOwnDraftMemos->value) => UserRole::StationManager,
            default => null,
        };

        return view('sdm-memos.form', [
            'memo' => $memo,
            'station' => $station,
            'contractors' => $this->masterData->contractors(true),
            'contractorIdsByServiceType' => $this->contracts->memoContractorIdsByServiceType(),
            'contractorContracts' => $this->contracts->memoContractorOptions($lineChoices?->modelKeys() ?? ($isAft || $isCmcStaff ? null : $station->id)),
            'complaintStationOptions' => StationOptions::from($stations),
            'defaultComplaintStationId' => $loginStationId,
            'interchangeName' => $interchangeName,
            'issuanceStations' => $lineChoices ?? ($isAft || $isCmcStaff ? $stations : collect()),
            'selectIssuanceLine' => $isCmcStaff && $lineChoices === null,
            'issuanceLines' => $isCmcStaff ? $this->lineTopology->filterOptions($this->masterData->lines(true)) : collect(),
            'issuanceStationOptions' => $isCmcStaff ? $stations->map(fn ($station): array => [
                'id' => $station->id,
                'name' => $station->name,
                'label' => $station->code.' · '.$station->name,
                'line_code' => $station->metroLine->code,
                'section_code' => $station->lineSection?->code,
            ])->values() : collect(),
            'sdmTypes' => SdmType::cases(),
            'deficiencyOptionsByType' => DeficiencyCatalog::grouped($memo?->hasLegacyTomDeficiency() ?? false),
            'forwardingRole' => $forwardingRole,
            'automaticSubmissionRecipient' => $this->memos->automaticSubmissionRecipient($request->user()),
            'forwardingCandidates' => $forwardingRole
                ? $this->users->enabledForRole($forwardingRole)->filter(fn (User $user): bool => filled($user->employee_number))->values()
                : collect(),
        ]);
    }
}
