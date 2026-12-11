<template data-table-output-template data-endpoint="{{ route('tables.output') }}">
    <div data-table-output x-data="tableOutput" x-id="['table-column-options']" class="flex w-full flex-col items-end gap-2 text-right text-gray-900 dark:text-gray-100 print:hidden">
        <div class="flex w-full flex-wrap items-center justify-between gap-3">
            <div data-table-page-size-slot class="text-left"></div>
            <div class="ml-auto flex flex-wrap justify-end gap-2" role="group" :aria-label="title + ' output controls'">
                <div data-table-sort-slot class="flex flex-wrap items-center gap-2 text-left"></div>
                <button type="button" :popovertarget="$id('table-column-options')" @click="refreshColumns()" :aria-expanded="open" aria-haspopup="dialog" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 dark:border-gray-600 dark:hover:bg-gray-700">
                    Choose columns <span x-text="'(' + selected.length + ')'" class="text-xs"></span>
                </button>
                <button type="button" @click="output('excel')" :disabled="busy || !selected.length" class="rounded-lg bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-50">Download Excel</button>
                <button type="button" @click="output('print')" :disabled="busy || !selected.length" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-600 dark:hover:bg-gray-700">Print table</button>
            </div>
        </div>
        <p class="text-xs text-gray-500 dark:text-gray-400">Selected columns · displayed rows only</p>
        <p x-cloak x-show="error" x-text="error" role="alert" class="text-sm text-rose-700 dark:text-rose-300"></p>
        <span x-cloak x-show="busy" role="status" class="text-sm">Preparing Excel download…</span>
        <div :id="$id('table-column-options')" popover="auto" @toggle="open = $event.newState === 'open'" role="dialog" :aria-label="title + ' columns for Excel and print'" class="table-column-options w-80 rounded-xl border border-gray-200 bg-white p-4 text-gray-900 shadow-xl dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
            <div class="flex items-center justify-between gap-3">
                <h3 class="font-semibold">Columns for Excel and print</h3>
                <button type="button" :popovertarget="$id('table-column-options')" popovertargetaction="hide" aria-label="Close column chooser" class="rounded px-2 py-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600">×</button>
            </div>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Choose the columns to include. The on-screen table stays the same.</p>
            <div class="my-3 flex gap-4 text-sm">
                <button type="button" @click="selectAll()" class="font-semibold text-emerald-700 underline dark:text-emerald-400">Select all</button>
                <button type="button" @click="selected = []" class="font-semibold text-gray-600 underline dark:text-gray-300">Clear all</button>
            </div>
            <fieldset class="flex max-h-72 flex-col gap-2 overflow-y-auto">
                <legend class="sr-only">Available table columns</legend>
                <template x-for="column in columns" :key="column.index">
                    <label class="flex cursor-pointer items-start gap-3 rounded-lg p-2 text-sm hover:bg-gray-50 dark:hover:bg-gray-800">
                        <input type="checkbox" x-model="selected" :value="String(column.index)" class="mt-0.5 rounded border-gray-300 text-emerald-700 focus:ring-emerald-600 dark:border-gray-600 dark:bg-gray-800">
                        <span x-text="column.label" class="min-w-0 break-words"></span>
                    </label>
                </template>
            </fieldset>
        </div>
    </div>
</template>
<template data-table-date-sort-template>
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <label class="flex items-center gap-2 font-semibold">
            <span>Sort By</span>
            <select aria-label="Sort By" class="max-w-56 rounded-lg border-gray-300 py-2 text-sm font-normal focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                <option value="">Date column</option>
            </select>
        </label>
        <div class="flex gap-1" role="group" aria-label="Sort direction">
            <button type="button" data-sort-direction="asc" aria-label="Ascending (oldest first)" title="Ascending (oldest first)" aria-pressed="false" disabled class="rounded-lg border border-gray-300 p-2 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-50 aria-pressed:border-emerald-700 aria-pressed:bg-emerald-50 aria-pressed:text-emerald-800 dark:border-gray-600 dark:hover:bg-gray-700 dark:aria-pressed:border-emerald-400 dark:aria-pressed:bg-emerald-950 dark:aria-pressed:text-emerald-200">
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 19V5m-7 7 7-7 7 7" /></svg>
            </button>
            <button type="button" data-sort-direction="desc" aria-label="Descending (newest first)" title="Descending (newest first)" aria-pressed="false" disabled class="rounded-lg border border-gray-300 p-2 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-50 aria-pressed:border-emerald-700 aria-pressed:bg-emerald-50 aria-pressed:text-emerald-800 dark:border-gray-600 dark:hover:bg-gray-700 dark:aria-pressed:border-emerald-400 dark:aria-pressed:bg-emerald-950 dark:aria-pressed:text-emerald-200">
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m-7-7 7 7 7-7" /></svg>
            </button>
        </div>
    </div>
</template>
@if(app(\App\Support\TablePagination::class)->selectable)
<template data-server-page-size-template>
    <x-table-page-size :per-page="app(\App\Support\TablePagination::class)->perPage" />
</template>
@endif
