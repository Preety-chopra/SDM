@props(['distribution'])

@if ($distribution)
<article data-assigned-sdm-chart x-data="assignedSdmChart(@js($distribution))" class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
    <div class="flex min-h-16 flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-lg font-black text-gray-950 dark:text-white" aria-live="polite" x-text="title">SDMs by line and station</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Uses the dashboard filters. Select a line bar to see its stations in sequence order.</p>
        </div>
        <button type="button" x-ref="backToLines" :class="{ 'invisible': !selectedLine }" :disabled="!selectedLine" :aria-hidden="!selectedLine" @click="showLines()" class="rounded-xl border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Back to lines</button>
    </div>

    <ul class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-sm font-semibold text-gray-700 dark:text-gray-200" aria-label="SDM types">
        @foreach ($distribution['services'] as $service)
            <li class="flex items-center gap-2">
                <span @class([
                    'h-3 w-3 rounded-sm',
                    'bg-[#F6AA54]' => $service['service_type'] === 'customer_facilitation',
                    'bg-sky-700' => $service['service_type'] === 'token_vending',
                    'bg-[#9FDEF0]' => $service['service_type'] === 'watch_and_ward',
                    'bg-violet-700' => $service['service_type'] === 'marshal',
                    'bg-rose-700' => $service['service_type'] === 'baggage_handling',
                ]) aria-hidden="true"></span>
                {{ $service['label'] }}
            </li>
        @endforeach
    </ul>

    <div class="mt-4 overflow-x-auto">
        <div class="h-72" :class="widthClass">
            <canvas x-ref="stacked" role="img" :aria-label="title + '. Counts and totals are available in the data table below.'">Assigned SDM counts by line and station.</canvas>
        </div>
    </div>
    <p x-show="!hasCounts" class="mt-3 text-sm text-gray-500 dark:text-gray-400" aria-live="polite">{{ ($distribution['restricted'] ?? false) ? 'SDM data is not available with your current permissions.' : 'No SDMs match the selected filters for these locations.' }}</p>

    <div class="mt-4 flex flex-wrap items-center gap-3" x-show="!selectedLine">
        <label for="assigned-sdm-line" class="text-sm font-semibold text-gray-700 dark:text-gray-200">View stations for line</label>
        <select id="assigned-sdm-line" x-ref="lineSelect" @change="if ($event.target.value) { showLine($event.target.value); $event.target.value = ''; }" class="rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
            <option value="">Select a line</option>
            <template x-for="line in lines" :key="line.id"><option :value="line.id" x-text="line.label"></option></template>
        </select>
    </div>

    <details class="mt-4 text-sm text-gray-700 dark:text-gray-200">
        <summary class="cursor-pointer font-semibold focus:outline-none focus:ring-2 focus:ring-emerald-500">View chart data</summary>
        <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left">
                <caption class="sr-only" x-text="title"></caption>
                <thead><tr class="border-b border-gray-200 dark:border-gray-700">
                    <th scope="col" class="p-2" x-text="selectedLine ? 'Station' : 'Line'"></th>
                    <template x-for="service in services" :key="service.service_type"><th scope="col" class="p-2" x-text="service.label"></th></template>
                    <th scope="col" class="p-2">Total</th>
                </tr></thead>
                <tbody><template x-for="row in rows" :key="row.id"><tr class="border-b border-gray-100 dark:border-gray-700">
                    <th scope="row" class="p-2" :title="row.name ?? row.label" x-text="row.label"></th>
                    <template x-for="(count, index) in row.counts" :key="index"><td class="p-2" x-text="count"></td></template>
                    <td class="p-2 font-bold" x-text="total(row)"></td>
                </tr></template></tbody>
            </table>
        </div>
    </details>
</article>
@endif
