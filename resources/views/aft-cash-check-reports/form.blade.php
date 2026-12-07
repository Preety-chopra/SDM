@php
    $initialEntries = old('entries', $report->exists ? $report->entries->map(fn ($entry) => [
        ...$entry->only(['station_id', 'check_type', 'tom_number', 'operator_name', 'employee_number', 'employer', 'eos_number', 'cash_as_per_eos', 'actual_cash', 'hidden_amount', 'cash_deposit_at_station']),
        'line_id' => $entry->station?->line_id ?? $lines->firstWhere('code', $entry->line_code)?->id,
        'check_date' => $entry->check_date?->toDateString(), 'check_time' => substr((string) $entry->check_time, 0, 5),
    ])->all() : []);
    $stationOptions = $stations
        ->sortBy(fn ($station) => $station->sequence_no ?? PHP_INT_MAX)
        ->values()
        ->map(fn ($station) => ['id' => $station->id, 'line_id' => $station->line_id, 'code' => $station->code, 'name' => $station->name, 'line_code' => $station->operationalLineCode(), 'label' => $station->code.' · '.$station->name]);
    $lineOptions = $lines->map->only(['id', 'code', 'name']);
@endphp
<x-app-layout title="AFT Cash Check Report">
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div><p class="text-xs font-semibold uppercase tracking-widest text-emerald-700 dark:text-emerald-400">Anti Fraud Team</p><h1 class="mt-1 text-xl font-bold text-gray-900 dark:text-white">{{ $report->exists ? 'Edit '.$report->report_number : 'AFT Cash Check Report' }}</h1></div>
            <a href="{{ route('aft-cash-check-reports.index') }}" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-400">View reports</a>
        </div>
    </x-slot>
    <div class="py-8"><div class="mx-auto flex max-w-6xl flex-col gap-5 px-4 sm:px-6 lg:px-8">
        <x-auth-session-status :status="session('status')" />
        <x-input-error :messages="$errors->all()" />
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm leading-6 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100">
            Add one row for each cash check. Save an unfinished report as a draft, or complete the starred fields and submit it to DGM AFT. Remarks, cumulative negative points and penalty amounts will be completed by CMC Staff during review.
        </div>
        <form method="POST" action="{{ $report->exists ? route('aft-cash-check-reports.update', $report) : route('aft-cash-check-reports.store') }}" x-data="aftCashCheckForm" data-entries="{{ json_encode($initialEntries) }}" data-stations="{{ $stationOptions->toJson() }}" data-lines="{{ $lineOptions->toJson() }}" data-operator-url="{{ route('aft-cash-check-reports.operator-suggestions') }}" data-today="{{ now()->toDateString() }}" class="flex flex-col gap-5">
            @csrf
            @if($report->exists) @method('PUT') @endif
            <noscript><p class="rounded-lg border border-amber-300 p-4 text-sm text-amber-900 dark:text-amber-200">Enable JavaScript to add and edit cash-check rows.</p></noscript>
            <template x-for="(row, index) in entries" :key="row._key">
                <section class="flex flex-col gap-5 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6 dark:border-gray-700 dark:bg-gray-800" :aria-labelledby="'cash-row-title-' + row._key">
                    <div class="flex items-center justify-between gap-4 border-b border-gray-100 pb-4 dark:border-gray-700">
                        <h2 :id="'cash-row-title-' + row._key" class="text-lg font-bold text-gray-900 dark:text-white">Cash check · S/No. <span x-text="index + 1"></span></h2>
                        <button type="button" @click="remove(index)" :disabled="entries.length === 1" class="rounded-lg px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-40 dark:text-rose-300 dark:hover:bg-rose-950" :aria-label="'Remove cash check ' + (index + 1)">Remove</button>
                    </div>
                    <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        <x-aft-cash-check-input field="check_date" label="Date" type="date" :max="now()->toDateString()" />
                        <div>
                            <label :for="'cash-' + row._key + '-line'" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Line <span aria-hidden="true" class="font-bold text-red-600 dark:text-red-400">*</span></label>
                            <select :id="'cash-' + row._key + '-line'" :name="'entries[' + index + '][line_id]'" x-model="row.line_id" @change="changeLine(row)" required class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="">Choose line</option>
                                @foreach($lines as $line)<option value="{{ $line->id }}">{{ $line->code }} · {{ $line->name }}</option>@endforeach
                            </select>
                        </div>
                        <div>
                            <label :for="'cash-' + row._key + '-station'" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Station <span aria-hidden="true" class="font-bold text-red-600 dark:text-red-400">*</span></label>
                            <input :id="'cash-' + row._key + '-station'" :list="'cash-' + row._key + '-stations'" :aria-describedby="'cash-' + row._key + '-station-help'" x-model="row.station_search" @input="selectStation(row)" :disabled="!row.line_id" placeholder="Type a station code or name" autocomplete="off" required class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-100 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100 dark:disabled:bg-gray-800">
                            <input type="hidden" :name="'entries[' + index + '][station_id]'" :value="row.station_id">
                            <datalist :id="'cash-' + row._key + '-stations'"><template x-for="station in stationsFor(row)" :key="station.id"><option :value="stationLabel(station)"></option></template></datalist>
                            <p :id="'cash-' + row._key + '-station-help'" class="mt-1 text-xs text-gray-500 dark:text-gray-400" x-text="!row.line_id ? 'Choose a line first.' : (row.station_search && !row.station_id ? 'Select a suggested station on this line.' : 'Suggestions include active stations on the selected line.')"></p>
                        </div>
                        <x-aft-cash-check-input field="check_type" label="Type of check" readonly />
                        <x-aft-cash-check-input field="tom_number" label="TOM No." />
                        <div>
                            <x-aft-cash-check-input field="employee_number" label="Employee ID" x-bind:list="'cash-' + row._key + '-employees'" x-on:input.debounce.250ms="lookupOperator(row)" autocomplete="off" />
                            <datalist :id="'cash-' + row._key + '-employees'"><template x-for="(operator, suggestionIndex) in row._operators" :key="suggestionIndex"><option :value="operator.employee_number" x-text="operator.operator_name + ' · ' + operator.employer"></option></template></datalist>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Choose a suggestion or enter a new Employee ID. The operator name remains editable.</p>
                            <p x-show="row._operatorMessage" x-text="row._operatorMessage" aria-live="polite" class="mt-1 text-xs text-amber-700 dark:text-amber-300"></p>
                        </div>
                        <x-aft-cash-check-input field="operator_name" label="Name of operator" :max-length="255" />
                        <div>
                            <label :for="'cash-' + row._key + '-employer'" class="block text-sm font-medium text-gray-700 dark:text-gray-300">DMRC / Contractor <span aria-hidden="true" class="font-bold text-red-600 dark:text-red-400">*</span></label>
                            <select :id="'cash-' + row._key + '-employer'" :name="'entries[' + index + '][employer]'" x-model="row.employer" @change="applyOperator(row)" required class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="">Choose employer</option><option value="DMRC">DMRC</option>
                                @foreach($contractors as $contractor)<option value="{{ $contractor->name }}">{{ $contractor->name }}</option>@endforeach
                            </select>
                        </div>
                        <x-aft-cash-check-input field="eos_number" label="EOS No." :required="false" />
                    </div>
                    <div class="grid gap-5 border-t border-gray-100 pt-5 sm:grid-cols-2 lg:grid-cols-3 dark:border-gray-700">
                        <x-aft-cash-check-input field="cash_as_per_eos" label="Cash as per EOS" type="number" :money="true" />
                        <x-aft-cash-check-input field="actual_cash" label="Actual cash" type="number" :money="true" />
                        <x-aft-cash-check-input field="hidden_amount" label="Hidden amount" type="number" :money="true" :required="false" />
                    </div>
                    <div class="grid gap-3 text-sm sm:grid-cols-3" aria-live="polite">
                        <div class="rounded-xl bg-gray-50 p-4 text-gray-700 dark:bg-gray-900 dark:text-gray-200"><p>Diff. amount</p><output class="mt-1 block text-lg font-bold tabular-nums" x-text="cashSummary(row).amount"></output><p class="mt-1 text-xs">Actual cash − Cash as per EOS</p></div>
                        <div class="rounded-xl p-4" :class="{ 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100': cashSummary(row).status === 'OK', 'bg-red-100 text-red-900 dark:bg-red-900 dark:text-red-100': cashSummary(row).status === 'Excess', 'bg-yellow-100 text-yellow-900 dark:bg-yellow-900 dark:text-yellow-100': cashSummary(row).status === 'Short', 'bg-gray-50 text-gray-700 dark:bg-gray-900 dark:text-gray-200': cashSummary(row).amount === '—' }"><p>Status</p><output class="mt-1 block text-lg font-bold" x-text="cashSummary(row).status"></output></div>
                        <div class="rounded-xl bg-gray-50 p-4 text-gray-700 dark:bg-gray-900 dark:text-gray-200"><p>Cash deposit at station earnings</p><output class="mt-1 block text-lg font-bold tabular-nums" x-text="cashSummary(row).deposit"></output><p class="mt-1 text-xs">Calculated from excess amount.</p></div>
                    </div>
                </section>
            </template>
            <div class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <button type="button" @click="add()" :disabled="entries.length >= 100" class="rounded-lg border border-emerald-600 px-4 py-2.5 text-sm font-semibold text-emerald-800 hover:bg-emerald-50 disabled:opacity-40 dark:text-emerald-300 dark:hover:bg-emerald-950">Add cash check</button>
                <div class="flex flex-wrap gap-3">
                    <button name="action" value="save" formnovalidate class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Save draft</button>
                    <button name="action" value="submit" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2">Submit to DGM AFT</button>
                </div>
            </div>
        </form>
    </div></div>
</x-app-layout>
