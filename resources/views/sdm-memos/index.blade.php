<x-app-layout title="Service Deficiency Memos">
    {{-- <x-slot name="header">
        <div class="flex items-center justify-between gap-4">
            <div>
                <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ match ($category) { 'pending_action' => 'Pending SDMs awaiting your action', 'urgent_pending_action' => 'Urgent SDMs awaiting your action', default => 'Service Deficiency Memos' } }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ in_array($category, ['pending_action', 'urgent_pending_action'], true) ? 'Only SDMs currently pending at your level, including handed-over assignments.' : 'Draft and submitted CFA/TVS records.' }}</p>
            </div>
            @unless($stationManagerStatusView)
                @can('create', \App\Models\ServiceDeficiencyMemo::class)
                    <a href="{{ route('sdm-memos.create') }}" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800">New memo</a>
                @endcan
            @endunless
        </div>
    </x-slot> --}}
    <div class="py-10"><div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        @php
            $showStatusColumn = ! in_array($category, ['pending', 'pending_action', 'urgent_pending_action'], true);
            $showHandoverRecipientColumn = $lineManagerStatusView && $category === 'transferred';
            $queueTab = $verificationTab ?? $receivedTab;
            $queueTabs = $verificationTab ? $verificationTabs : $receivedTabs;
            $queueTabParameter = $verificationTab ? 'verification_tab' : 'received_tab';
            $queueTabParameters = $queueTab ? [$queueTabParameter => $queueTab->value] : [];
            $canSeeAllSerials = auth()->user()->canAny([
                \App\Enums\UserPermission::ViewAllMemos->value,
                \App\Enums\UserPermission::ViewRoutedMemos->value,
            ]);
            $serialSuggestions = $memos->getCollection()
                ->filter(fn ($memo) => ($canSeeAllSerials || $memo->created_by === auth()->id()) && filled($memo->serial_number))
                ->mapWithKeys(fn ($memo) => [$memo->serial_number => $memo->serial_number]);
        @endphp
        @can(\App\Enums\UserPermission::ActOnRoutedMemos->value)
        <nav aria-label="SDM categories" class="mb-5 overflow-x-auto">
            <div @class([
                'inline-flex min-w-full gap-1 rounded-xl border border-gray-200 bg-gray-100 p-1 sm:min-w-0 dark:border-gray-700 dark:bg-gray-900',
                'flex-wrap' => count($memoCategoryTabs) > 3,
            ])>
                @foreach ($memoCategoryTabs as $tab)
                    @php
                        $tabIsActive = $category === $tab['category']
                            || ($tab['category'] === 'pending_action' && $category === 'urgent_pending_action');
                        $tabParameters = array_filter([
                            ...$filters,
                            'pending_stage' => $pendingStage?->value,
                            'category' => $tab['category'],
                        ], filled(...));
                    @endphp
                    <a
                        href="{{ route('sdm-memos.index', $tabParameters) }}"
                        @if($tabIsActive) aria-current="page" @endif
                        @class([
                            'flex-1 whitespace-nowrap rounded-lg px-4 py-2.5 text-center text-sm font-semibold transition focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 sm:flex-none dark:focus:ring-offset-gray-900',
                            'bg-white text-emerald-800 shadow-sm dark:bg-gray-800 dark:text-emerald-300' => $tabIsActive,
                            'text-gray-600 hover:bg-white/70 hover:text-gray-950 dark:text-gray-300 dark:hover:bg-gray-800/70 dark:hover:text-white' => ! $tabIsActive,
                        ])
                    >{{ $tab['label'] }}</a>
                @endforeach
            </div>
        </nav>
        @if($showSdmTypeTabs)
            <nav aria-label="Assignment by SDM type" class="mb-5 flex flex-wrap gap-2">
                @foreach ([null, ...$sdmTypes] as $type)
                    @php
                        $typeIsActive = ($filters['service_type'] ?? null) === $type?->value;
                        $typeParameters = array_filter([...$filters, 'pending_stage' => $pendingStage?->value, 'category' => $category, 'service_type' => $type?->value], filled(...));
                    @endphp
                    <a href="{{ route('sdm-memos.index', $typeParameters) }}"
                        @if($typeIsActive) aria-current="page" @endif
                        @class([
                            'rounded-lg border px-3 py-2 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500',
                            'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200' => $typeIsActive,
                            'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700' => ! $typeIsActive,
                        ])>{{ $type === \App\Enums\SdmType::Marshal ? $type->label() : ($type?->code() ?? 'All types') }}</a>
                @endforeach
            </nav>
        @endif
        @if($queueTab)
            <nav aria-label="{{ $verificationTab ? 'CMC verification queue' : 'SDMs received from Line Managers' }}" class="mb-5 flex flex-wrap gap-2">
                @foreach ($queueTabs as $tab)
                    <a
                        href="{{ route('sdm-memos.index', array_filter([...$filters, 'pending_stage' => $pendingStage?->value, 'category' => $category, $queueTabParameter => $tab->value], filled(...))) }}"
                        @if($queueTab === $tab) aria-current="page" @endif
                        @class([
                            'rounded-lg border px-4 py-2 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500',
                            'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200' => $queueTab === $tab,
                            'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700' => $queueTab !== $tab,
                        ])
                    >{{ $tab->label() }}</a>
                @endforeach
            </nav>
        @endif
        @endcan
        @if ($pendingStage)
            <div class="mb-5 flex flex-col gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 sm:flex-row sm:items-center sm:justify-between dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                <p><strong>Pending at {{ $pendingStage->levelLabel() }}:</strong> showing memos awaiting {{ $pendingStage->label() }} action.</p>
                <a href="{{ route('sdm-memos.index', array_filter([...$filters, 'category' => $category, ...$queueTabParameters], filled(...))) }}" class="shrink-0 font-bold text-amber-900 hover:underline dark:text-amber-200">Clear pending-stage filter</a>
            </div>
        @endif
        @unless($headerFilterTable)
        <form id="sdm-filter-form" method="GET" action="{{ route('sdm-memos.index') }}" class="mb-5 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
            @if ($category)
                <input type="hidden" name="category" value="{{ $category }}">
            @endif
            @if ($pendingStage)
                <input type="hidden" name="pending_stage" value="{{ $pendingStage->value }}">
            @endif

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <x-input-label for="service_type" value="SDM type" />
                    <select id="service_type" name="service_type" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                        <option value="">All types</option>
                        @foreach ($sdmTypes as $sdmType)
                            <option value="{{ $sdmType->value }}" @selected(($filters['service_type'] ?? '') === $sdmType->value)>{{ $sdmType->label() }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <x-input-label for="station_id" value="Station" />
                    <x-station-line-filter id="station_id" :stations="$stations" :line-code="$filters['line_code'] ?? ''" :station-id="$filters['station_id'] ?? ''" :show-name="true" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
                </div>

                <div>
                    <x-input-label for="line_code" value="Line" />
                    <select id="line_code" name="line_code" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                        <option value="">All lines</option>
                        @foreach ($lines as $line)
                            <option value="{{ $line->code }}" @selected(($filters['line_code'] ?? '') === $line->code)>{{ \App\Support\LineCode::display($line->code) }} · {{ $line->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <x-input-label for="incident_date" value="Incident date" />
                    <x-text-input id="incident_date" name="incident_date" type="date" :value="$filters['incident_date'] ?? ''" class="mt-1 block w-full" />
                    <x-input-error :messages="$errors->get('incident_date')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="incident_date_from" value="Incident date from" />
                    <x-text-input id="incident_date_from" name="incident_date_from" type="date" :value="$filters['incident_date_from'] ?? ''" class="mt-1 block w-full" />
                    <x-input-error :messages="$errors->get('incident_date_from')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="incident_date_to" value="Incident date to" />
                    <x-text-input id="incident_date_to" name="incident_date_to" type="date" :value="$filters['incident_date_to'] ?? ''" class="mt-1 block w-full" />
                    <x-input-error :messages="$errors->get('incident_date_to')" class="mt-2" />
                </div>

                <div>
                    <x-input-label for="status" value="Current status" />
                    <select id="status" name="status" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                        <option value="" @if($lineManagerStatusView) hidden @endif>{{ $lineManagerStatusView ? 'Current status' : 'All statuses' }}</option>
                        @foreach ($statuses as $status)
                            <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $lineManagerStatusView && $status instanceof \App\Enums\MemoStatus ? $status->lineManagerFilterLabel() : $status->label() }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="mt-4 flex flex-wrap justify-end gap-3">
                <a href="{{ route('sdm-memos.index', array_filter(['pending_stage' => $pendingStage?->value, 'category' => $category])) }}" class="inline-flex items-center justify-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Clear filters</a>
                <button type="submit" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white transition hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:focus:ring-offset-gray-900">Apply filters</button>
            </div>
        </form>
        @else
            <form id="sdm-filter-form" method="GET" action="{{ route('sdm-memos.index') }}">
                @if($category)<input type="hidden" name="category" value="{{ $category }}">@endif
                @if($queueTab)<input type="hidden" name="{{ $queueTabParameter }}" value="{{ $queueTab->value }}">@endif
                @if($showSdmTypeTabs && isset($filters['service_type']))<input type="hidden" name="service_type" value="{{ $filters['service_type'] }}">@endif
                @if($pendingStage)<input type="hidden" name="pending_stage" value="{{ $pendingStage->value }}">@endif
                @foreach(['incident_date_from', 'incident_date_to'] as $name)
                    @isset($filters[$name])<input type="hidden" name="{{ $name }}" value="{{ $filters[$name] }}">@endisset
                @endforeach
            </form>
        @endunless
        @php
            $bulkFormId = match (true) {
                $bulkLineManagerHandover => 'bulk-line-manager-handover-form',
                $bulkForwardLineReceipts => 'bulk-line-receipts-form',
                $bulkCmcStaffVerification => $bulkCmcActions->contains(['verify']) ? 'bulk-verify-form' : null,
                $bulkCmcActionsEnabled => 'bulk-cmc-form',
                default => null,
            };
            $bulkInitialAction = match (true) {
                $bulkLineManagerHandover => 'handover',
                $bulkCmcStaffVerification => 'verify',
                $cmcStaffAssignmentTab => 'assign',
                default => old('action', 'forward'),
            };
        @endphp
        @if($bulkFormId)
        <div
            x-data="{{ $bulkForwardLineReceipts ? 'bulkMemoSelection' : 'cmcMemoSelection' }}"
            @if($bulkForwardLineReceipts)
                data-destinations='@json($lineReceiptDestinations)'
            @else
                data-actions="{{ \Illuminate\Support\Js::encode($bulkLineManagerHandover ? $lineManagerHandoverActions : $bulkCmcActions) }}"
                data-initial-action="{{ $bulkInitialAction }}"
                data-selected="{{ \Illuminate\Support\Js::encode(old('memo_ids', [])) }}"
            @endif
            class="flex flex-col gap-4"
        >
            @if($bulkLineManagerHandover)
            <form id="bulk-line-manager-handover-form" method="POST" action="{{ route('sdm-memos.bulk-line-manager-handover') }}" class="flex flex-col gap-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
                @csrf
                <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                    <div class="w-full sm:max-w-md">
                        <x-employee-autocomplete
                            name="line_manager_employee_number"
                            label="Handover to AM/Manager (Line) employee number"
                            :candidates="$lineManagerHandoverCandidates"
                            :value="old('line_manager_employee_number')"
                        />
                    </div>
                    <button type="submit" disabled :disabled="selected.length === 0" class="rounded-lg bg-amber-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-amber-800 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:focus:ring-offset-gray-800">Handover selected SDMs</button>
                    <p class="text-sm text-gray-600 dark:text-gray-300" aria-live="polite"><span x-text="selected.length">0</span> selected</p>
                </div>
                <x-input-error :messages="$errors->get('line_manager_employee_number')" />
                <x-input-error :messages="array_merge($errors->get('memo_ids'), \Illuminate\Support\Arr::flatten($errors->get('memo_ids.*')))" />
            </form>
            @elseif($bulkForwardLineReceipts)
            <form id="bulk-line-receipts-form" method="POST" action="{{ route('sdm-memos.bulk-forward') }}" class="flex flex-wrap items-center gap-3 rounded-xl border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800">
                @csrf
                <input type="hidden" name="category" value="{{ $category }}">
                <input type="hidden" name="destination" value="{{ \App\Enums\WorkflowStepType::AmCmcToScrutiny->value }}">
                @foreach($filters as $filterName => $filterValue)
                    <input type="hidden" name="{{ $filterName }}" value="{{ $filterValue }}">
                @endforeach
                <button type="submit" disabled :disabled="selected.length === 0" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:opacity-50">Forward selected to SM/CMC</button>
                <p class="text-sm text-gray-600 dark:text-gray-300" x-show="selected.length > 0" x-cloak aria-live="polite"><span x-text="selected.length"></span> selected</p>
                <x-input-error :messages="$errors->get('memo_ids')" />
            </form>
            @elseif($bulkCmcStaffVerification)
            <form id="bulk-verify-form" method="POST" action="{{ route('sdm-memos.bulk-verify.store') }}" class="flex flex-wrap items-center gap-3 rounded-xl border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800">
                @csrf
                <input type="hidden" name="category" value="{{ $category }}">
                <button type="submit" disabled :disabled="selected.length === 0" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 disabled:cursor-not-allowed disabled:opacity-50">Verify and forward selected SDMs</button>
                <p class="text-sm text-gray-600 dark:text-gray-300" aria-live="polite"><span x-text="selected.length">0</span> selected</p>
            </form>
            @else
            <form id="bulk-cmc-form" method="POST" action="{{ route('sdm-memos.bulk-cmc-action') }}" @unless($cmcStaffAssignmentTab || $verificationTab) x-show="selected.length > 0" x-cloak @endunless class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 shadow-sm dark:border-emerald-900 dark:bg-emerald-950/40">
                @csrf
                @if($category)
                    <input type="hidden" name="category" value="{{ $category }}">
                @endif
                @if($cmcStaffAssignmentTab)
                    <input type="hidden" name="action" value="assign">
                    @isset($filters['service_type'])
                        <input type="hidden" name="service_type" value="{{ $filters['service_type'] }}">
                    @endisset
                @endif
                <div class="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
                    <div>
                        <p aria-live="polite" class="font-semibold text-emerald-950 dark:text-emerald-100"><span x-text="selected.length">0</span> selected</p>
                    </div>
                    <div @class([
                        'grid gap-3 sm:grid-cols-2 sm:items-end',
                        'xl:grid-cols-[minmax(13rem,1fr)_minmax(15rem,1fr)_auto]' => ! $cmcStaffAssignmentTab,
                    ])>
                        @unless($cmcStaffAssignmentTab)
                        <div>
                            <x-input-label for="bulk_cmc_action" value="Action" />
                            <select id="bulk_cmc_action" name="action" x-model="action" class="mt-1 block w-full rounded-lg border-emerald-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-emerald-800 dark:bg-gray-900 dark:text-gray-100">
                                @if($bulkAmCmcReview)
                                    <option value="forward">Send to DGM/CMC for approval</option>
                                    <option value="return">Revert to SM/CMC for rechecking</option>
                                @else
                                    <option value="forward">Forward to AM/Manager CMC</option>
                                    <option value="return">Revert for rechecking</option>
                                @endif
                            </select>
                        </div>
                        @endunless
                        @if($cmcStaffAssignmentTab)
                        <div x-show="action === 'assign'">
                            <x-input-label for="bulk_cmc_staff_id" value="CMC staff" />
                            <select id="bulk_cmc_staff_id" name="cmc_staff_id" :required="action === 'assign'" :disabled="action !== 'assign'" class="mt-1 block w-full rounded-lg border-emerald-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-emerald-800 dark:bg-gray-900 dark:text-gray-100">
                                <option value="">Select CMC staff</option>
                                @foreach($cmcStaffUsers as $cmcUser)<option value="{{ $cmcUser->id }}" @selected(old('cmc_staff_id') == $cmcUser->id)>{{ $cmcUser->name }} · {{ $cmcUser->employee_number }}</option>@endforeach
                            </select>
                        </div>
                        @endif
                        @unless($cmcStaffAssignmentTab)
                        <div x-show="action === 'return'" x-cloak>
                            <x-input-label for="bulk_cmc_remarks" value="Reason for rechecking (required)" />
                            <x-remarks-input as="input" id="bulk_cmc_remarks" name="remarks" :value="old('remarks')" ::required="action === 'return'" ::disabled="action !== 'return'" class="mt-1 block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" />
                        </div>
                        @endunless
                        <button type="submit" disabled :disabled="selected.length === 0" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">{{ $cmcStaffAssignmentTab ? 'Assign' : 'Apply action' }}</button>
                    </div>
                </div>
                @error('action')<p class="mt-3 text-sm font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                @error('memo_ids')<p class="mt-3 text-sm font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                @error('cmc_staff_id')<p class="mt-3 text-sm font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                @error('remarks')<p class="mt-3 text-sm font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
            </form>
            @endif
        @endif
        <x-scrollable-table label="SDM list">
                <table data-server-paginated x-ref="table" class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-900">
                        <tr><x-table-serial-heading />
                            @if($bulkFormId)
                                <th scope="col" class="whitespace-nowrap px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <label class="inline-flex items-center gap-2 normal-case tracking-normal">
                                        <input type="checkbox" :checked="allPageSelected" :disabled="availableIds().length === 0" @change="togglePage($event.target.checked)" class="rounded border-gray-300 text-emerald-700 focus:ring-emerald-500">
                                        <span>Select All</span>
                                    </label>
                                </th>
                            @endif
                            @foreach(array_filter(['SDM serial number', 'SDM type', 'SDM deficiency', 'Line', 'Station', 'Incident date', 'Submitted on', $showHandoverRecipientColumn ? 'Handed over to' : null, $showStatusColumn ? 'Current status' : null, 'Last Updated On', $showActionColumn ? 'Action' : null]) as $heading)
                                @if($cmcSdmTable && $heading === 'Incident date')
                                    <x-cmc-sdm-operator-headings :options="$operatorFilterOptions" :filters="$filters" :only="['staff_name', 'employee_number']" />
                                    <th scope="col" class="whitespace-nowrap px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Cash mismatch</th>
                                @endif
                                @if($cmcSdmTable && $heading === 'Submitted on')
                                    <x-cmc-sdm-assessment-headings :options="$assessmentFilterOptions" :filters="$filters" form="sdm-filter-form" />
                                @endif
                                <th scope="col" class="whitespace-nowrap px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    @if($dateColumn = ['Incident date' => 'incident_date', 'Submitted on' => 'submitted_at', 'Last Updated On' => 'updated_at'][$heading] ?? null)
                                        <x-table-date-sort :column="$dateColumn" :label="$heading" />
                                    @endif
                                    @if($heading === 'SDM serial number')
                                        {{ $heading }}
                                        <x-sdm-serial-search form="sdm-filter-form" :suggestions="$serialSuggestions" />
                                    @elseif($headerFilterTable || $heading === 'SDM deficiency')
                                        @switch($heading)
                                            @case('SDM type')
                                                @if($showSdmTypeTabs)
                                                    {{ $heading }}
                                                    @break
                                                @endif
                                                <x-column-filter-dropdown label="SDM type" :active="filled($filters['service_type'] ?? null)">
                                                    <select x-ref="picker" data-filter-picker form="sdm-filter-form" name="service_type" aria-label="Filter by SDM type" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                                                        <option value="">All types</option>
                                                        @foreach($sdmTypes as $sdmType)<option value="{{ $sdmType->value }}" data-search-label="{{ $sdmType->label() }}" @selected(($filters['service_type'] ?? '') === $sdmType->value)>{{ $sdmType->code() }}</option>@endforeach
                                                    </select>
                                                </x-column-filter-dropdown>
                                                @break
                                            @case('SDM deficiency')
                                                <x-sdm-deficiency-column-filter :options="$deficiencyOptions" :selected="$filters['deficiency_type'] ?? null" />
                                                @break
                                            @case('Line')
                                                <x-column-filter-dropdown label="Line" :active="filled($filters['line_code'] ?? null)">
                                                    <select x-ref="picker" data-filter-picker form="sdm-filter-form" name="line_code" aria-label="Filter by line" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                                                        <option value="">All lines</option>
                                                        @foreach($lines as $line)
                                                            <option value="{{ $line->code }}" data-search-label="{{ $line->name }}" data-option-detail="{{ $line->name }}" @selected(($filters['line_code'] ?? '') === $line->code)>{{ \App\Support\LineCode::display($line->code) }}</option>
                                                        @endforeach
                                                    </select>
                                                </x-column-filter-dropdown>
                                                @break
                                            @case('Station')
                                                <x-column-filter-dropdown label="Station" :active="filled($filters['station_id'] ?? null)" width="w-96">
                                                    <x-station-line-filter x-ref="picker" data-filter-picker form="sdm-filter-form" name="station_id" :stations="$stations" :line-code="$filters['line_code'] ?? ''" :station-id="$filters['station_id'] ?? ''" aria-label="Filter by station" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" />
                                                </x-column-filter-dropdown>
                                                @break
                                            @case('Incident date')
                                                <x-column-filter-dropdown label="Incident date" :active="filled($filters['incident_date'] ?? null)">
                                                    <x-sdm-date-suggestions :dates="$memos->pluck('incident_date')" from="incident_date" />
                                                    <input x-ref="picker" data-filter-picker form="sdm-filter-form" name="incident_date" type="date" value="{{ $filters['incident_date'] ?? '' }}" aria-label="Filter by incident date" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                                                </x-column-filter-dropdown>
                                                @break
                                            @case('Submitted on')
                                                <x-column-filter-dropdown label="Submitted on" :active="filled($filters['submitted_date_from'] ?? null) || filled($filters['submitted_date_to'] ?? null)">
                                                    <x-sdm-date-suggestions :dates="$memos->pluck('submitted_at')" from="submitted_date_from" to="submitted_date_to" />
                                                    <fieldset aria-label="Submitted date range" class="grid gap-3">
                                                        <label class="grid min-w-0 gap-1 text-xs font-semibold text-gray-600 dark:text-gray-300">From<input form="sdm-filter-form" name="submitted_date_from" type="date" value="{{ $filters['submitted_date_from'] ?? '' }}" aria-label="Submitted from" class="block min-w-0 w-full rounded-md border-gray-300 text-sm font-normal dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"></label>
                                                        <label class="grid min-w-0 gap-1 text-xs font-semibold text-gray-600 dark:text-gray-300">Till<input form="sdm-filter-form" name="submitted_date_to" type="date" value="{{ $filters['submitted_date_to'] ?? '' }}" aria-label="Submitted till" class="block min-w-0 w-full rounded-md border-gray-300 text-sm font-normal dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"></label>
                                                    </fieldset>
                                                    <button form="sdm-filter-form" type="submit" class="mt-3 w-full rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Apply date range</button>
                                                </x-column-filter-dropdown>
                                                @break
                                            @case('Current status')
                                                <x-column-filter-dropdown label="Current status" :active="filled($filters['status'] ?? null)">
                                                    <select id="status" x-ref="picker" data-filter-picker form="sdm-filter-form" name="status" aria-label="Filter by status" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"><option value="" @if($lineManagerStatusView) hidden @endif>{{ $lineManagerStatusView ? 'Current status' : 'All statuses' }}</option>@foreach($statuses as $status)<option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $lineManagerStatusView && $status instanceof \App\Enums\MemoStatus ? $status->lineManagerFilterLabel() : $status->label() }}</option>@endforeach</select>
                                                </x-column-filter-dropdown>
                                                @break
                                            @default
                                                {{ $heading }}
                                        @endswitch
                                    @else
                                        {{ $heading }}
                                    @endif
                                </th>
                                @if($cmcSdmTable && $heading === 'SDM type')
                                    <x-cmc-sdm-operator-headings :options="$operatorFilterOptions" :filters="$filters" :only="['contractor_name']" />
                                @endif
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                        @forelse($memos as $memo)
                            @php
                                $highlightedProposal = \App\Support\CmcSdmTableRow::highlightedProposal($memo);
                                $statusLabel = $memo->revertedStageLabel(auth()->user()) ?? match (true) {
                                    $lineManagerStatusView => $memo->lineManagerStatusLabel(),
                                    $stationManagerStatusView => $memo->stationManagerListStatusLabel(),
                                    default => $memo->cancellationLabel()
                                        ?? ($memo->currentWorkflowStep?->stage?->label()
                                            ? 'With '.$memo->currentWorkflowStep->stage->label()
                                            : ($memo->current_stage?->label()
                                                ? 'With '.$memo->current_stage->label()
                                                : str($memo->status->value)->headline())),
                                };
                                $isDirectCancellationStage = $memo->workflow_version >= 2
                                    ? $memo->currentWorkflowStep?->stage === \App\Enums\WorkflowStepType::LineReview
                                    : $memo->current_stage === \App\Enums\WorkflowStage::LineManager;
                                $canSeeSerial = $canSeeAllSerials || $memo->created_by === auth()->id();
                            @endphp
                            <tr class="align-top" @if($highlightedProposal) data-cmc-proposal="{{ $highlightedProposal }}" @endif><x-table-serial-cell :number="$memos->firstItem() + $loop->index" />
                                @if($bulkFormId)
                                    <td class="whitespace-nowrap px-5 py-4">
                                        @if($bulkLineManagerHandover ? $lineManagerHandoverActions->get($memo->id) : (! $bulkCmcStaffVerification || $bulkCmcActions->get($memo->id)))
                                        <label class="inline-flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                                            <input
                                                form="{{ $bulkFormId }}"
                                                type="checkbox"
                                                name="memo_ids[]"
                                                value="{{ $memo->id }}"
                                                x-model="selected"
                                                :disabled="!isAvailable('{{ $memo->id }}')"
                                                class="rounded border-gray-300 text-emerald-700 focus:ring-emerald-500"
                                            >
                                            <span class="sr-only">Select {{ $memo->serial_number }}</span>
                                        </label>
                                        @endif
                                    </td>
                                @endif
                                <td class="min-w-64 px-5 py-4 text-sm font-semibold text-gray-900 dark:text-gray-100">
                                    @if($canSeeSerial && $memo->serial_number)
                                        <div class="flex flex-col items-start gap-2">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <a
                                                    href="{{ $memo->status === \App\Enums\MemoStatus::Draft ? route('sdm-memos.edit', $memo) : route('sdm-memos.show', $memo) }}"
                                                    aria-label="Open SDM {{ $memo->serial_number }}"
                                                    class="inline-flex items-center gap-2 text-emerald-700 transition hover:underline focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:text-emerald-400 dark:focus:ring-offset-gray-900"
                                                >{{ $memo->serial_number }}</a>
                                                <x-memo-priority :memo="$memo" />
                                            </div>
                                            @if(($stationManagerStatusView || $lineManagerStatusView) && $memo->hasPendingStationManagerCancellationRequest())
                                                <span class="inline-flex rounded-full bg-orange-100 px-2.5 py-1 text-xs font-semibold text-orange-900 dark:bg-orange-950 dark:text-orange-200">Cancellation requested by SM</span>
                                            @endif
                                            <x-memo-revert-remarks :memo="$memo" />
                                        </div>
                                    @elseif(auth()->user()->hasRole(\App\Enums\UserRole::CmcStaff) && $memo->status === \App\Enums\MemoStatus::Draft && auth()->user()->can('update', $memo))
                                        <a href="{{ route('sdm-memos.edit', $memo) }}" class="font-semibold text-emerald-700 hover:underline focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:text-emerald-400">Edit draft</a>
                                    @else
                                        <div class="flex items-center gap-2">
                                            <span>—</span>
                                            @if($stationManagerStatusView)
                                                <x-memo-priority :memo="$memo" />
                                            @endif
                                        </div>
                                    @endif
                                    <x-cmc-proposal-label :proposal="$highlightedProposal" />
                                </td>
                                <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ $memo->service_type->code() }}</td>
                                @if($cmcSdmTable)
                                    <td class="min-w-40 px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ filled($memo->contractor_name) ? $memo->contractor_name : '—' }}</td>
                                @endif
                                <td class="min-w-64 px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ $memo->deficiencyLabels()->join(', ') ?: '—' }}</td>
                                <td class="whitespace-nowrap px-5 py-4 text-sm font-medium text-gray-900 dark:text-gray-100">
                                    {{ \App\Support\LineCode::display($memo->line_code) ?: ($memo->line_name ?: '—') }}
                                </td>
                                <td class="min-w-40 px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ $memo->station_name ?: '—' }}</td>
                                @if($cmcSdmTable)
                                    @foreach(['staff_name', 'employee_number'] as $column)
                                        <td class="min-w-40 px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ filled($memo->{$column}) ? $memo->{$column} : '—' }}</td>
                                    @endforeach
                                    <td class="px-5 py-4 text-sm text-gray-600 dark:text-gray-300"><x-cmc-cash-mismatch :amounts="\App\Support\CmcSdmTableRow::cashMismatch($memo)" /></td>
                                @endif
                                <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ \App\Support\IncidentDateTime::format($memo->incident_date, $memo->incident_time, 'd-m-Y') ?? '—' }}</td>
                                @if($cmcSdmTable)
                                    <x-cmc-sdm-assessment-cells :row="\App\Support\CmcSdmTableRow::fromMemo($memo)" />
                                @endif
                                <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ $memo->submitted_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                @if($showHandoverRecipientColumn)
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600 dark:text-gray-300">
                                        <span class="block font-medium">{{ $lineManagerHandoverRecipients->get($memo->id)['name'] ?? '—' }}</span>
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $lineManagerHandoverRecipients->get($memo->id)['employee_number'] ?? '—' }}</span>
                                    </td>
                                @endif
                                @if($showStatusColumn)
                                <td class="whitespace-nowrap px-5 py-4">
                                    <span @class([
                                        'inline-flex rounded-full px-2.5 py-1 text-xs font-semibold',
                                        'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200' => $memo->status === \App\Enums\MemoStatus::Draft || in_array($statusLabel, ['Pending (at SM level)', 'Cancellation requested'], true),
                                        'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-200' => str_starts_with($statusLabel, 'Cancelled'),
                                        'bg-cyan-100 text-cyan-800 dark:bg-cyan-950 dark:text-cyan-200' => $statusLabel === 'Forwarded to AM',
                                        'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200' => $memo->status !== \App\Enums\MemoStatus::Draft && ! str_starts_with($statusLabel, 'Cancelled') && ! in_array($statusLabel, ['Pending (at SM level)', 'Cancellation requested', 'Forwarded to AM'], true),
                                    ])>{{ $statusLabel }}</span>
                                </td>
                                @endif
                                <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600 dark:text-gray-300">{{ $memo->updated_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                @if($showActionColumn)
                                    <td class="min-w-52 px-5 py-4">
                                        {{-- <div class="flex items-start justify-end gap-3">
                                            @if($cmcTeamLeadTable && $memo->currentWorkflowStep?->assigned_to === auth()->id() && $memo->currentWorkflowStep?->decision === 'pending')
                                                @if($memo->currentWorkflowStep->stage === \App\Enums\WorkflowStepType::CmcAssignment)
                                                    <details class="relative"><summary class="cursor-pointer list-none font-semibold text-amber-700 hover:underline dark:text-amber-300">Assign to CMC staff</summary><form method="POST" action="{{ route('sdm-memos.workflow.store', $memo) }}" class="absolute right-0 z-10 mt-2 flex w-64 flex-col gap-2 rounded-xl border border-gray-200 bg-white p-3 shadow-xl dark:border-gray-700 dark:bg-gray-900">@csrf<input type="hidden" name="action" value="assign"><select name="cmc_staff_id" required class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800">@foreach($cmcStaffUsers as $cmcUser)<option value="{{ $cmcUser->id }}">{{ $cmcUser->name }} · {{ $cmcUser->employee_number }}</option>@endforeach</select><button class="rounded-lg bg-emerald-700 px-3 py-2 text-sm font-semibold text-white">Assign</button></form></details>
                                                @elseif($memo->currentWorkflowStep->stage === \App\Enums\WorkflowStepType::CmcVerification)
                                                    <form method="POST" action="{{ route('sdm-memos.workflow.store', $memo) }}">@csrf<input type="hidden" name="action" value="forward"><button class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Forward to AM/Manager CMC</button></form>
                                                @endif
                                            @endif
                                            @can('returnFromCmc', $memo)
                                                @php($cmcRevertLabel = $memo->latestCompletedCmcStaffStep ? 'Revert to CMC Staff' : 'Revert to AM/AM/Manager CMC')
                                                <details class="relative"><summary class="cursor-pointer list-none font-semibold text-amber-700 hover:underline dark:text-amber-300">{{ $cmcRevertLabel }}</summary><form method="POST" action="{{ route('sdm-memos.workflow.store', $memo) }}" class="absolute right-0 z-10 mt-2 flex w-72 flex-col gap-2 rounded-xl border border-gray-200 bg-white p-3 shadow-xl dark:border-gray-700 dark:bg-gray-900">@csrf<input type="hidden" name="action" value="return"><x-remarks-input as="input" name="remarks" required placeholder="Reason for rechecking" class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800" /><button class="rounded-lg bg-amber-600 px-3 py-2 text-sm font-semibold text-white">Revert</button></form></details>
                                            @endcan
                                            @can('delete', $memo)
                                                <form method="POST" action="{{ route('sdm-memos.destroy', $memo) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="font-semibold text-rose-700 hover:underline dark:text-rose-400">Cancel</button>
                                                </form>
                                            @else
                                                @can('act', $memo)
                                                    @if($isDirectCancellationStage)
                                                        @unless(auth()->user()->hasRole(\App\Enums\UserRole::AssistantManager->value))
                                                            <x-memo-cancellation-dialog :memo="$memo" action="cancel" />
                                                        @endunless
                                                        <x-memo-cancellation-dialog :memo="$memo" action="cancel_after_counselling" />
                                                    @endif
                                                @endcan
                                            @endcan
                                        </div> --}}
                                        <div class="flex items-start justify-end gap-3">
                                            @can('markUrgent', $memo)
                                                <form method="POST" action="{{ route('sdm-memos.mark-urgent', $memo) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <button type="submit" class="font-semibold text-amber-700 hover:underline dark:text-amber-400">Mark urgent</button>
                                                </form>
                                            @endcan
                                            @if($cmcTeamLeadTable && $memo->currentWorkflowStep?->assigned_to === auth()->id() && $memo->currentWorkflowStep?->decision === 'pending')
                                                @if($memo->currentWorkflowStep->stage === \App\Enums\WorkflowStepType::CmcAssignment)
                                                    <details class="relative"><summary class="cursor-pointer list-none font-semibold text-amber-700 hover:underline dark:text-amber-300">Assign to CMC staff</summary><form method="POST" action="{{ route('sdm-memos.workflow.store', $memo) }}" class="absolute right-0 z-10 mt-2 flex w-64 flex-col gap-2 rounded-xl border border-gray-200 bg-white p-3 shadow-xl dark:border-gray-700 dark:bg-gray-900">@csrf<input type="hidden" name="action" value="assign"><select name="cmc_staff_id" required class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800">@foreach($cmcStaffUsers as $cmcUser)<option value="{{ $cmcUser->id }}">{{ $cmcUser->name }} · {{ $cmcUser->employee_number }}</option>@endforeach</select><button class="rounded-lg bg-emerald-700 px-3 py-2 text-sm font-semibold text-white">Assign</button></form></details>
                                                @elseif($memo->currentWorkflowStep->stage === \App\Enums\WorkflowStepType::CmcVerification)
                                                    <form method="POST" action="{{ route('sdm-memos.workflow.store', $memo) }}">@csrf<input type="hidden" name="action" value="forward"><button class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Forward to AM/Manager CMC</button></form>
                                                @endif
                                            @endif
                                            @can('returnToLineManager', $memo)
                                                <x-memo-revert-menu :memo="$memo" action="return_to_line" label="Revert to AM/Manager (Line)" :has-cmc-attachments="$cmcReturnAttachments[$memo->id] ?? false" />
                                            @endcan
                                            @can('returnToCmcManager', $memo)
                                                <x-memo-revert-menu :memo="$memo" action="return_to_cmc_manager" label="Revert to AM/Manager CMC" />
                                            @endcan
                                            @can('returnFromCmc', $memo)
                                                <x-memo-revert-menu :memo="$memo" action="return" label="Revert to CMC Staff" />
                                            @endcan
                                            @can('delete', $memo)
                                                <form method="POST" action="{{ route('sdm-memos.destroy', $memo) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="font-semibold text-rose-700 hover:underline dark:text-rose-400">Cancel</button>
                                                </form>
                                            @else
                                                @can('act', $memo)
                                                    @if($isDirectCancellationStage)
                                                        @unless(auth()->user()->hasRole(\App\Enums\UserRole::AssistantManager->value))
                                                            <x-memo-cancellation-dialog :memo="$memo" action="cancel" />
                                                        @endunless
                                                        <x-memo-cancellation-dialog :memo="$memo" action="cancel_after_counselling" />
                                                    @endif
                                                @endcan
                                            @endcan
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ 9 + ($showStatusColumn ? 1 : 0) + ($showHandoverRecipientColumn ? 1 : 0) + ($cmcSdmTable ? 8 : 0) + ($showActionColumn ? 1 : 0) + ($bulkFormId ? 1 : 0) }}" class="px-5 py-12 text-center text-gray-500 dark:text-gray-400">{{ isset($filters['serial_number']) ? 'No SDM found in this list' : match ($category) { 'pending', 'pending_action' => 'No memos are currently pending with you.', 'urgent_pending_action' => 'No urgent memos are currently pending with you.', 'transferred' => $lineManagerStatusView ? 'No SDMs have been handed over to or by you.' : 'No transferred memos are currently pending with you.', default => 'No memos match the selected filters.' } }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
        </x-scrollable-table>
        <div class="mt-5">{{ $memos->links() }}</div>
        @if($bulkFormId)
        </div>
        @endif
    </div></div>
</x-app-layout>
