<?php

namespace App\Http\Controllers;

use App\Enums\AmCmcMemoCategory;
use App\Enums\AmCmcReceivedSdmTab;
use App\Enums\CmcTeamLeadMemoCategory;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Http\Requests\BulkCmcMemoActionRequest;
use App\Http\Requests\BulkForwardMemosRequest;
use App\Http\Requests\BulkVerifyMemosRequest;
use App\Http\Requests\StoreMemoWorkflowActionRequest;
use App\Http\Requests\UpdateMemoCmcAssignmentRequest;
use App\Http\Requests\UpdateMemoCmcTeamLeadRequest;
use App\Models\ServiceDeficiencyMemo;
use App\Services\MemoWorkflowService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class MemoWorkflowController extends Controller
{
    public function __construct(private MemoWorkflowService $workflow) {}

    public function store(StoreMemoWorkflowActionRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $data = $request->validated();
        $stage = $sdmMemo->currentWorkflowStep?->stage;
        $forwardingToCmcTeamLead = $data['action'] === 'forward'
            && $sdmMemo->workflow_version >= 2
            && $sdmMemo->currentWorkflowStep?->stage === WorkflowStepType::AmCmcToScrutiny;
        $returningToCmcStaff = $data['action'] === 'return'
            && $sdmMemo->workflow_version >= 2
            && $request->user()->can('returnFromCmc', $sdmMemo)
            && $sdmMemo->latestCompletedCmcStaffStep !== null;

        $this->workflow->act($sdmMemo, $request->user(), $data);

        if ($returningToCmcStaff) {
            return redirect()->route('sdm-memos.index', ['category' => CmcTeamLeadMemoCategory::ProcessedByStaff->value])
                ->with('status', 'SDM workflow updated.');
        }

        if ($forwardingToCmcTeamLead) {
            return redirect()->route('sdm-memos.index', ['category' => AmCmcMemoCategory::ReceivedFromLines->value])
                ->with('status', 'SDM workflow updated.');
        }

        if ($data['action'] === 'assign' && $request->user()->hasRole(UserRole::CmcTeamLead->value)) {
            return redirect()->route('sdm-memos.index', [
                'category' => AmCmcMemoCategory::ReceivedFromLines->value,
                'received_tab' => AmCmcReceivedSdmTab::Pending->value,
            ])->with('status', 'SDM workflow updated.');
        }

        $category = match (true) {
            $request->user()->hasRole(UserRole::ManagerOperations->value) => $stage === WorkflowStepType::AmCmcToDgm
                ? AmCmcMemoCategory::ProcessedByCmc->value
                : AmCmcMemoCategory::ReceivedFromLines->value,
            $request->user()->hasRole(UserRole::CmcTeamLead->value) && $data['action'] !== 'verify' => $stage === WorkflowStepType::CmcAssignment
                ? CmcTeamLeadMemoCategory::PendingStaffAssignment->value
                : CmcTeamLeadMemoCategory::ProcessedByStaff->value,
            $request->user()->hasRole(UserRole::DeputyGeneralManager->value) => 'pending',
            default => null,
        };

        if ($category !== null) {
            $message = match ($data['action']) {
                'return_to_line' => 'SDM reverted to AM/Manager (Line).',
                'return_to_cmc_manager' => 'SDM reverted to AM/Manager CMC.',
                default => 'SDM workflow updated.',
            };

            return redirect()->route('sdm-memos.index', ['category' => $category])->with('status', $message);
        }

        if ($data['action'] === 'return_to_cmc_sm') {
            return redirect()->route('sdm-memos.index', ['category' => 'pending'])->with('status', 'SDM reverted to CMC SM.');
        }

        if ($request->user()->hasRole(UserRole::AssistantManager->value)
            || ($data['action'] === 'forward' && $request->user()->hasRole(UserRole::CmcStaff->value))) {
            $message = match ($data['action']) {
                'cancel_after_counselling' => 'SDM cancelled after counselling.',
                'cancel' => 'SDM cancelled.',
                default => 'SDM workflow updated.',
            };

            return redirect()->route('sdm-memos.index', ['category' => 'pending'])->with('status', $message);
        }

        if ($request->user()->hasRole(UserRole::StationManager->value)) {
            return redirect()->route('sdm-memos.index', ['category' => 'pending'])->with('status', 'SDM workflow updated.');
        }

        return redirect()->route('sdm-memos.show', $sdmMemo)->with('status', 'SDM workflow updated.');
    }

    public function bulkForward(BulkForwardMemosRequest $request): RedirectResponse
    {
        $destination = $request->destination();
        $count = $this->workflow->bulkForward(
            $request->user(),
            $destination,
            $request->filters(),
            $request->memoIds(),
            $request->selectsAll(),
            $request->isReceivedFromLines(),
        );
        $label = $destination === WorkflowStepType::AmCmcToScrutiny
            ? 'CMC Team SM for scrutiny'
            : 'Dy. HOD/CMC';

        $memoLabel = $count === 1 ? 'SDM' : 'SDMs';

        $parameters = $request->filters();
        if ($request->isReceivedFromLines()) {
            $parameters['category'] = AmCmcMemoCategory::ReceivedFromLines->value;
            $label = 'SM/CMC for verification';
        }

        return redirect()->route('sdm-memos.index', $parameters)
            ->with('status', "{$count} {$memoLabel} forwarded to {$label}.");
    }

    public function bulkCmcAction(BulkCmcMemoActionRequest $request): RedirectResponse
    {
        $action = $request->string('action')->toString();
        $amCmcReview = $request->isAmCmcReview();
        $count = $this->workflow->bulkCmcAction(
            $request->user(),
            $action,
            $request->memoIds(),
            $request->filled('cmc_staff_id') ? $request->integer('cmc_staff_id') : null,
            $request->validated('remarks'),
            amCmcReview: $amCmcReview,
        );
        $label = match ($action) {
            'assign' => 'assigned to CMC Staff',
            'forward' => $amCmcReview ? 'sent to Dy. HOD/CMC for approval' : 'forwarded to AM/Manager CMC',
            'return' => $amCmcReview ? 'reverted to SM/CMC for rechecking' : 'reverted for rechecking',
        };

        return redirect()->route('sdm-memos.index', $request->safe()->only(['category', 'service_type']))
            ->with('status', "{$count} ".($count === 1 ? 'SDM' : 'SDMs')." {$label}.");
    }

    public function bulkVerify(BulkVerifyMemosRequest $request): RedirectResponse
    {
        try {
            $count = $this->workflow->bulkVerify($request->user(), $request->memoIds());
        } catch (ValidationException $exception) {
            throw $exception->redirectTo($request->pendingUrl());
        }

        return redirect()->to($request->pendingUrl())
            ->with('status', "{$count} ".($count === 1 ? 'SDM' : 'SDMs').' verified and forwarded to CMC SM.');
    }

    public function reassign(UpdateMemoCmcAssignmentRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->workflow->reassignCmcStaff($sdmMemo, $request->user(), $request->integer('cmc_staff_id'));

        return redirect()->route('sdm-memos.show', $sdmMemo)->with('status', 'CMC Staff reassigned.');
    }

    public function reassignCmcTeamLead(UpdateMemoCmcTeamLeadRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->workflow->reassignCmcTeamLead(
            $sdmMemo,
            $request->user(),
            $request->integer('cmc_team_lead_id'),
        );

        return redirect()->route('sdm-memos.show', $sdmMemo)
            ->with('status', 'SDM re-sent to another SM/CMC.');
    }
}
