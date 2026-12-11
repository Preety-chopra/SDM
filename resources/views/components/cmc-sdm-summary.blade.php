@props(['summary'])

@php($reportFilters = ['summary_months' => $summary['months'], 'summary_types' => $summary['types']])

<section aria-labelledby="cmc-sdm-summary-heading" class="flex flex-col gap-5 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800 sm:p-6" x-data="cmcSdmSummary(@js(['months' => $summary['months']]))">
    <div>
        {{-- <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 dark:text-emerald-400">Across CMC</p> --}}
        <h2 id="cmc-sdm-summary-heading" class="mt-1 text-xl font-black text-gray-950 dark:text-white">Summary of SDM</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Compare submission months across all pending stages.</p>
    </div>

    <form method="GET" action="{{ route('dashboard') }}#cmc-sdm-summary-heading" @submit="applyFilters($event)" class="flex flex-col gap-3">
        @foreach (request()->only(['date_from', 'date_to', 'service_type', 'status', 'serial_number']) as $name => $value)
            @if (is_string($value))<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
        @endforeach
        <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-[minmax(0,24rem)_minmax(0,1fr)]">
            <div class="flex min-w-0 flex-col gap-3">
                <div class="flex flex-wrap items-end gap-3" x-cloak>
                    <label class="flex flex-col gap-1.5 text-sm font-semibold text-gray-700 dark:text-gray-200">
                        Add month and year
                        <input type="month" x-model="monthToAdd" @keydown.enter.prevent="addMonth()" class="min-h-10 rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                    </label>
                    <button type="button" @click="addMonth()" class="min-h-10 rounded-xl border border-emerald-600 px-4 py-2 text-sm font-bold text-emerald-700 hover:bg-emerald-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500 dark:text-emerald-400 dark:hover:bg-gray-900">Add month</button>
                </div>
                <div class="flex flex-wrap gap-2" aria-label="Selected submission months" aria-live="polite" x-cloak>
                    <template x-for="month in months" :key="month">
                        <span class="inline-flex items-center gap-2 rounded-lg bg-emerald-50 px-3 py-1.5 text-sm font-semibold text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">
                            <input type="hidden" name="summary_months[]" :value="month">
                            <span x-text="monthLabel(month)"></span>
                            <button type="button" @click="removeMonth(month)" :disabled="months.length === 1" :aria-label="'Remove ' + monthLabel(month)" class="rounded px-1 text-lg leading-none focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500 disabled:cursor-not-allowed disabled:opacity-30">×</button>
                        </span>
                    </template>
                </div>
                <noscript>
                    @foreach ($summary['months'] as $month)
                        <label class="block text-sm">Submission month <input type="month" name="summary_months[]" value="{{ $month }}" required class="rounded-lg border-gray-300"></label>
                    @endforeach
                </noscript>
            </div>
            <fieldset class="min-w-0 rounded-xl border border-gray-200 p-3 dark:border-gray-600">
                <legend class="px-1 text-sm font-bold text-gray-700 dark:text-gray-200">Filter SDM types</legend>
                <input type="hidden" name="summary_types[]" value="">
                <div class="flex flex-wrap gap-x-5 gap-y-3">
                    @foreach ($summary['services'] as $service)
                        <label class="inline-flex items-center gap-2 text-sm font-semibold text-gray-700 dark:text-gray-200">
                            <input type="checkbox" name="summary_types[]" value="{{ $service->value }}" @checked(in_array($service->value, (array) old('summary_types', $summary['types']), true)) class="rounded border-gray-300 text-emerald-700 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900">
                            {{ $service->code() }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
        </div>
        <x-input-error :messages="$errors->get('summary_months')" />
        @foreach ($errors->get('summary_months.*') as $messages)<x-input-error :messages="$messages" />@endforeach
        <x-input-error :messages="$errors->get('summary_types')" />
        @foreach ($errors->get('summary_types.*') as $messages)<x-input-error :messages="$messages" />@endforeach
        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" class="min-h-10 rounded-xl bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-500">Apply filter</button>
            <a href="{{ route('dashboard', request()->except(['summary_months', 'summary_types', 'page'])) }}#cmc-sdm-summary-heading" class="inline-flex min-h-10 items-center rounded-xl border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Clear filter</a>
        </div>
    </form>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm font-semibold text-gray-600 dark:text-gray-300" role="status">Showing months: {{ implode(', ', $summary['months']) }} · SDM types: {{ implode(', ', $summary['type_labels']) }}</p>
        <div class="ml-auto flex flex-wrap gap-2">
            <a href="{{ route('dashboard.sdm-summary.download', $reportFilters) }}" class="inline-flex min-h-10 items-center rounded-xl bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-500">Download XLSX</a>
            <a href="{{ route('dashboard.sdm-summary.print', $reportFilters) }}" target="_blank" rel="noopener" class="inline-flex min-h-10 items-center rounded-xl border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Print summary<span class="sr-only"> (opens in a new tab)</span></a>
        </div>
    </div>
    <div data-table-page-size-top-disabled>
        <x-cmc-sdm-summary-table :summary="$summary" />
    </div>
    <x-cmc-sdm-summary-notes :summary="$summary" />
</section>
