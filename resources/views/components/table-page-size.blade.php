@props(['perPage', 'pageName' => 'page'])

@if(app(\App\Support\TablePagination::class)->selectable)
<form method="GET" action="{{ request()->url() }}" class="flex flex-wrap items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
    <x-pagination-query :values="request()->except(['per_page', 'page', 'memos_page', 'historical_page', $pageName])" />
    <label class="flex items-center gap-2">
        <span>Rows per page</span>
        <select name="per_page" aria-label="Rows per page" @change="$el.form.requestSubmit()" class="rounded-lg border-gray-300 py-1.5 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
            @foreach (\App\Support\TablePagination::OPTIONS as $size)
                <option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>
            @endforeach
        </select>
    </label>
    {{-- <button type="submit" class="rounded-lg border border-gray-300 px-3 py-1.5 font-semibold hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-700">Apply</button> --}}
</form>
@endif
