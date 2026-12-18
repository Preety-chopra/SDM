@php
    $initialEntries = old('entries', $report->exists ? $report->entries->map(fn ($entry) => [
        ...$entry->only(['station_id', 'check_type', 'tom_number', 'operator_name', 'employee_number', 'employer', 'eos_number', 'cash_as_per_eos', 'actual_cash', 'hidden_amount', 'overcharge_amount', 'aft_remarks', 'cash_deposit_at_station']),
        'line_id' => $entry->station?->line_id ?? $lines->firstWhere('code', $entry->line_code)?->id,
        'check_date' => $entry->check_date?->toDateString(), 'check_time' => substr((string) $entry->check_time, 0, 5),
    ])->all() : []);
    $stationOptions = $stations
        ->sortBy(fn ($station) => $station->sequence_no ?? PHP_INT_MAX)
        ->values()
        ->map(fn ($station) => ['id' => $station->id, 'line_id' => $station->line_id, 'code' => $station->code, 'name' => $station->name, 'line_code' => $station->operationalLineCode(), 'label' => $station->code.' · '.$station->name]);
    $lineOptions = $lines->map->only(['id', 'code', 'name']);
    $cellClass = 'border-b border-r border-gray-200 px-3 py-3 dark:border-gray-700';
    $inputClass = 'block h-10 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100';
