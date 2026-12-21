<x-app-layout :title="'SDM'">
    {{-- <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">SDM</h2>
            @if($memo->submitted_at && filled($memo->serial_number))
                <p class="text-sm font-semibold text-gray-700 dark:text-gray-200">SDM Serial Number: {{ $memo->serial_number }}</p>
            @endif
            <p class="text-sm text-gray-500">{{ $memo->service_type->code() }} · {{ $memoStatusLabel }}</p>
        </div>
    </x-slot> --}}
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="text-xl font-semibold text-gray-900 dark:text-white">SDM</h2>
                    <x-memo-priority :memo="$memo" />
                </div>
                @if($memo->submitted_at && filled($memo->serial_number))
                    <p class="text-sm font-semibold text-gray-700 dark:text-gray-200">SDM Serial Number: {{ $memo->serial_number }}</p>
                @endif
                <p class="text-sm text-gray-500">{{ $memo->service_type->code() }} · {{ $memoStatusLabel }}</p>
            </div>

            @if($memo->workflow_version >= 2)
                <button
                    type="button"
                    x-data
                    x-on:click="$dispatch('open-modal', 'case-timeline-modal-{{ $memo->id }}')"
                    class="inline-flex items-center gap-2 rounded-lg border border-emerald-700 bg-white px-4 py-2 text-sm font-semibold text-emerald-700 shadow-sm hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:bg-gray-800 dark:text-emerald-300 dark:hover:bg-emerald-950"
                >
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm.75-13a.75.75 0 0 0-1.5 0v5c0 .414.336.75.75.75h4a.75.75 0 0 0 0-1.5h-3.25V5Z" clip-rule="evenodd" />
                    </svg>
                    Case timeline
                </button>
            @endif
        </div>
    </x-slot>


    <div class="py-10">
        @php
            $isStationManagerViewer = auth()->user()->hasRole(\App\Enums\UserRole::StationManager->value);
        @endphp
        <div class="mx-auto flex max-w-5xl flex-col gap-6 px-4 sm:px-6 lg:px-8">
            @unless(auth()->user()->isStationController())
                <x-memo-revert-remarks :memo="$memo" />
            @endunless
            @if($showStaffRecallWarning)
                <div role="alert" class="flex flex-col gap-1 rounded-lg border border-amber-300 bg-amber-50 p-4 text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
                    <p class="font-semibold">Staff is already recalled</p>
                    <p class="text-sm">A recall for this staff member has already been approved by Dy. HOD/CMC.</p>
                </div>
            @endif
            {{-- @can('viewEmployeeHistory', \App\Models\ServiceDeficiencyMemo::class)
                <div class="flex justify-end">
                    <a href="{{ route('sdm-memos.employee-history', $memo) }}" class="rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:text-emerald-300 dark:hover:bg-emerald-950">View employee history</a>
                </div>
            @endcan --}}
            @php
                $canViewHistory = auth()->user()->can('viewEmployeeHistory', \App\Models\ServiceDeficiencyMemo::class);
                $hasCmcStaffBox = ! empty($showCmcStaffDetails) && $memo->status !== \App\Enums\MemoStatus::Cancelled;
                $canReassignCmcStaff = auth()->user()->can('assignCmcStaff', $memo);
            @endphp

            @if($canViewHistory || $hasCmcStaffBox)
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        @if($hasCmcStaffBox)
                            @if($canReassignCmcStaff)
                                <button
                                    type="button"
                                    x-data
                                    @click="$dispatch('open-reassign-cmc-modal')"
                                    title="Click to reassign CMC staff"
                                    class="group flex items-center gap-2.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3.5 py-2 text-left text-sm shadow-sm transition hover:border-indigo-400 hover:bg-indigo-100 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-indigo-800 dark:bg-indigo-950/60 dark:hover:border-indigo-600 dark:hover:bg-indigo-900/70"
                                >
                                    <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-white dark:bg-indigo-500">
                                        <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path d="M10 8a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM3.465 14.493a1.23 1.23 0 0 0 .41 1.412A9.957 9.957 0 0 0 10 18c2.31 0 4.438-.784 6.131-2.1.43-.333.604-.903.408-1.41a7.002 7.002 0 0 0-13.074.003Z" />
                                        </svg>
                                    </span>

                                    <span class="flex flex-wrap items-baseline gap-x-1.5">
                                        <span class="text-xs font-semibold uppercase tracking-wide text-indigo-700 dark:text-indigo-300">
                                            <strong>CMC Staff : </strong>
                                        </span>
                                        <span class="font-bold text-indigo-950 dark:text-white">
                                            {{ $memo->cmcStaff?->name ?? 'Not assigned yet' }}
                                        </span>
                                        @if($memo->cmcStaff?->employee_number)
                                            <span class="text-xs font-medium text-indigo-600 dark:text-indigo-300">
                                                ({{ $memo->cmcStaff->employee_number }})
                                            </span>
                                        @endif
                                    </span>

                                    <span class="ml-1 inline-flex items-center gap-1 rounded-md bg-indigo-600/10 px-2 py-0.5 text-xs font-semibold text-indigo-700 group-hover:bg-indigo-600 group-hover:text-white dark:bg-indigo-400/10 dark:text-indigo-300 dark:group-hover:bg-indigo-500 dark:group-hover:text-white">
                                        Reassign
                                    </span>
                                </button>
                            @else
                                <div class="flex items-center gap-2.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3.5 py-2 text-sm shadow-sm dark:border-indigo-800 dark:bg-indigo-950/60">
                                    <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-600 text-white dark:bg-indigo-500">
                                        <svg class="h-3.5 w-3.5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                            <path d="M10 8a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM3.465 14.493a1.23 1.23 0 0 0 .41 1.412A9.957 9.957 0 0 0 10 18c2.31 0 4.438-.784 6.131-2.1.43-.333.604-.903.408-1.41a7.002 7.002 0 0 0-13.074.003Z" />
                                        </svg>
                                    </span>

                                    <div class="flex flex-wrap items-baseline gap-x-1.5">
                                        <span class="text-xs font-semibold uppercase tracking-wide text-indigo-700 dark:text-indigo-300">
                                            CMC Staff:
                                        </span>
                                        <span class="font-bold text-indigo-950 dark:text-white">
                                            {{ $memo->cmcStaff?->name ?? 'Not assigned yet' }}
                                        </span>
                                        @if($memo->cmcStaff?->employee_number)
                                            <span class="text-xs font-medium text-indigo-600 dark:text-indigo-300">
                                                ({{ $memo->cmcStaff->employee_number }})
                                            </span>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        @endif
                    </div>

                    <div>
                        @if($canViewHistory)
                            <a href="{{ route('sdm-memos.employee-history', $memo) }}" class="inline-block rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:text-emerald-300 dark:hover:bg-emerald-950">
                                View employee history
                            </a>
                        @endif
                    </div>
                </div>
            @endif

            @if(! $isLineManagerViewer && ! $isStationViewer && $memo->cancellationLabel())
                <div class="rounded-lg border border-rose-200 bg-rose-50 p-4 font-semibold text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">{{ $memo->cancellationLabel() }}</div>
            @endif
            @can('update', $memo)
                @unless($isStationManagerViewer && auth()->user()->can('act', $memo))
                    <div class="flex justify-end"><a href="{{ route('sdm-memos.edit', $memo) }}" class="rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-700 dark:text-emerald-300">Edit SDM</a></div>
                @endunless
            @endcan
            @can('reassignStationManager', $memo)
                @unless($isStationManagerViewer)
                    <section class="rounded-2xl border border-amber-200 bg-amber-50 p-6 shadow-sm dark:border-amber-900 dark:bg-amber-950/40">
                        <h3 class="font-semibold text-amber-950 dark:text-amber-100">Change forwarded SM</h3>
                        <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">You can change the Station Manager while the SDM is pending with the assigned SM, provided they have not opened it.</p>
                        <form method="POST" action="{{ route('sdm-memos.station-manager.update', $memo) }}" class="mt-5 flex flex-col gap-4">
                            @csrf
                            @method('PATCH')
                            <x-employee-autocomplete
                                name="station_manager_employee_number"
                                label="New SM employee number"
                                :candidates="$stationManagerCandidates"
                                :value="old('station_manager_employee_number')"
                            />
                            <x-input-error :messages="$errors->get('station_manager_employee_number')"/>
                            <div class="flex justify-end">
                                <button type="submit" class="rounded-lg bg-amber-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-amber-800 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 dark:focus:ring-offset-gray-900">Change SM</button>
                            </div>
                        </form>
                    </section>
                @endunless
            @endcan
            @can('handoverLineManager', $memo)
                <x-memo-handover-dialog
                    :modal-name="'handover-line-manager-'.$memo->id"
                    title="Handover pending SDM to another AM/Manager (Line)"
                    description="Select another active AM/Manager (Line) to take over this pending SDM."
                    :action="route('sdm-memos.line-manager.update', $memo)"
                    field-name="line_manager_employee_number"
                    field-label="Handover to AM/Manager (Line) employee number"
                    :candidates="$lineManagerHandoverCandidates"
                />
            @endcan
            @can('reassignCmcTeamLead', $memo)
                <section class="rounded-2xl border border-amber-200 bg-amber-50 p-6 shadow-sm dark:border-amber-900 dark:bg-amber-950/40">
                    <h3 class="font-semibold text-amber-950 dark:text-amber-100">Re-send to another SM/CMC</h3>
                    <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">The SDM is still pending with {{ $memo->currentWorkflowStep->assigned_name }}. Select another active SM/CMC to receive it.</p>
                    <form method="POST" action="{{ route('sdm-memos.cmc-team-lead.update', $memo) }}" class="mt-5 grid gap-4 sm:grid-cols-[1fr_auto] sm:items-end">
                        @csrf
                        @method('PATCH')
                        <div>
                            <x-input-label for="cmc_team_lead_id" value="New SM/CMC" required/>
                            <select id="cmc_team_lead_id" name="cmc_team_lead_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100" required>
                                <option value="">Select SM/CMC</option>
                                @foreach($cmcTeamLeadCandidates as $cmcTeamLead)
                                    <option value="{{ $cmcTeamLead->id }}" @selected((string) old('cmc_team_lead_id') === (string) $cmcTeamLead->id)>{{ $cmcTeamLead->name }}@if($cmcTeamLead->employee_number) · {{ $cmcTeamLead->employee_number }}@endif</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('cmc_team_lead_id')" class="mt-2"/>
                        </div>
                        <button type="submit" class="rounded-lg bg-amber-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-amber-800 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 dark:focus:ring-offset-gray-900">Re-send SDM</button>
                    </form>
                </section>
            @endcan
            <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <dl class="grid gap-5 md:grid-cols-3">
                    @foreach([
                        'Line'=>collect([\App\Support\LineCode::display($memo->line_code), $memo->line_name])->filter()->join(', '),
                        'Station'=>$memo->station_name,
                        'Contractor'=>$memo->contractor_name,
                        'SDM Type'=>$memo->service_type->label(),
                        // 'Contract'=>$memo->serviceContract?->contract_number,
                        'Incident date'=>$memo->incident_date?->format('d-m-Y'),
                        'Incident time (IST)'=>filled($memo->incident_time) ? substr($memo->incident_time, 0, 5) : null,
                        'Outsourced Staff Name'=>$memo->staff_name,
                        'Employee number'=>$memo->employee_number,
                        // 'Staff mobile'=>$memo->staffAcknowledgement?->mobile_number,
                        'Created by'=>$memo->creator->name,
                        'Submitted At'=>$memo->submitted_at?->format('d-m-Y H:i')
                        ] as $label=>$value)
                        <div>
                            <dt class="text-xs font-semibold uppercase text-gray-500">{{ $label }}</dt>
                            <dd class="mt-1 whitespace-pre-wrap break-words text-gray-900 dark:text-white">{{ filled($value) ? $value : '—' }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if(filled($memo->sm_remarks) && $memo->wasCreatedByStationController())
                    <dl class="mt-5">
                        <dt id="sm-remarks-heading" class="text-xs font-semibold text-gray-600 dark:text-gray-300">SM remarks</dt>
                        <dd class="mt-1 whitespace-pre-wrap break-words text-gray-900 dark:text-white">{{ $memo->sm_remarks }}</dd>
                    </dl>
                @endif
            </section>
            <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="font-semibold text-gray-900 dark:text-white">Deficiencies</h3>
                <div class="mt-4 flex flex-col gap-4">
                    @foreach($memo->deficiencies as $deficiency)
                        <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-900">
                            <strong>{{ $deficiencyLabels[$deficiency->type->value] }}</strong>
                            @if($deficiency->type === \App\Enums\DeficiencyType::Overcharging && $deficiency->overcharge_amount !== null)
                                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Overcharged amount: ₹{{ number_format((float) $deficiency->overcharge_amount, 2) }}</p>
                            @endif
                            @if($deficiency->type === \App\Enums\DeficiencyType::ShortDeployment && $deficiency->shortfall_count !== null)
                                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Staff short by: {{ $deficiency->shortfall_count }}</p>
                            @endif
                            @if($deficiency->type === \App\Enums\DeficiencyType::ShortDeployment && $deficiency->number_of_days !== null)
                                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Number of days: {{ $deficiency->number_of_days }}</p>
                            @endif
                            @if(filled($deficiency->remarks))
                                <p class="mt-2 whitespace-pre-wrap break-words text-sm text-gray-600 dark:text-gray-300">{{ $deficiency->remarks }}</p>
                            @endif
                            @if($deficiency->lateReporting)
                                <p class="mt-2 text-sm text-gray-600">Booked {{ $deficiency->lateReporting->booked_shift_from }}–{{ $deficiency->lateReporting->booked_shift_to }}, actual {{ $deficiency->lateReporting->actual_reporting_time }}</p>
                                <p class="mt-1 text-sm font-semibold text-amber-700 dark:text-amber-300">Delay: {{ $deficiency->lateReporting->delayLabel() }}</p>
                            @endif
                        </div>
                    @endforeach
                    @if(filled($memo->station_record_brief_remarks))
                        <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-900">
                            <strong>Remarks</strong>
                            <p class="mt-2 whitespace-pre-wrap break-words text-sm text-gray-600 dark:text-gray-300">{{ $memo->station_record_brief_remarks }}</p>
                        </div>
                    @endif
                </div>
            </section>
            @if($memo->publicComplaint)
                <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h3 class="font-semibold">Public complaint</h3>
                    <p class="mt-2">{{ $memo->publicComplaint->complaint_serial_number }} · {{ $memo->publicComplaint->station_name }}</p>
                    @if(filled($memo->publicComplaint->remarks))
                        <p class="mt-2 whitespace-pre-wrap break-words text-sm text-gray-600 dark:text-gray-300">{{ $memo->publicComplaint->remarks }}</p>
                    @endif
                </section>
            @endif
            @if($memo->cashCheck)
                <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h3 class="font-semibold">TOM / CCC cash check</h3>
                    <dl class="mt-4 grid gap-4 md:grid-cols-2">
                        @foreach([
                            'TOM/CCC number'=>$memo->cashCheck->tom_ccc_number,
                            'End-of-shift receipt number'=>$memo->cashCheck->end_of_shift_receipt_number,
                            'Date'=>$memo->cashCheck->checked_at?->format('d-m-Y'),
                            'Time of check'=>$memo->cashCheck->checked_at?->format('H:i'),
                            'Excess amount'=>$memo->cashCheck->excess_amount,
                            'Short amount'=>$memo->cashCheck->short_amount,
                            'Hidden cash amount'=>$memo->cashCheck->hidden_cash_amount,
                            'Checking official name'=>$memo->cashCheck->checking_official_name,
                            'Checking official designation'=>$memo->cashCheck->checking_official_designation,
                            'Checking official employee number'=>$memo->cashCheck->checking_official_employee_number,
                            'Cash-check remarks'=>$memo->cashCheck->remarks] as $label=>$value)
                            <div>
                                <dt class="text-xs uppercase text-gray-500">{{ $label }}</dt>
                                <dd class="whitespace-pre-wrap break-words">{{ filled($value) ? $value : '—' }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </section>
            @endif
            @if($memo->attachments->isNotEmpty() || $sharedCmcApprovalAttachments->isNotEmpty() || auth()->user()->can('uploadAttachments', $memo))
                <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h3 class="font-semibold">Attachments</h3>
                    <div class="mt-3 flex flex-col gap-2">
                        @foreach($memo->attachments as $attachment)
                            <a class="text-emerald-700 hover:underline" href="{{ route('sdm-memos.attachments.download',[$memo,$attachment]) }}">{{ $attachment->original_name }}</a>
                        @endforeach
                        @foreach($sharedCmcApprovalAttachments as $attachment)
                            <a class="text-emerald-700 hover:underline" href="{{ route('sdm-memos.workflow-evidence.download', [$memo, $attachment]) }}">{{ $attachment->original_name }}</a>
                        @endforeach
                    </div>
                    @can('uploadAttachments', $memo)
                        <form method="POST" action="{{ route('sdm-memos.attachments.store', $memo) }}" enctype="multipart/form-data" class="mt-4 flex flex-col gap-3">
                            @csrf
                            <div>
                                <x-input-label for="review-attachments" value="Upload supporting documents" />
                                <input id="review-attachments" type="file" name="attachments[]" multiple required accept=".pdf,.jpg,.jpeg,.png" aria-describedby="review-attachments-help" class="mt-2 block w-full text-sm text-gray-700 file:mr-4 file:rounded-md file:border-0 file:bg-emerald-50 file:px-4 file:py-2 file:font-semibold file:text-emerald-700 dark:text-gray-200 dark:file:bg-emerald-950 dark:file:text-emerald-300" />
                                <p id="review-attachments-help" class="mt-2 text-sm text-gray-500 dark:text-gray-400">PDF, JPG or PNG, up to 10 MB each. Maximum five attachments per SDM, including existing documents. Uploading saves documents to this SDM without forwarding it.</p>
                                <x-input-error :messages="$errors->get('attachments')" class="mt-2" />
                                @foreach($errors->get('attachments.*') as $messages)
                                    <x-input-error :messages="$messages" class="mt-2" />
                                @endforeach
                            </div>
                            <div><x-primary-button>Upload documents</x-primary-button></div>
                        </form>
                    @endcan
                </section>
            @endif
            @if($memo->workflow_version >= 2)
                @include('sdm-memos.partials.penalty-workflow')
            @elseif($memo->submitted_at)
                @include('sdm-memos.partials.remarks')
                <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                    <h3 class="font-semibold text-gray-900 dark:text-white">Approval history</h3>
                    <ol class="mt-4 flex flex-col gap-4">
                        <li class="rounded-lg bg-gray-50 p-4 dark:bg-gray-900">
                            <p class="font-semibold">Submitted by {{ $memo->creator->name }}</p>
                            <p class="text-sm text-gray-500">{{ $memo->submitted_at->format('d-m-Y H:i') }}</p>
                        </li>
                        @foreach($legacyTimelineEntries as $entry)
                            @if($entry['handover'] !== null)
                                <x-memo-timeline-handover :handover="$entry['handover']" />
                                @continue(true)
                            @endif
                            @php
                                $approval = $entry['step'];
                            @endphp
                            <li class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="font-semibold text-gray-900 dark:text-white">{{ $approval->role->label() }}</p>
                                    <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $approval->decision === 'rejected' ? 'bg-rose-100 text-rose-800' : ($approval->decision === 'approved' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800') }}">{{ $approval->decision === 'approved' ? ($approval->role === \App\Enums\WorkflowStage::DeputyGeneralManager ? 'Approved' : 'Forwarded') : str($approval->decision)->headline() }}</span>
                                </div>
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Assigned to {{ $approval->assigned_name }}
                                    @if($approval->assigned_employee_number) · {{ $approval->assigned_employee_number }}@endif
                                </p>
                                @if($approval->acted_at)
                                    <p class="mt-1 text-sm text-gray-500">Acted by {{ $approval->signer_name }} on {{ $approval->acted_at->format('d-m-Y H:i') }}</p>
                                @endif
                                @if(filled($approval->remarks))
                                    <p class="mt-2 whitespace-pre-wrap break-words text-sm">{{ $approval->remarks }}</p>
                                @endif
                                @if($approval->attachments->isNotEmpty())
                                    <div class="mt-2 flex flex-col gap-1">
                                        @foreach($approval->attachments as $evidence)
                                            <a class="text-sm font-semibold text-emerald-700 hover:underline" href="{{ route('sdm-memos.workflow-evidence.download', [$memo, $evidence]) }}">{{ $evidence->original_name }}</a>
                                        @endforeach
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif
            @can('act', $memo)
                @if($memo->workflow_version < 2)
                <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-6 dark:border-emerald-900 dark:bg-emerald-950">
                    @php
                        $isLegacyStationManagerConfirmation = $memo->current_stage === \App\Enums\WorkflowStage::StationManager;
                        $isLegacyLineManagerConfirmation = $memo->current_stage === \App\Enums\WorkflowStage::LineManager;
                        $legacyProposedTotal = $memo->assessments->last()?->proposed_total;
                        $legacyConfirmationPreview = $memoConfirmationPreview;
                        $legacyConfirmationFields = [
                            [
                                'label' => 'Forward to',
                                ...($isLegacyStationManagerConfirmation
                                    ? ['name' => 'forward_to_employee_number']
                                    : ['value' => $forwardingRecipient ?: '—']),
                                'actions' => ['forward', 'request_cancellation'],
                            ],
                            ...($memo->current_stage === \App\Enums\WorkflowStage::LineManager
                                ? [['label' => 'Proposed penalty amount', 'value' => $legacyProposedTotal === null ? '—' : '₹'.\App\Support\WholeRupees::format($legacyProposedTotal)]]
                                : []),
                            ...($isLegacyStationManagerConfirmation ? [] : [['label' => 'Remarks', 'name' => 'remarks']]),
                        ];
                    @endphp
                    <h3 class="font-semibold text-emerald-950 dark:text-emerald-100">Action required: {{ $memo->currentWorkflowStageLabel(auth()->user()) }}</h3>
                    <form
                        method="POST"
                        enctype="multipart/form-data"
                        action="{{ route('sdm-memos.workflow.store', $memo) }}"
                        class="mt-4 flex flex-col gap-4"
                        x-data="sdmActionForm"
                        @submit="requestSdmConfirmation($event)"
                        data-confirmation-show-action="{{ $isLegacyStationManagerConfirmation || $isLegacyLineManagerConfirmation ? 'false' : 'true' }}"
                        data-confirmation-layout="{{ $isLegacyLineManagerConfirmation ? 'line-manager' : ($isLegacyStationManagerConfirmation ? 'station-manager' : 'default') }}"
                        data-confirmation-preview="{{ json_encode($legacyConfirmationPreview) }}"
                        data-confirmation-fields="{{ json_encode($legacyConfirmationFields) }}"
                    >
                        @csrf
                        <div>
                            <x-input-label
                                for="remarks"
                                :value="match ($memo->current_stage) {
                                    \App\Enums\WorkflowStage::StationManager => 'Remarks (optional)',
                                    \App\Enums\WorkflowStage::LineManager => 'Counselling remarks (mandatory for cancellation)',
                                    default => 'Remarks (mandatory for cancellation)',
                                }"
                                :required="$memo->current_stage !== \App\Enums\WorkflowStage::StationManager"
                            />
                            <x-remarks-input id="remarks" name="remarks" rows="4" class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-white" :value="$isLegacyStationManagerConfirmation && old('action') === 'request_cancellation' ? '' : old('remarks')" />
                            <x-input-error :messages="$errors->get('remarks')" class="mt-2"/>
                        </div>
                        @if($memo->current_stage === \App\Enums\WorkflowStage::StationManager)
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
                        <div>
                            <x-input-label for="evidence" value="Supporting evidence (optional)"/>
                            <input id="evidence" name="evidence[]" type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" class="mt-1 block w-full text-sm">
                            <x-input-error :messages="$errors->get('evidence')" class="mt-2"/>
                        </div>
                        <div class="flex flex-wrap justify-end gap-3">
                            @if($memo->current_stage === \App\Enums\WorkflowStage::LineManager)
                                <x-memo-revert-button :memo="$memo" />
                            @endif
                            @can('returnToLineManager', $memo)
                                <x-memo-revert-button :memo="$memo" action="return_to_line" label="Revert to AM/Manager (Line)" />
                            @endcan
                            @if($memo->current_stage === \App\Enums\WorkflowStage::DeputyGeneralManager)
                                <button name="action" value="approve" data-sdm-confirm data-confirmation-action="Approve SDM" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">Approve SDM</button>
                            @else
                                <button name="action" value="forward" data-sdm-confirm data-confirmation-action="Forward SDM" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white">{{ auth()->user()->hasRole(\App\Enums\UserRole::ManagerOperations->value) ? 'Forward to SM CMC' : 'Verify and forward' }}</button>
                                @if($memo->current_stage === \App\Enums\WorkflowStage::StationManager)
                                    <button name="action" value="request_cancellation" data-sdm-confirm data-confirmation-action="Request cancellation" class="rounded-lg border border-rose-600 px-5 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-500 dark:text-rose-300 dark:hover:bg-rose-950/40">Request for cancellation</button>
                                    <x-memo-station-manager-actions :memo="$memo" />
                                @endif
                            @endif
                            @if($memo->current_stage === \App\Enums\WorkflowStage::LineManager)
                                @unless(auth()->user()->hasRole(\App\Enums\UserRole::AssistantManager->value))
                                    <button name="action" value="cancel" data-sdm-confirm data-confirmation-action="Cancel SDM" class="rounded-lg border border-rose-700 bg-white px-5 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:bg-gray-900 dark:text-rose-300 dark:hover:bg-rose-950/40">Cancel SDM</button>
                                @endunless
                                <button name="action" value="cancel_after_counselling" data-sdm-confirm data-confirmation-action="Cancel after counselling" class="rounded-lg bg-rose-700 px-5 py-2.5 text-sm font-semibold text-white">Cancel after counselling</button>
                            @elseif($memo->current_stage !== \App\Enums\WorkflowStage::StationManager)
                                <button name="action" value="cancel" data-sdm-confirm data-confirmation-action="Cancel SDM" class="rounded-lg bg-rose-700 px-5 py-2.5 text-sm font-semibold text-white">Cancel SDM</button>
                            @endif
                        </div>
                        <x-sdm-confirmation-preview :ask-for-cancellation-remarks="$isLegacyStationManagerConfirmation" />
                    </form>
                    @if($memo->current_stage === \App\Enums\WorkflowStage::LineManager)
                        <x-memo-line-revert-form :memo="$memo" />
                    @endif
                    @can('returnToLineManager', $memo)
                        <x-memo-line-revert-form :memo="$memo" action="return_to_line" label="Revert to AM/Manager (Line)" description="Return this SDM to the AM/Manager (Line) who forwarded it." :has-cmc-attachments="$hasCmcReturnAttachments" />
                    @endcan
                    @if($isLegacyStationManagerConfirmation)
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
                @endif
            @endcan
        </div>
    </div>
</x-app-layout>
