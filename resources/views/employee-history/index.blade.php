<x-app-layout title="Employee history">
    {{-- <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-900 dark:text-white">Employee history</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">SDMs and imported historical records by employee or contractor agency.</p>
    </x-slot> --}}

    <div class="mx-auto flex max-w-7xl flex-col gap-6 px-4 py-8 sm:px-6 lg:px-8">
        @if($memo)
            <section class="flex flex-col gap-3 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 class="font-semibold text-gray-900 dark:text-white">{{ $memo->staff_name ?: 'Employee' }} · {{ $memo->employee_number ?: 'No employee number' }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ $memo->contractor_name ?: 'Contractor' }} · Current SDM excluded from these results.</p>
                <a href="{{ route('employee-history.index', $filters) }}" class="w-fit text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Search employee history</a>
            </section>
        @else
            <form method="GET" action="{{ route('employee-history.index') }}"
                x-data="employeeHistorySearch(@js(route('employee-history.employee-numbers')))"
                data-contractor-id="{{ $filters['contractor_id'] ?? '' }}" data-employee-number="{{ $filters['employee_number'] ?? '' }}"
                class="grid gap-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm lg:grid-cols-[1fr_1fr_auto] lg:items-start dark:border-gray-700 dark:bg-gray-800">
                @if(filled($filters['serial_number'] ?? null))<input type="hidden" name="serial_number" value="{{ $filters['serial_number'] }}">@endif
                <div>
                    <x-input-label for="contractor_id" value="Contractor agency" />
                    <select id="contractor_id" name="contractor_id" x-model="contractorId" :required="!employeeNumber.trim()"
                        @change="clearSuggestions(); suggest()" aria-describedby="history-search-help"
                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                        <option value="">All agencies</option>
                        @foreach($contractors as $contractor)
                            <option value="{{ $contractor->id }}" @selected((string) ($filters['contractor_id'] ?? '') === (string) $contractor->id)>{{ $contractor->name }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('contractor_id')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="employee_number" value="Employee number" />
                    <x-text-input id="employee_number" name="employee_number" :value="$filters['employee_number'] ?? ''" maxlength="100"
                        x-model="employeeNumber" ::required="!contractorId" @input="clearSuggestions()" @input.debounce.250ms="suggest()"
                        list="history-employee-numbers" autocomplete="off" class="mt-1 block w-full" aria-describedby="employee-number-help history-search-help" />
                    <datalist id="history-employee-numbers">
                        <template x-for="number in suggestions" :key="number"><option :value="number"></option></template>
                    </datalist>
                    <p id="employee-number-help" class="mt-2 text-xs text-gray-500 dark:text-gray-400">Type to see suggestions. Search with the complete employee number, including leading zeros.</p>
                    <x-input-error :messages="$errors->get('employee_number')" class="mt-2" />
                </div>
                <div class="flex gap-3 lg:pt-6">
                    <x-primary-button>Search history</x-primary-button>
                    <a href="{{ route('employee-history.index') }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-gray-600 hover:underline dark:text-gray-300">Reset</a>
                </div>
                {{-- <p id="history-search-help" class="text-xs text-gray-500 lg:col-span-3 dark:text-gray-400">Select a contractor or enter an employee number. Use both to narrow the search.</p> --}}
            </form>
        @endif

        @if(isset($report))
            @include('employee-history.working-record')
        @elseif($memos === null)
            <p class="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
                {{ $memo ? 'This SDM has no contractor or employee number. Use the employee history search to find records.' : 'Select a contractor or enter an employee number to see their history.' }}
            </p>
        @else
            @php($cmcSdmHeadings = ['SDM Serial Number', 'SDM Type', 'SDM Deficiency', 'Line', 'Station', 'Incident Date'])
            <div class="flex flex-wrap items-center justify-between gap-3 text-sm text-gray-600 dark:text-gray-300">
                {{-- <p>
                    @if(filled($filters['employee_number'] ?? null))Employee number: <strong>{{ $filters['employee_number'] }}</strong>.@endif
                    {{ filled($filters['contractor_id'] ?? null) ? 'Records for the selected contractor agency.' : 'Records across all contractor agencies.' }} Draft SDMs are excluded.
                </p> --}}
                @if(! $memo && filled($filters['contractor_id'] ?? null) && filled($filters['employee_number'] ?? null))
                    <a href="{{ route('employee-history.index', $filters) }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-300">View working record</a>
                @endif
            </div>
            <section class="flex flex-col gap-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <h3 id="live-history-heading" class="font-semibold text-gray-900 dark:text-white">SDM records ({{ $memos->total() }})</h3>
                <div class="overflow-x-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500" role="region" aria-labelledby="live-history-heading" tabindex="0">
                    <table data-server-paginated class="min-w-full text-left text-sm text-gray-700 dark:text-gray-200">
                        <caption class="sr-only">SDM records, {{ app(\App\Support\TableDateSorting::class)->column === 'incident_date' && app(\App\Support\TableDateSorting::class)->direction === 'asc' ? 'oldest' : 'most recent' }} incident first</caption>
                        <thead class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-gray-700 dark:text-gray-400">
                            <tr><x-table-serial-heading />
                                @foreach ($cmcSdmHeadings as $heading)
                                    <th scope="col" class="whitespace-nowrap px-3 py-3">
                                        {{ $heading }}
                                        @if($heading === 'Incident Date')<x-table-date-sort column="incident_date" :label="$heading" />@endif
                                        @if($heading === 'SDM Serial Number')<x-sdm-serial-search />@endif
                                    </th>
                                @endforeach
                                <x-cmc-sdm-assessment-headings :options="$assessmentFilterOptions['live'] ?? []" :filters="$filters" />
                                <th scope="col" class="whitespace-nowrap px-3 py-3">Employee</th>
                                <th scope="col" class="whitespace-nowrap px-3 py-3">Status</th>
                                <th scope="col" class="whitespace-nowrap px-3 py-3">Assessment status</th>
                                @unless($memo)<th scope="col" class="whitespace-nowrap px-3 py-3">Contractor agency</th>@endunless
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse($memos as $record)
                                @php($highlightedProposal = \App\Support\CmcSdmTableRow::highlightedProposal($record))
                                <tr @if($highlightedProposal) data-cmc-proposal="{{ $highlightedProposal }}" @endif><x-table-serial-cell :number="$memos->firstItem() + $loop->index" />
                                    @php($row = \App\Support\CmcSdmTableRow::fromMemo($record))
                                    <td class="whitespace-nowrap px-3 py-4 align-top">
                                        <a href="{{ route('sdm-memos.show', $record) }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-300">{{ $row['serial_number'] ?? 'SDM #'.$record->id }}</a>
                                        <x-cmc-proposal-label :proposal="$highlightedProposal" />
                                    </td>
                                    <td class="px-3 py-4 align-top">{{ $row['service'] ?? '—' }}</td>
                                    <td class="min-w-56 px-3 py-4 align-top" data-export-value="{{ $row['deficiency'] ?? '—' }}"><x-sdm-deficiency-list :labels="$row['deficiency_labels']" /></td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">{{ $row['line'] ?? '—' }}</td>
                                    <td class="px-3 py-4 align-top">{{ $row['station'] ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">{{ $row['incident_date'] ?? '—' }}</td>
                                    <x-cmc-sdm-assessment-cells :row="$row" />
                                    <td class="whitespace-nowrap px-3 py-4 align-top">
                                        {{ $record->staff_name ?: '—' }}
                                        @if(! $memo && filled($record->contractor_id) && filled($record->employee_number))
                                            <a href="{{ route('employee-history.index', ['contractor_id' => $record->contractor_id, 'employee_number' => $record->employee_number]) }}" class="block font-semibold text-emerald-700 hover:underline dark:text-emerald-300">{{ $record->employee_number }}</a>
                                        @endif
                                    </td>
                                    <td class="px-3 py-4 align-top">{{ $record->status->label() }}</td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">
                                        {{ $record->latestAssessment ? str($record->latestAssessment->status)->headline() : 'No assessment recorded' }}
                                    </td>
                                    @unless($memo)<td class="px-3 py-4 align-top">{{ $record->contractor?->name ?: $record->contractor_name ?: '—' }}</td>@endunless
                                </tr>
                            @empty
                                <tr><td colspan="{{ $memo ? 14 : 15 }}" class="px-3 py-6 text-gray-500 dark:text-gray-400">{{ filled($filters['serial_number'] ?? null) ? 'No SDM found in this list' : 'No SDM records found.' }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $memos->links() }}
            </section>

            <section class="flex flex-col gap-4 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div><h3 id="imported-history-heading" class="font-semibold text-gray-900 dark:text-white">Imported historical records ({{ $historicalRecords->total() }})</h3><p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Values retained from historical imports.</p></div>
                <div class="overflow-x-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500" role="region" aria-labelledby="imported-history-heading" tabindex="0">
                    <table data-server-paginated class="min-w-full text-left text-sm text-gray-700 dark:text-gray-200">
                        <caption class="sr-only">Imported employee records, {{ app(\App\Support\TableDateSorting::class)->column === 'incident_date' && app(\App\Support\TableDateSorting::class)->direction === 'asc' ? 'oldest' : 'most recent' }} incident first</caption>
                        <thead class="border-b border-gray-200 text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400">
                            <tr><x-table-serial-heading />
                                @foreach($cmcSdmHeadings as $heading)
                                    <th scope="col" class="whitespace-nowrap px-3 py-3">
                                        {{ $heading }}
                                        @if($heading === 'Incident Date')<x-table-date-sort column="incident_date" :label="$heading" />@endif
                                        @if($heading === 'SDM Serial Number')<x-sdm-serial-search />@endif
                                    </th>
                                @endforeach
                                <x-cmc-sdm-assessment-headings :options="$assessmentFilterOptions['imported'] ?? []" :filters="$filters" />
                                <th scope="col" class="px-3 py-3">SNO</th>
                                <th scope="col" class="whitespace-nowrap px-3 py-3">ON DUTY STAFF</th>
                                <th scope="col" class="whitespace-nowrap px-3 py-3">FILE NO</th>
                                <th scope="col" class="whitespace-nowrap px-3 py-3">Aadhar Number</th>
                                <th scope="col" class="whitespace-nowrap px-3 py-3">C&amp;P No</th>
                                @unless($memo)<th scope="col" class="whitespace-nowrap px-3 py-3">Contractor agency</th>@endunless
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse($historicalRecords as $record)
                                <tr><x-table-serial-cell :number="$historicalRecords->firstItem() + $loop->index" />
                                    @php($row = \App\Support\CmcSdmTableRow::fromHistorical($record))
                                    <td class="whitespace-nowrap px-3 py-4 align-top font-semibold">{{ $row['serial_number'] ?? '—' }}</td>
                                    <td class="px-3 py-4 align-top">{{ $row['service'] ?? '—' }}</td>
                                    <td class="min-w-56 px-3 py-4 align-top" data-export-value="{{ $row['deficiency'] ?? '—' }}"><x-sdm-deficiency-list :labels="$row['deficiency']" class="max-w-xs" /></td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">{{ $row['line'] ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">{{ $row['station'] ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">{{ $row['incident_date'] ?? '—' }}</td>
                                    <x-cmc-sdm-assessment-cells :row="$row" />
                                    <td class="px-3 py-4 align-top tabular-nums">{{ $historicalRecords->firstItem() + $loop->index }}</td>
                                    <td class="px-3 py-4 align-top">{{ $record->employee_name ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">
                                        @if(! $memo && filled($record->employee_number))
                                            <a href="{{ route('employee-history.index', ['contractor_id' => $record->contractor_id, 'employee_number' => $record->employee_number]) }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-300">{{ $record->employee_number }}</a>
                                        @else
                                            {{ $record->employee_number ?? '—' }}
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-4 align-top">{{ $record->masked_aadhaar ?? '—' }}</td>
                                    <td class="px-3 py-4 align-top">{{ $record->cp_number ?? '—' }}</td>
                                    @unless($memo)<td class="px-3 py-4 align-top">{{ $record->contractor?->name ?? '—' }}</td>@endunless
                                </tr>
                            @empty
                                <tr><td colspan="{{ $memo ? 16 : 17 }}" class="px-3 py-6 text-gray-500 dark:text-gray-400">{{ filled($filters['serial_number'] ?? null) ? 'No SDM found in this list' : 'No imported records found.' }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $historicalRecords->links() }}
            </section>
        @endif
    </div>
</x-app-layout>
