@php
    $currentStep = $memo->currentWorkflowStep;
    $cmcRevertLabel = auth()->user()->can('returnFromCmc', $memo)
        ? 'Revert to CMC Staff'
        : null;
    $assignmentStage = $currentStep?->stage === \App\Enums\WorkflowStepType::CmcAssignment;
    $lineReviewStage = $currentStep?->stage === \App\Enums\WorkflowStepType::LineReview;
    $isCmcInitiationReview = $currentStep?->stage === \App\Enums\WorkflowStepType::CmcVerification && $memo->isCmcStaffInitiated();
    $assessmentStage = in_array($currentStep?->stage, [\App\Enums\WorkflowStepType::LineReview, \App\Enums\WorkflowStepType::CmcAssessment], true) || $isCmcInitiationReview;
    $cmcStage = $currentStep?->stage === \App\Enums\WorkflowStepType::CmcAssessment || $isCmcInitiationReview;
    $cmcVerificationStage = $currentStep?->stage === \App\Enums\WorkflowStepType::CmcVerification;
    $amCmcToDgmStage = $currentStep?->stage === \App\Enums\WorkflowStepType::AmCmcToDgm;
    $dgmStage = $currentStep?->stage === \App\Enums\WorkflowStepType::DgmApproval;
    $latestAssessment = $memo->assessments->last();
    $approvedAssessment = $memo->assessments->last(fn ($assessment) => $assessment->status === 'approved');
    $approvedTotal = $approvedAssessment?->proposed_total;
    $wholeAmountInput = fn ($amount) => $amount === null ? null : number_format((float) $amount, 0, '.', '');
    $oldAssessmentItems = old('items', old('action') === 'forward' ? [] : null);
    $prefillAssessmentItems = match (true) {
        is_array($oldAssessmentItems) => collect(),
        $isCmcInitiationReview => $lineReviewPenaltyPrefillItems,
        $cmcStage => $latestAssessment?->items->keyBy('contract_penalty_clause_id') ?? collect(),
        $currentStep?->stage === \App\Enums\WorkflowStepType::LineReview => $lineReviewPenaltyPrefillItems,
        default => collect(),
    };
    $selectedClauseIds = is_array($oldAssessmentItems)
        ? collect($oldAssessmentItems)->pluck('contract_penalty_clause_id')->filter()->map(fn ($id) => (string) $id)->values()
        : $prefillAssessmentItems->keys()->map(fn ($id) => (string) $id)->values();
    $previousCmcAssessment = $memo->assessments->last(
        fn ($assessment) => $assessment->source_stage === \App\Enums\WorkflowStepType::CmcAssessment->value
            && $assessment->negative_points !== null,
    );
    $negativePointsPrefill = $latestAssessment?->negative_points ?? $previousCmcAssessment?->negative_points ?? $cmcNegativePointsPrefill;
    $inputClass = 'mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100';
    $remarksLabel = match ($currentStep?->stage) {
        \App\Enums\WorkflowStepType::DgmApproval => 'Remarks (mandatory when returning or cancelling)',
        \App\Enums\WorkflowStepType::StationManager => 'Remarks (optional)',
        \App\Enums\WorkflowStepType::LineReview => 'Remarks (mandatory for cancellation)',
        \App\Enums\WorkflowStepType::CmcVerification => 'Remarks (mandatory when reverting for rechecking)',
        \App\Enums\WorkflowStepType::AmCmcToDgm => 'Remarks (mandatory when reverting for rechecking)',
        default => 'Remarks',
    };
    $isStationManagerConfirmation = $currentStep?->stage === \App\Enums\WorkflowStepType::StationManager;
    $confirmationPreview = $memoConfirmationPreview;
    $confirmationFields = [
        [
            'label' => 'Forward to',
            ...match (true) {
                $isStationManagerConfirmation => ['name' => 'forward_to_employee_number'],
                $assignmentStage => ['name' => 'cmc_staff_id'],
                default => ['value' => $forwardingRecipient ?: '—'],
            },
            'actions' => ['forward', 'request_cancellation', 'assign'],
        ],
        ...($isStationManagerConfirmation ? [] : [
            ['label' => 'Proposed penalty amount', 'name' => 'proposed_total', 'format' => 'rupees'],
            ...($lineReviewStage ? [] : [['label' => 'Negative points', 'name' => 'negative_points']]),
            ['label' => 'Staff action', 'name' => 'staff_action'],
            ['label' => 'Bill month', 'name' => 'bill_month'],
            ['label' => 'Monthly bill value', 'name' => 'monthly_bill_value'],
            ['label' => 'Remarks', 'name' => 'remarks'],
        ]),
    ];
@endphp