@endphp
<x-app-layout title="AFT Cash Check Report">
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div><p class="text-xs font-semibold uppercase tracking-widest text-emerald-700 dark:text-emerald-400">Anti Fraud Team</p><h1 class="mt-1 text-xl font-bold text-gray-900 dark:text-white">{{ $report->exists ? 'Edit '.$report->report_number : 'AFT Cash Check Report' }}</h1></div>
            <a href="{{ route('aft-cash-check-reports.index') }}" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-400">View reports</a>
        </div>
    </x-slot>
    <div class="py-8"><div class="mx-auto flex w-full min-w-0 flex-col gap-5 px-4 sm:px-6 lg:px-8">
        <x-auth-session-status :status="session('status')" />
        <x-input-error :messages="$errors->all()" />
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm leading-6 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100">
            Enter values directly in the table, with one row for each cash check. Use Tab to move between cells and scroll horizontally for more columns. Save an unfinished report as a draft, or complete the starred fields and submit it to Dy. HOD/AFT. Difference, status and cash deposit are calculated automatically. CMC remarks, cumulative negative points and penalty amounts will be completed by CMC Staff during review.
        </div>
        <form method="POST" action="{{ $report->exists ? route('aft-cash-check-reports.update', $report) : route('aft-cash-check-reports.store') }}" x-data="aftCashCheckForm" data-entries="{{ json_encode($initialEntries) }}" data-stations="{{ $stationOptions->toJson() }}" data-lines="{{ $lineOptions->toJson() }}" data-operator-url="{{ route('aft-cash-check-reports.operator-suggestions') }}" data-today="{{ now()->toDateString() }}" class="flex flex-col gap-5">
            @csrf
            @if($report->exists) @method('PUT') @endif
            <noscript><p class="rounded-lg border border-amber-300 p-4 text-sm text-amber-900 dark:text-amber-200">Enable JavaScript to add and edit cash-check rows.</p></noscript>
            <x-scrollable-table label="Cash-check entry table">
                <table x-ref="table" class="relative w-full border-separate border-spacing-0 text-left text-sm">
                    <caption class="sr-only">Enter one cash check per row. Starred columns are required on submission.</caption>
                    <thead class="bg-gray-50 text-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        <tr>
                            <th scope="col" class="sticky left-0 z-10 min-w-16 border-b border-r border-gray-200 bg-gray-50 px-3 py-3 text-center font-semibold dark:border-gray-700 dark:bg-gray-900">S/No.</th>
                            @foreach([
                                ['Date', true], ['Line', true], ['Station', true], ['Type of check', true],
                                ['TOM No.', true], ['Employee ID', true], ['Name of operator', true],
                                ['DMRC / Contractor', true], ['EOS No.', false], ['Cash as per EOS', true],
                                ['Actual cash', true], ['Diff. amount', false], ['Status', false],
                                ['Hidden amount', false], ['Overcharge amount', false],
                                ['Cash deposit at station earnings', false], ['AFT remarks', false],
                            ] as [$heading, $required])
                                <th scope="col" class="border-b border-r border-gray-200 px-3 py-3 font-semibold dark:border-gray-700">
                                    {{ $heading }} @if($required)<span aria-hidden="true" class="text-red-600 dark:text-red-400">*</span><span class="sr-only"> (required on submission)</span>@endif
                                    @if($heading === 'Date')<x-table-date-sort column="check_date" label="Date" local rows="entries" />@endif
                                </th>
                            @endforeach
                            <th scope="col" class="sticky right-0 z-10 border-b border-l border-gray-200 bg-gray-50 px-3 py-3 font-semibold dark:border-gray-700 dark:bg-gray-900">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(row, index) in entries" :key="row._key">
                            <tr class="align-top text-gray-700 focus-within:bg-emerald-50/40 dark:text-gray-200 dark:focus-within:bg-emerald-950/20">
                                <th scope="row" class="sticky left-0 z-10 border-b border-r border-gray-200 bg-white px-3 py-5 text-center font-semibold tabular-nums dark:border-gray-700 dark:bg-gray-800">
                                    <span class="sr-only">Cash check </span><span x-text="index + 1"></span>
                                </th>
                                <td class="{{ $cellClass }} min-w-44">
                                    <x-aft-cash-check-input field="check_date" label="Date" type="date" :max="now()->toDateString()" />
                                </td>
                                <td class="{{ $cellClass }} min-w-48">
                                    <label :for="'cash-' + row._key + '-line'" class="sr-only">Line (required on submission) <span x-text="'· cash check ' + (index + 1)"></span></label>
                                    <select :id="'cash-' + row._key + '-line'" :name="'entries[' + index + '][line_id]'" x-model="row.line_id" @change="changeLine(row)" required class="{{ $inputClass }}">
                                        <option value="">Choose line</option>
                                        @foreach($lines as $line)<option value="{{ $line->id }}">{{ \App\Support\LineCode::display($line->code) }} · {{ $line->name }}</option>@endforeach
                                    </select>
                                </td>
                                <td class="{{ $cellClass }} min-w-64">
                                    <label :for="'cash-' + row._key + '-station'" class="sr-only">Station (required on submission) <span x-text="'· cash check ' + (index + 1)"></span></label>
                                    <input :id="'cash-' + row._key + '-station'" :list="'cash-' + row._key + '-stations'" :aria-describedby="'cash-' + row._key + '-station-help'" x-model="row.station_search" @input="selectStation(row)" :disabled="!row.line_id" placeholder="Station code or name" autocomplete="off" required class="{{ $inputClass }} disabled:bg-gray-100 dark:disabled:bg-gray-800">
                                    <input type="hidden" :name="'entries[' + index + '][station_id]'" :value="row.station_id">
                                    <datalist :id="'cash-' + row._key + '-stations'"><template x-for="station in stationsFor(row)" :key="station.id"><option :value="stationLabel(station)"></option></template></datalist>
                                    <p :id="'cash-' + row._key + '-station-help'" class="mt-2 text-xs text-gray-500 dark:text-gray-400" x-text="!row.line_id ? 'Choose a line first.' : (row.station_search && !row.station_id ? 'Select a suggested station on this line.' : '')"></p>
                                </td>
                                <td class="{{ $cellClass }} min-w-32">
                                    <x-aft-cash-check-input field="check_type" label="Type of check" readonly />
                                </td>
                                <td class="{{ $cellClass }} min-w-32">
                                    <x-aft-cash-check-input field="tom_number" label="TOM No." />
                                </td>
                                <td class="{{ $cellClass }} min-w-56">
                                    <x-aft-cash-check-input field="employee_number" label="Employee ID" x-bind:list="'cash-' + row._key + '-employees'" x-on:input.debounce.250ms="lookupOperator(row)" autocomplete="off" />
                                    <datalist :id="'cash-' + row._key + '-employees'"><template x-for="(operator, suggestionIndex) in row._operators" :key="suggestionIndex"><option :value="operator.employee_number" x-text="operator.operator_name + ' · ' + operator.employer"></option></template></datalist>
                                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Choose a suggestion or enter a new Employee ID.</p>
                                    <p x-show="row._operatorMessage" x-text="row._operatorMessage" aria-live="polite" class="mt-2 text-xs text-amber-700 dark:text-amber-300"></p>
                                </td>
                                <td class="{{ $cellClass }} min-w-56">
                                    <x-aft-cash-check-input field="operator_name" label="Name of operator" :max-length="255" />
                                </td>
                                <td class="{{ $cellClass }} min-w-64">
                                    <label :for="'cash-' + row._key + '-employer'" class="sr-only">DMRC / Contractor (required on submission) <span x-text="'· cash check ' + (index + 1)"></span></label>
                                    <select :id="'cash-' + row._key + '-employer'" :name="'entries[' + index + '][employer]'" x-model="row.employer" @change="applyOperator(row)" required class="{{ $inputClass }}">
                                        <option value="">Choose employer</option><option value="DMRC">DMRC</option>
                                        @foreach($contractors as $contractor)<option value="{{ $contractor->name }}">{{ $contractor->name }}</option>@endforeach
                                    </select>
                                </td>
                                <td class="{{ $cellClass }} min-w-32">
                                    <x-aft-cash-check-input field="eos_number" label="EOS No." :required="false" />
                                </td>
                                <td class="{{ $cellClass }} min-w-44">
                                    <x-aft-cash-check-input field="cash_as_per_eos" label="Cash as per EOS" type="number" :money="true" />
                                </td>
                                <td class="{{ $cellClass }} min-w-44">
                                    <x-aft-cash-check-input field="actual_cash" label="Actual cash" type="number" :money="true" />
                                </td>
                                <td class="{{ $cellClass }} min-w-36 bg-gray-50 dark:bg-gray-900">
                                    <output :for="'cash-' + row._key + '-actual_cash cash-' + row._key + '-cash_as_per_eos'" aria-label="Difference amount" class="block py-2.5 font-semibold tabular-nums" x-text="cashSummary(row).amount"></output>
                                </td>
                                <td class="{{ $cellClass }} min-w-44">
                                    <output aria-label="Cash status" class="block rounded-md px-3 py-2.5 text-center text-xs font-semibold" :class="{ 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100': cashSummary(row).status === 'OK', 'bg-red-100 text-red-900 dark:bg-red-900 dark:text-red-100': cashSummary(row).status === 'Excess', 'bg-yellow-100 text-yellow-900 dark:bg-yellow-900 dark:text-yellow-100': cashSummary(row).status === 'Short', 'bg-gray-100 text-gray-600 dark:bg-gray-900 dark:text-gray-300': cashSummary(row).amount === '—' }" x-text="cashSummary(row).status"></output>
                                </td>
                                <td class="{{ $cellClass }} min-w-44">
                                    <x-aft-cash-check-input field="hidden_amount" label="Hidden amount" type="number" :money="true" :required="false" />
                                </td>
                                <td class="{{ $cellClass }} min-w-44">
                                    <x-aft-cash-check-input field="overcharge_amount" label="Overcharge amount" type="number" :money="true" :required="false" />
                                </td>
                                <td class="{{ $cellClass }} min-w-48 bg-gray-50 dark:bg-gray-900">
                                    <output aria-label="Cash deposit at station earnings" class="block py-2.5 font-semibold tabular-nums" x-text="cashSummary(row).deposit"></output>
                                </td>
                                <td class="{{ $cellClass }} min-w-80">
                                    <label :for="'cash-' + row._key + '-aft-remarks'" class="sr-only">AFT remarks (optional) <span x-text="'· cash check ' + (index + 1)"></span></label>
                                    <textarea :id="'cash-' + row._key + '-aft-remarks'" :name="'entries[' + index + '][aft_remarks]'" :aria-describedby="'cash-' + row._key + '-aft-remarks-count'" x-model="row.aft_remarks" x-character-count maxlength="5000" rows="2" class="block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"></textarea>
                                    <p :id="'cash-' + row._key + '-aft-remarks-count'" class="mt-2 flex flex-wrap justify-between gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                        <span>Maximum 5,000 characters.</span>
                                        <span data-characters-left aria-live="polite" aria-atomic="true">5,000 characters left</span>
                                    </p>
                                </td>
                                <td class="sticky right-0 z-10 border-b border-l border-gray-200 bg-white px-3 py-3 dark:border-gray-700 dark:bg-gray-800">
                                    <button type="button" @click="remove(index)" :disabled="entries.length === 1" class="rounded-md px-3 py-2.5 text-sm font-semibold text-rose-700 hover:bg-rose-50 focus:outline-none focus:ring-2 focus:ring-rose-500 disabled:cursor-not-allowed disabled:opacity-40 dark:text-rose-300 dark:hover:bg-rose-950" :aria-label="'Remove cash check ' + (index + 1)">Remove</button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </x-scrollable-table>
            <div class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <button type="button" @click="add()" :disabled="entries.length >= 100" class="rounded-lg border border-emerald-600 px-4 py-2.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-50 disabled:opacity-40 dark:text-emerald-300 dark:hover:bg-emerald-950">Add cash check</button>
                <div class="flex flex-wrap gap-3">
                    <button name="action" value="save" formnovalidate class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Save draft</button>
                    <button name="action" value="submit" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2">Submit to Dy. HOD/AFT</button>
                </div>
            </div>
        </form>
    </div></div>
</x-app-layout>
