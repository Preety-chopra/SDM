<div data-table-output-ignore class="flex flex-wrap items-center gap-3 text-sm">
    <template x-for="id in offPageSelected" :key="id">
        <input type="hidden" name="memo_ids[]" :value="id">
    </template>
    <p x-cloak x-show="offPageSelected.length > 0" class="text-gray-600 dark:text-gray-300" aria-live="polite">
        <span x-text="offPageSelected.length"></span> selected on other pages
    </p>
    <button type="button" x-cloak x-show="selected.length > 0" @click="clearSelection()" class="rounded-lg border border-gray-300 px-3 py-1.5 font-semibold text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Clear selection</button>
</div>