@if($showContractAssessment)
<section data-table-output-ignore data-table-pagination-ignore class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div><h3 class="font-semibold text-gray-900 dark:text-white">Contract assessment</h3><p class="mt-1 text-sm text-gray-500">{{ $memo->serviceContract?->contract_number }} · {{ $memo->service_type->label() }}</p></div>
        @if($currentStep)<span class="rounded-md bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200">Current: {{ $isLineManagerViewer ? $memoStatusLabel : $memo->currentWorkflowStageLabel(auth()->user()) }}</span>@endif
    </div>

    

    @if($visibleAssessments->isNotEmpty())
        @php
            $reviewNumbers = [];
        @endphp
        <div class="mt-5 flex flex-col gap-4">
            @foreach($visibleAssessments as $assessment)
                @php
                    $reviewNumber = ($reviewNumbers[$assessment->source_stage] ?? 0) + 1;
                    $reviewNumbers[$assessment->source_stage] = $reviewNumber;
                    $reviewLabel = match ($assessment->source_stage) {
                        \App\Enums\WorkflowStepType::LineReview->value => "AM/Manager (Line) Review {$reviewNumber}",
                        \App\Enums\WorkflowStepType::CmcAssessment->value => "CMC Review {$reviewNumber}",
                        default => "Review {$assessment->round}",
                    };
                @endphp
                <article class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex flex-wrap justify-between gap-2"><p class="font-semibold">{{ $reviewLabel }}</p><span class="text-sm font-semibold {{ $assessment->cap_warning ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-300' }}">₹{{ number_format((float) $assessment->proposed_total) }} · {{ str($assessment->status)->headline() }}</span></div>
                    @if(in_array($assessment->source_stage, [\App\Enums\WorkflowStepType::LineReview->value, \App\Enums\WorkflowStepType::CmcAssessment->value], true))
                        <p class="text-sm text-gray-500 dark:text-gray-400">Process by: {{ $assessment->proposer?->name ?? 'Unknown user' }}@if(filled($assessment->proposer?->employee_number))({{ $assessment->proposer->employee_number }})@endif</p>
                    @endif
                    <div class="mt-3 overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="text-left text-xs uppercase text-gray-500">
                                <tr><x-table-serial-heading />
                                    <th class="py-2 pr-4">Discrepancy</th>
                                    <th class="py-2 text-right">Proposed Penalty on contractor</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($assessment->items as $item)
                                    <tr class="border-t border-gray-100 dark:border-gray-700"><x-table-serial-cell :number="$loop->iteration" />
                                        <td class="py-2 pr-4">{{ $assessmentClauseLabels[$item->contract_penalty_clause_id] ?? $item->clause_description }}
                                            @if(filled($item->justification))
                                                <p class="whitespace-pre-wrap break-words text-xs text-gray-600 dark:text-gray-300">{{ $item->justification }}</p>
                                            @endif
                                        </td>
                                        <td class="py-2 text-right font-semibold">₹{{ number_format((float) $item->proposed_amount) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    {{-- @if($assessment->negative_points !== null)<p class="mt-3 text-sm"><strong>Proposed Negative Point- {{ $assessment->negative_points }}</strong> Proposed Action- {{ str($assessment->staff_action)->headline() }}</p>@endif --}}
                    @if($assessment->negative_points !== null)
                        <div class="mt-4 flex flex-wrap gap-3">
                            <!-- Proposed Negative Points Box -->
                            <div class="flex flex-col justify-center rounded-lg border border-red-200 bg-red-50 px-4 py-2.5 shadow-sm dark:border-red-900/50 dark:bg-red-950/40">
                                <span class="text-xs font-medium uppercase tracking-wider text-red-600 dark:text-red-400">
                                    Proposed Negative Point
                                </span>
                                <span class="mt-0.5 text-lg font-bold text-red-900 dark:text-red-100">
                                    {{ $assessment->negative_points }}
                                </span>
                            </div>

                            @if($assessment->source_stage !== \App\Enums\WorkflowStepType::LineReview->value)
                                <!-- Proposed Action Box -->
                                <div class="flex flex-col justify-center rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 shadow-sm dark:border-amber-900/50 dark:bg-amber-950/40">
                                    <span class="text-xs font-medium uppercase tracking-wider text-amber-600 dark:text-amber-400">
                                        Proposed Action
                                    </span>
                                    <span class="mt-0.5 text-lg font-bold text-amber-900 dark:text-amber-100">
                                        {{ str($assessment->staff_action)->headline() }}
                                    </span>
                                </div>
                                @if($assessment->source_stage === \App\Enums\WorkflowStepType::CmcAssessment->value)
                                    @can('viewEmployeeHistory', \App\Models\ServiceDeficiencyMemo::class)
                                        <x-memo-assessment-history :assessment="$assessment" />
                                    @endcan
                                @endif
                            @endif
                        </div>
                    @endif

                    @if($assessment->cap_warning)<p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950/50 dark:text-amber-200">Advisory cap warning: applicable clauses total {{ number_format((float) $assessment->cap_percentage, 3) }}% of the monthly bill. DGM acknowledgement is required.</p>@endif
                    @if($assessment->administrative_review_flag)<p class="mt-2 rounded-lg bg-rose-50 p-3 text-sm font-semibold text-rose-900 dark:bg-rose-950/50 dark:text-rose-200">Administrative review flagged: the advisory threshold was reached in three consecutive bill months. No automatic termination has been applied.</p>@endif
                </article>
            @endforeach
        </div>
    @else<p class="mt-4 text-sm text-gray-500">No penalty proposal has been recorded yet.</p>@endif
    @if($approvedAssessment && ! $isLineManagerViewer)
        <div class="mt-5 flex flex-col gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-950 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-100">
            <h4 class="flex items-center gap-2 font-semibold">
                <svg aria-hidden="true" class="h-5 w-5 text-emerald-700 dark:text-emerald-400" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.78-9.72a.75.75 0 0 0-1.06-1.06L9 10.94 7.28 9.22a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.06 0l4.25-4.25Z" clip-rule="evenodd" />
                </svg>
                Approved by Dy. HOD/CMC
            </h4>
            <dl class="grid gap-3 border-t border-emerald-200 pt-3 text-sm dark:border-emerald-800 md:grid-cols-3">
                <div>
                    <dt>Approved Penalty Amount</dt>
                    <dd class="text-lg font-bold tabular-nums">₹{{ \App\Support\WholeRupees::format($approvedTotal) }}</dd>
                </div>
                <div>
                    <dt>Approved Negative Points</dt>
                    <dd class="text-lg font-bold tabular-nums">{{ $approvedAssessment->negative_points ?? '—' }}</dd>
                </div>
                <div>
                    <dt>Action</dt>
                    <dd class="text-lg font-bold">{{ filled($approvedAssessment->staff_action) ? str($approvedAssessment->staff_action)->headline() : '—' }}</dd>
                </div>
            </dl>
        </div>
    @endif
    {{-- @if($showCmcStaffDetails)
    <div class="mt-5 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900">
        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Memo CMC Staff</p>
        <p class="mt-1 font-semibold text-gray-950 dark:text-white">{{ $memo->cmcStaff?->name ?? 'Not assigned yet' }}</p>
        @if($memo->cmcStaff?->employee_number)<p class="text-sm text-gray-500">{{ $memo->cmcStaff->employee_number }}</p>@endif
        {{-- @can('assignCmcStaff', $memo)
            <form method="POST" action="{{ route('sdm-memos.cmc-assignment.update', $memo) }}" class="mt-4 grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
                @csrf
                @method('PATCH')
                <div>
                    <x-input-label for="reassign_cmc_staff_id" value="Reassign CMC Staff" required/>
                    <select id="reassign_cmc_staff_id" name="cmc_staff_id" class="{{ $inputClass }}" required>
                        <option value="">Select CMC Staff</option>
                        @foreach($cmcStaffUsers as $cmcUser)
                            <option value="{{ $cmcUser->id }}" @selected((string) old('cmc_staff_id') === (string) $cmcUser->id)>{{ $cmcUser->name }}@if($cmcUser->employee_number) · {{ $cmcUser->employee_number }}@endif</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('cmc_staff_id')" class="mt-2"/>
                </div>
                <button class="rounded-lg bg-amber-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-amber-700">Reassign staff</button>
            </form> 
            @if($showCmcStaffDetails)
                <div class="mt-5 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Memo CMC Staff</p>
                    <p class="mt-1 font-semibold text-gray-950 dark:text-white">{{ $memo->cmcStaff?->name ?? 'Not assigned yet' }}</p>
                    @if($memo->cmcStaff?->employee_number)<p class="text-sm text-gray-500">{{ $memo->cmcStaff->employee_number }}</p>@endif
                </div>
            @endif

        @endcan
    </div>
    @endif --}}
</section>
@endif

@include('sdm-memos.partials.remarks')


<x-modal name="case-timeline-modal-{{ $memo->id }}" :show="false" maxWidth="2xl" focusable>
    <div class="flex max-h-[85vh] flex-col">
        <!-- Header -->
        <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-6 py-4 dark:border-gray-700">
            <div>
                <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Case timeline</h3>
            </div>
            <button
                type="button"
                @click="$dispatch('close-modal', 'case-timeline-modal-{{ $memo->id }}')"
                class="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                aria-label="Close modal"
            >
                <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                    <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" />
                </svg>
            </button>
        </div>

        <!-- Scrollable Body -->
        <div class="flex flex-col gap-4 overflow-y-auto p-6">
            <ol class="flex flex-col gap-2 border-l-2 border-gray-200 pl-3 dark:border-gray-700">
                <li data-timeline-state="created" class="relative rounded-xl border border-emerald-300 bg-emerald-50 p-3 dark:border-emerald-800 dark:bg-emerald-950/35">
                    <div class="flex items-start gap-2.5">
                        <span class="-ml-[1.42rem] mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-white ring-4 ring-white dark:ring-gray-800">
                            <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.051l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.142Z" clip-rule="evenodd"/></svg>
                        </span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                                <div class="min-w-0">
                                    <h5 class="text-sm font-semibold leading-5 text-gray-950 dark:text-white">SDM created</h5>
                                    <p class="text-xs leading-5 text-gray-600 dark:text-gray-300">Created by <strong>{{ $memo->creator?->name ?? 'Unknown user' }}</strong>@if($memo->creator?->employee_number) · {{ $memo->creator->employee_number }}@endif</p>
                                </div>
                                <span class="shrink-0 rounded-md bg-emerald-200 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100">Created</span>
                            </div>
                            <p class="mt-1 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ $memo->created_at?->format('d-m-Y H:i') }}</p>
                        </div>
                    </div>
                </li>
            </ol>

            @foreach($caseTimelineEntries->chunkWhile(fn ($entry, $key, $chunk) => $entry['round'] === $chunk->last()['round']) as $roundSteps)
                <div>
                    @if($roundSteps->first()['round'] > 1)
                        <div class="mb-3 flex items-center gap-2"><span class="h-px flex-1 bg-gray-200 dark:bg-gray-700"></span><h4 class="text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">Reassessment cycle {{ $roundSteps->first()['round'] - 1 }}</h4><span class="h-px flex-1 bg-gray-200 dark:bg-gray-700"></span></div>
                    @endif
                    <ol class="flex flex-col gap-2 border-l-2 border-gray-200 pl-3 dark:border-gray-700">
                        @foreach($roundSteps as $entry)
                            @if($entry['handover'] !== null)
                                <x-memo-timeline-handover :handover="$entry['handover']" />
                                @continue(true)
                            @endif
                            @php
                                $step = $entry['step'];
                                $isCurrent = $step->id === $memo->current_workflow_step_id;
                                $timelineState = $isCurrent ? 'current' : match ($step->decision) {
                                    'forwarded', 'approved' => 'forwarded',
                                    'returned' => 'returned',
                                    'cancelled' => 'cancelled',
                                    default => 'waiting',
                                };
                                $tileClasses = match ($timelineState) {
                                    'current' => 'border-amber-400 bg-amber-50 ring-2 ring-amber-100 dark:border-amber-600 dark:bg-amber-950/40 dark:ring-amber-900/40',
                                    'forwarded' => 'border-emerald-300 bg-emerald-50 dark:border-emerald-800 dark:bg-emerald-950/35',
                                    'returned' => 'border-orange-300 bg-orange-50 dark:border-orange-800 dark:bg-orange-950/35',
                                    'cancelled' => 'border-rose-300 bg-rose-50 dark:border-rose-800 dark:bg-rose-950/35',
                                    default => 'border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900',
                                };
                                $statusClasses = match ($timelineState) {
                                    'current' => 'bg-amber-200 text-amber-900 dark:bg-amber-900 dark:text-amber-100',
                                    'forwarded' => 'bg-emerald-200 text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100',
                                    'returned' => 'bg-orange-200 text-orange-900 dark:bg-orange-900 dark:text-orange-100',
                                    'cancelled' => 'bg-rose-200 text-rose-900 dark:bg-rose-900 dark:text-rose-100',
                                    default => 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300',
                                };
                                $statusLabel = $isCurrent ? 'Current approval' : match ($step->decision) {
                                    'forwarded' => 'Forwarded',
                                    'approved' => 'Approved',
                                    'returned' => 'Returned',
                                    'cancelled' => 'Cancelled',
                                    default => 'Waiting',
                                };
                            @endphp
                            <li data-timeline-state="{{ $timelineState }}" class="relative rounded-xl border p-3 {{ $tileClasses }}">
                                <div class="flex items-start gap-2.5">
                                    <span class="-ml-[1.42rem] mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full ring-4 ring-white dark:ring-gray-800 {{ $timelineState === 'forwarded' ? 'bg-emerald-600 text-white' : ($timelineState === 'current' ? 'bg-amber-500 text-white' : 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-300') }}">
                                        @if($timelineState === 'forwarded')<svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.051l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.142Z" clip-rule="evenodd"/></svg>@elseif($timelineState === 'current')<span class="h-2.5 w-2.5 rounded-full bg-white"></span>@else<span class="text-xs font-bold">{{ str_pad((string) $step->sequence, 2, '0', STR_PAD_LEFT) }}</span>@endif
                                    </span>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1">
                                            <div class="min-w-0">
                                                <h5 class="text-sm font-semibold leading-5 text-gray-950 dark:text-white">{{ $isCurrent ? $memo->currentWorkflowStageLabel(auth()->user()) : $step->stage->label() }}</h5>
                                                <p class="text-xs leading-5 text-gray-600 dark:text-gray-300">Assigned to <strong>{{ $step->assigned_name }}</strong>@if($step->assigned_employee_number) · {{ $step->assigned_employee_number }}@endif</p>
                                            </div>
                                            <span class="shrink-0 rounded-md px-2 py-0.5 text-[11px] font-bold uppercase tracking-wide {{ $statusClasses }}">{{ $statusLabel }}</span>
                                        </div>
                                        @if($step->acted_at)<p class="mt-1 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ $statusLabel }} by {{ $step->actor_name }} on {{ $step->acted_at->format('d-m-Y H:i') }}</p>@endif
                                        @if(filled($step->remarks))<p class="mt-1.5 whitespace-pre-wrap break-words rounded-md bg-white/60 px-2.5 py-1.5 text-xs leading-5 text-gray-700 dark:bg-black/10 dark:text-gray-200">{{ $step->remarks }}</p>@endif
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endforeach
        </div>

        <!-- Footer -->
        <div class="flex justify-end border-t border-gray-200 px-6 py-3 dark:border-gray-700">
            <button
                type="button"
                @click="$dispatch('close-modal', 'case-timeline-modal-{{ $memo->id }}')"
                class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-700"
            >
                Close
            </button>
        </div>
    </div>
</x-modal>



@can('act', $memo)
    <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-6 dark:border-emerald-900 dark:bg-emerald-950/40" @if($assessmentStage) x-data='memoAssessment(@json($selectedClauseIds))'
        data-deficiency-options="{{ json_encode($assessmentDeficiencyOptions) }}"
        data-assessment-clauses="{{ json_encode($assessmentClauseOptions) }}"
        data-additional-deficiencies="{{ json_encode(old('additional_deficiencies', (object) [])) }}"
        data-negative-points="{{ max($negativePointsPrefill ?? 0, $assessmentNegativePoints ?? 0) }}"
        data-current-negative-points="{{ old('negative_points', $negativePointsPrefill ?? $assessmentNegativePoints ?? 0) }}"
    @endif>
        <h3 class="font-semibold text-emerald-950 dark:text-emerald-100">Action required: {{ $memo->currentWorkflowStageLabel(auth()->user()) }}</h3>
        <form
            method="POST"
            enctype="multipart/form-data"
            action="{{ route('sdm-memos.workflow.store', $memo) }}"
            class="mt-4 flex flex-col gap-5"
            x-data="sdmActionForm"
            data-sdm-validate="true"
            data-sdm-requires-assessment="{{ $assessmentStage ? 'true' : 'false' }}"
            @submit="requestSdmConfirmation($event)"
            data-confirmation-show-action="{{ $isStationManagerConfirmation || $lineReviewStage ? 'false' : 'true' }}"
            data-confirmation-layout="{{ $lineReviewStage ? 'line-manager' : ($isStationManagerConfirmation ? 'station-manager' : 'default') }}"
            data-confirmation-preview="{{ json_encode($confirmationPreview) }}"
            data-confirmation-fields="{{ json_encode($confirmationFields) }}"
        >@csrf
            @if($assignmentStage)
                <div>
                    <x-input-label for="cmc_staff_id" value="Assign CMC Staff" required/>
                    <select id="cmc_staff_id" name="cmc_staff_id" class="{{ $inputClass }}" required data-required-actions="assign">
                        <option value="">Select CMC Staff</option>
                        @foreach($cmcStaffUsers as $cmcUser)
                            <option value="{{ $cmcUser->id }}" @selected((string) old('cmc_staff_id') === (string) $cmcUser->id)>{{ $cmcUser->name }}@if($cmcUser->employee_number) · {{ $cmcUser->employee_number }}@endif</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('cmc_staff_id')" class="mt-2"/>
                </div>
            @endif
            @if($assessmentStage)
                <div class="flex flex-col gap-3">
                    <x-input-label value="Select and assess contractual clauses" required/>
                    @if($lineReviewStage)
                        <p class="text-sm text-emerald-800 dark:text-emerald-200">Penalties matching the recorded deficiencies are pre-selected. You may add or remove clauses before forwarding.</p>
                    @endif
                    @include('sdm-memos.partials.assessment-clauses', ['addClausesLabel' => $cmcStage ? 'Add more deficiencies' : 'Add more deficiency'])
                    @if($lineReviewStage)
                        {{-- <dl class="grid gap-3 sm:grid-cols-2" aria-live="polite">
                            <div><dt class="text-sm font-semibold">Total proposed amount</dt><dd>₹<span x-text="proposedTotal"></span></dd></div>
                            <div><dt class="text-sm font-semibold">Negative points for this SDM</dt><dd x-text="negativePoints"></dd></div>
                        </dl>
                        <input type="hidden" name="negative_points" x-model="negativePoints"> --}}
                        <dl class="grid gap-3 sm:grid-cols-2" aria-live="polite">
                            <div class="rounded-xl border border-l-4 border-indigo-200 border-l-indigo-600 bg-white px-4 py-3 shadow-sm dark:border-indigo-900 dark:border-l-indigo-400 dark:bg-gray-900">
                                <dt class="text-sm font-semibold text-indigo-800 dark:text-indigo-200">Total proposed amount</dt>
                                <dd class="mt-1 text-3xl font-bold tabular-nums text-indigo-950 dark:text-indigo-100">
                                    ₹<span x-text="proposedTotal"></span>
                                </dd>
                            </div>

                            {{-- <div class="rounded-xl border border-l-4 border-amber-200 border-l-amber-500 bg-amber-50 px-4 py-3 shadow-sm dark:border-amber-900 dark:border-l-amber-400 dark:bg-amber-950">
                                <dt class="text-sm font-semibold text-amber-800 dark:text-amber-200">Negative points for this SDM</dt>
                                <dd class="mt-1 text-3xl font-bold tabular-nums text-amber-950 dark:text-amber-100" x-text="negativePoints"></dd>
                            </div> --}}
                        </dl>

                        <input type="hidden" name="negative_points" x-model="negativePoints" data-integer="true" data-min="0">
                        <input type="hidden" name="proposed_total" x-model="proposedTotal" data-whole-rupees="true" data-min="0">

                    @endif
                    @if($staffAssessmentTotals !== null)
                        <dl aria-label="Employee history before this SDM" class="grid gap-3 sm:grid-cols-2">
                            <div class="rounded-xl border border-l-4 border-indigo-200 border-l-indigo-600 bg-white px-4 py-3 shadow-sm dark:border-indigo-900 dark:border-l-indigo-400 dark:bg-gray-900">
                                <dt class="text-sm font-semibold text-indigo-800 dark:text-indigo-200">Cumulative Negative Points</dt>
                                <dd class="mt-1 text-3xl font-bold tabular-nums text-indigo-950 dark:text-indigo-100">{{ $staffAssessmentTotals['points'] ?? 'Unavailable' }}</dd>
                            </div>
                            <div class="rounded-xl border border-l-4 border-amber-200 border-l-amber-500 bg-amber-50 px-4 py-3 shadow-sm dark:border-amber-900 dark:border-l-amber-400 dark:bg-amber-950">
                                <dt class="text-sm font-semibold text-amber-800 dark:text-amber-200">Previous Final Warnings</dt>
                                <dd class="mt-1 text-3xl font-bold tabular-nums text-amber-950 dark:text-amber-100">{{ $staffAssessmentTotals['final_warnings'] ?? 'Unavailable' }}</dd>
                            </div>
                        </dl>
                    @endif
                </div>
            @endif
            @if($cmcStage)
                <div class="grid gap-4 md:grid-cols-3">
                    <div>
                        <x-input-label for="assessment-proposed-total" value="Total proposed amount" required/>
                        <input id="assessment-proposed-total" name="proposed_total" type="number" min="0" step="1" value="{{ old('proposed_total', $wholeAmountInput($latestAssessment?->proposed_total)) }}" x-model="proposedTotal" @input="updateProposedTotalInput($event.target.value, $event.target.validity.badInput)" x-effect="$el.setCustomValidity(proposedTotalError)" :aria-invalid="!!proposedTotalError" aria-describedby="assessment-proposed-total-error" class="{{ $inputClass }} penalty-amount-input" required>
                        <p id="assessment-proposed-total-error" x-cloak x-show="proposedTotalError" x-text="proposedTotalError" role="status" class="mt-2 text-sm text-red-600 dark:text-red-400"></p>
                        <x-input-error :messages="$errors->get('proposed_total')" class="mt-2"/>
                    </div>
                    <div><x-input-label value="Negative points" required/><input name="negative_points" type="number" min="0" value="{{ old('negative_points', $negativePointsPrefill) }}" data-integer="true" x-model="negativePoints" class="{{ $inputClass }}" required></div>
                    <x-memo-staff-action-select :value="$proposedStaffAction->value" :suggested-action="$proposedStaffAction->label()" required-actions="forward" />
                </div>
                <div>
                    <x-input-label for="assessment_pdf" value="Assessment PDF (optional)"/>
                    <input id="assessment_pdf" name="assessment_pdf" type="file" accept=".pdf,application/pdf" data-max-file-size="10485760" class="{{ $inputClass }} p-2">
                    <p class="mt-1 text-xs text-emerald-800 dark:text-emerald-200">PDF only, up to 10 MB.</p>
                    <x-input-error :messages="$errors->get('assessment_pdf')" class="mt-2"/>
                </div>
            @elseif($latestAssessment?->status === 'proposed' && ($cmcVerificationStage || $amCmcToDgmStage || $dgmStage))
                <x-memo-staff-action-select :value="$latestAssessment->staff_action" required-actions="" />
            @endif
            @if($showAttachmentsInLineAction)
                @include('sdm-memos.partials.attachments')
            @endif
            @unless($assignmentStage)
                <div>
                    <x-input-label for="workflow-remarks" :value="$remarksLabel" :required="$dgmStage || $cmcVerificationStage || $amCmcToDgmStage"/>
                    <x-remarks-input id="workflow-remarks" name="remarks" rows="3" data-required-actions="return return_to_line return_to_cmc_manager return_to_cmc_sm cancel cancel_after_counselling" class="{{ $inputClass }}" />
                    <x-input-error :messages="$errors->get('remarks')" class="mt-2"/>
                </div>
            @endunless
            @if($currentStep->stage === \App\Enums\WorkflowStepType::StationManager)
                <div>
                    <x-employee-autocomplete
                        name="forward_to_employee_number"
                        label="Forward to AM/Line (employee number)"
                        :candidates="$lineManagerCandidates"
                        :value="old('forward_to_employee_number')"
                    />
                    <x-input-error :messages="$errors->get('forward_to_employee_number')" class="mt-2"/>
                </div>
            @endif
            @if($dgmStage && $latestAssessment?->cap_warning)<label class="flex items-center gap-2 text-sm font-semibold text-amber-900 dark:text-amber-200"><input type="checkbox" name="cap_acknowledged" value="1" data-required-actions="approve" class="rounded border-gray-300 text-emerald-700"> <span>I acknowledge the advisory 10% monthly-bill warning. <span data-required-marker aria-hidden="true" class="font-bold !text-red-600 dark:!text-red-400">*</span><span class="sr-only"> (required for approval)</span></span></label>@endif
            <div class="flex flex-wrap justify-end gap-3">
                @if($cmcRevertLabel)
                    <x-memo-revert-button :memo="$memo" :label="$cmcRevertLabel" />
                @endif
                @if($lineReviewStage)
                    <x-memo-revert-button :memo="$memo" />
                @endif
                @can('returnToLineManager', $memo)
                    <x-memo-revert-button :memo="$memo" action="return_to_line" label="Revert to AM/Manager (Line)" />
                @endcan
                @can('returnToCmcManager', $memo)
                    <x-memo-revert-button :memo="$memo" action="return_to_cmc_manager" label="Revert to AM/Manager CMC" />
                @endcan
                @can('returnToCmcTeamLead', $memo)
                    <x-memo-revert-button :memo="$memo" action="return_to_cmc_sm" label="Revert to SM CMC" />
                @endcan
                @if($assignmentStage)
                    <button name="action" value="assign" data-sdm-confirm data-confirmation-action="Assign for scrutiny" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800">Assign for scrutiny</button>
                    @unless($memo->isAftInspection())
                        <button name="action" value="verify" formnovalidate class="rounded-lg border border-emerald-700 bg-white px-5 py-2.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-100 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:bg-gray-900 dark:text-emerald-200 dark:hover:bg-emerald-900/50 dark:focus:ring-offset-emerald-950">Verify this SDM directly</button>
                    @endunless
                @elseif($cmcVerificationStage)
                     {{-- @can('assignCmcStaff', $memo)
                        <button
                            type="button"
                            x-data
                            @click="$dispatch('open-reassign-cmc-modal')"
                            class="rounded-lg border border-amber-600 bg-white px-5 py-2.5 text-sm font-semibold text-amber-800 hover:bg-amber-50 dark:bg-gray-900 dark:text-amber-300 dark:hover:bg-amber-950/40"
                        >
                            Reassign staff
                        </button>
                    @endcan --}}
                    <button name="action" value="forward" data-sdm-confirm data-confirmation-action="Forward SDM" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">Forward to AM/Manager CMC</button>
                @elseif($amCmcToDgmStage)
                    <button name="action" value="return" class="rounded-lg border border-amber-600 px-5 py-2.5 text-sm font-semibold text-amber-800 dark:text-amber-300">Revert to SM/CMC for rechecking</button>
                    <button name="action" value="forward" data-sdm-confirm data-confirmation-action="Forward SDM" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">Forward to Dy. HOD/CMC</button>
                @elseif($dgmStage)
                    <button name="action" value="return" class="rounded-lg border border-amber-600 px-5 py-2.5 text-sm font-semibold text-amber-800 dark:text-amber-300">Revert to AM/Manager CMC</button>
                    <button name="action" value="cancel" data-sdm-confirm data-confirmation-action="Cancel SDM" class="rounded-lg bg-rose-700 px-5 py-2.5 text-sm font-semibold text-white">Cancel</button>
                    <button name="action" value="approve" data-sdm-confirm data-confirmation-action="Approve assessment" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">Approve assessment</button>
                @elseif($currentStep->stage === \App\Enums\WorkflowStepType::DgmAftReview)
                    <button name="action" value="forward" data-sdm-confirm data-confirmation-action="Forward SDM" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">Forward to Dy. HOD/CMC</button>
                @elseif($currentStep->stage === \App\Enums\WorkflowStepType::DgmCmcToReview)
                    <button name="action" value="forward" data-sdm-confirm data-confirmation-action="Forward SDM" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">Forward to AM CMC for review</button>
                @else
                    <button name="action" value="forward" data-sdm-confirm data-confirmation-action="{{ $lineReviewStage ? 'Verify and forward to AM/Manager CMC' : 'Forward SDM' }}" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">{{ $lineReviewStage ? 'Verify and forward to AM/Manager CMC' : (auth()->user()->hasRole(\App\Enums\UserRole::ManagerOperations->value) ? 'Forward to SM CMC' : ($memo->isCmcStaffInitiated() ? 'Submit to SM CMC' : 'Verify and forward')) }}</button>
                    @if($currentStep->stage === \App\Enums\WorkflowStepType::StationManager)
                        <button name="action" value="request_cancellation" data-sdm-confirm data-confirmation-action="Request cancellation" class="rounded-lg border border-rose-600 px-5 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-500 dark:text-rose-300 dark:hover:bg-rose-950/40">Request for cancellation</button>
                        <x-memo-station-manager-actions :memo="$memo" />
                    @elseif($currentStep->stage === \App\Enums\WorkflowStepType::LineReview)
                        @unless(auth()->user()->hasRole(\App\Enums\UserRole::AssistantManager->value))
                            <button name="action" value="cancel" data-sdm-confirm data-confirmation-action="Cancel SDM" class="rounded-lg border border-rose-700 bg-white px-5 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:bg-gray-900 dark:text-rose-300 dark:hover:bg-rose-950/40">Cancel SDM</button>
                        @endunless
                        <button name="action" value="cancel_after_counselling" data-sdm-confirm data-confirmation-action="Cancel after counselling" class="rounded-lg bg-rose-700 px-5 py-2.5 text-sm font-semibold text-white">Cancel after counselling</button>
                    @endif
                @endif
            </div>
            <x-sdm-confirmation-preview :ask-for-cancellation-remarks="$isStationManagerConfirmation" />
        </form>
        @if($cmcRevertLabel)
            <x-memo-line-revert-form :memo="$memo" :label="$cmcRevertLabel" description="Return this SDM to the indicated recipient for rechecking." />
        @endif
        @if($lineReviewStage)
            <x-memo-line-revert-form :memo="$memo" />
        @endif
        @can('returnToLineManager', $memo)
            <x-memo-line-revert-form :memo="$memo" action="return_to_line" label="Revert to AM/Manager (Line)" description="Return this SDM to the AM/Manager (Line) who forwarded it." :has-cmc-attachments="$hasCmcReturnAttachments" />
        @endcan
        @can('returnToCmcManager', $memo)
            <x-memo-line-revert-form :memo="$memo" action="return_to_cmc_manager" label="Revert to AM/Manager CMC" description="Return this SDM to the AM/Manager CMC who forwarded it for review." />
        @endcan
        @can('returnToCmcTeamLead', $memo)
            <x-memo-line-revert-form :memo="$memo" action="return_to_cmc_sm" label="Revert to SM CMC" description="Return this SDM to the CMC SM who sent it for verification." />
        @endcan
        @if($currentStep->stage === \App\Enums\WorkflowStepType::StationManager)
            @can('reassignStationManager', $memo)
                <x-memo-handover-dialog
                    :modal-name="'handover-station-manager-'.$memo->id"
                    title="Handover pending SDM"
                    description="Select another active Station Manager to take over this pending SDM."
                    :action="route('sdm-memos.station-manager.update', $memo)"
                    field-name="station_manager_employee_number"
                    field-label="Handover to SM employee number"
                    :candidates="$stationManagerCandidates"
                    :show-trigger="false"
                />
            @endcan
        @endif
    </section>
@endcan

@if($showCmcStaffDetails && auth()->user()->can('assignCmcStaff', $memo))
    <div
        x-data="{ open: @js($errors->has('cmc_staff_id')) }"
        @open-reassign-cmc-modal.window="open = true"
        @keydown.escape.window="open = false"
        x-show="open"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4 backdrop-blur-xs"
        role="dialog"
        aria-modal="true"
        aria-labelledby="reassign-cmc-modal-title"
    >
        <!-- Backdrop click to close -->
        <div class="fixed inset-0" @click="open = false"></div>

        <!-- Modal Panel -->
        <div class="relative z-10 w-full max-w-md rounded-2xl border border-gray-200 bg-white p-6 shadow-xl dark:border-gray-700 dark:bg-gray-800">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h3 id="reassign-cmc-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white">
                        Reassign CMC Staff
                    </h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        Select another CMC staff member to handle this SDM.
                    </p>
                </div>
                <button
                    type="button"
                    @click="open = false"
                    class="rounded-lg p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-700 dark:hover:text-gray-200"
                    aria-label="Close modal"
                >
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" />
                    </svg>
                </button>
            </div>

            <form method="POST" action="{{ route('sdm-memos.cmc-assignment.update', $memo) }}" class="mt-5 flex flex-col gap-4">
                @csrf
                @method('PATCH')

                <div>
                    <x-input-label for="reassign_cmc_staff_id" value="Select CMC Staff" required/>
                    <select id="reassign_cmc_staff_id" name="cmc_staff_id" class="{{ $inputClass }}" required>
                        <option value="">Select CMC Staff</option>
                        @foreach($cmcStaffUsers as $cmcUser)
                            @continue($cmcUser->id === $memo->cmc_staff_id)
                            <option value="{{ $cmcUser->id }}" @selected((string) old('cmc_staff_id', $memo->cmc_staff_id) === (string) $cmcUser->id)>
                                {{ $cmcUser->name }}@if($cmcUser->employee_number) · {{ $cmcUser->employee_number }}@endif
                            </option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('cmc_staff_id')" class="mt-2"/>
                </div>

                <div class="mt-2 flex justify-end gap-3">
                    <button
                        type="button"
                        @click="open = false"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        Cancel
                    </button>
                    <button type="submit" class="rounded-lg bg-amber-600 px-5 py-2 text-sm font-semibold text-white hover:bg-amber-700">
                        Reassign staff
                    </button>
                </div>
            </form>
        </div>
    </div>
@endif


@if($approvedAssessment && ! $isLineManagerViewer)
    @php($objectionsByLetter = $memo->objections->keyBy('memo_penalty_letter_id'))
    <section id="penalty-letter" class="scroll-mt-20 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
        <h3 class="font-semibold">Penalty letter, objection, and deduction</h3>
        @if($memo->penaltyLetters->isNotEmpty())
            <div class="mt-4 flex flex-col gap-2">
                @foreach($memo->penaltyLetters as $letter)
                    <article class="flex flex-col gap-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-gray-900">
                        <a href="{{ route('sdm-memos.penalty-letter.download', [$memo, $letter]) }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Letter revision {{ $letter->revision }} issued {{ $letter->issued_at->format('d-m-Y') }} · objection due {{ $letter->objection_due_at->format('d-m-Y') }} · {{ $letter->is_current ? 'Current' : 'Superseded' }}</a>
                        @if(filled($letter->delivery_details))
                            <div>
                                <h4 class="font-semibold">Delivery details</h4>
                                <p class="whitespace-pre-wrap break-words">{{ $letter->delivery_details }}</p>
                            </div>
                        @endif
                        @if($objection = $objectionsByLetter->get($letter->id))
                            <div>
                                <h4 class="font-semibold">Objection remarks · {{ $objection->received_at->format('d-m-Y') }}</h4>
                                <p class="whitespace-pre-wrap break-words">{{ $objection->remarks }}</p>
                            </div>
                        @endif
                    </article>
                @endforeach
            </div>
        @endif
        @if($memo->status === \App\Enums\MemoStatus::PendingPenaltyLetter && auth()->user()->can(\App\Enums\UserPermission::ManagePenaltyLetters->value) && auth()->user()->can('manageCmcLifecycle', $memo))
            <form method="POST" enctype="multipart/form-data" action="{{ route('sdm-memos.penalty-letter.store', $memo) }}" class="mt-5 grid gap-4 md:grid-cols-2">
                @csrf
                <div>
                    <x-input-label value="Issue date" required/>
                    <input name="issued_at" type="date" class="{{ $inputClass }}" required>
                </div>
                <div>
                    <x-input-label value="Signed letter" required/>
                    <input name="letter" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" data-max-file-size="20971520" class="{{ $inputClass }} p-2" required>
                </div>
                <div class="md:col-span-2">
                    <x-input-label value="Delivery details" required/>
                    <textarea name="delivery_details" maxlength="5000" class="{{ $inputClass }}" required></textarea>
                </div>
                <button class="rounded-lg bg-emerald-700 px-5 py-2.5 font-semibold text-white md:col-span-2">Issue signed letter</button>
            </form>
        @endif
        @if($memo->status === \App\Enums\MemoStatus::ObjectionWindow && auth()->user()->can(\App\Enums\UserPermission::ManageObjections->value) && auth()->user()->can('manageCmcLifecycle', $memo))
            <div class="mt-5 grid gap-5 lg:grid-cols-2">
                <form method="POST" enctype="multipart/form-data" action="{{ route('sdm-memos.objection.store', $memo) }}" class="flex flex-col gap-4 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    @csrf
                    <h4 class="font-semibold">Record objection</h4>
                    <div>
                        <x-input-label value="Objection received date" required/>
                        <input name="received_at" type="date" min="{{ $memo->currentPenaltyLetter?->issued_at?->toDateString() }}" max="{{ $memo->currentPenaltyLetter?->objection_due_at?->toDateString() }}" class="{{ $inputClass }}" required>
                    </div>
                    <div>
                        <x-input-label value="Objection remarks" required/>
                        <x-remarks-input name="remarks" rows="3" class="{{ $inputClass }}" required />
                    </div>
                    <div>
                        <x-input-label value="Supporting attachment (optional)"/>
                        <input name="attachment" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" data-max-file-size="20971520" class="{{ $inputClass }} p-2"></div>
                        <button class="rounded-lg bg-amber-600 px-4 py-2 font-semibold text-white">Record and reassess</button>
                    </form>
                    <form method="POST" action="{{ route('sdm-memos.no-objection.store', $memo) }}" class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                        @csrf
                        <h4 class="font-semibold">No objection received</h4>
                        <p class="mt-2 text-sm text-gray-500">Available after {{ $memo->currentPenaltyLetter?->objection_due_at?->format('d-m-Y') }}.</p>
                        <button @disabled(! now()->startOfDay()->gt($memo->currentPenaltyLetter?->objection_due_at)) class="mt-3 rounded-lg bg-emerald-700 px-4 py-2 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">Confirm no objection</button>
                    </form>
                </div>
        @endif
        @if($memo->status === \App\Enums\MemoStatus::PendingDeduction && auth()->user()->can(\App\Enums\UserPermission::RecordDeductions->value) && auth()->user()->can('manageCmcLifecycle', $memo))
            <form method="POST" action="{{ route('sdm-memos.deduction.store', $memo) }}" class="mt-5 grid gap-4 md:grid-cols-2">
                @csrf
                <div>
                    <x-input-label value="Bill month" required/>
                    <input name="bill_month" type="month" class="{{ $inputClass }}" required>
                </div>
                <div>
                    <x-input-label value="Bill/reference number" required/>
                    <input name="bill_reference" maxlength="100" class="{{ $inputClass }}" required>
                </div>
                <div>
                    <x-input-label value="Deduction date" required/>
                    <input name="deducted_at" type="date" class="{{ $inputClass }}" required></div>
                <div>
                    <p class="text-sm font-medium text-gray-700 dark:text-gray-300">Approved amount</p>
                    <p class="mt-1 font-semibold tabular-nums">₹{{ \App\Support\WholeRupees::format($approvedTotal) }}</p>
                    <input type="hidden" name="amount" value="{{ $approvedTotal }}" data-min="0" data-equals="{{ $approvedTotal }}" required>
                </div>
                <button class="rounded-lg bg-emerald-700 px-5 py-2.5 font-semibold text-white md:col-span-2">Record deduction and close</button>
            </form>
        @endif
        @if($memo->deduction)
            <p class="mt-5 rounded-lg bg-emerald-50 p-4 text-sm text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">Deducted ₹{{ \App\Support\WholeRupees::format($memo->deduction->amount) }} against {{ $memo->deduction->bill_reference }} on {{ $memo->deduction->deducted_at->format('d-m-Y') }}. Case closed.</p>
        @endif
    </section>
@endif
