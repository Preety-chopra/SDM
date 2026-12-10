<div class="flex flex-col gap-4 py-3 text-sm text-gray-700 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between dark:text-gray-300" data-server-pagination>
    <x-table-page-size :per-page="$paginator->perPage()" :page-name="$paginator->getPageName()" />
    <div class="min-w-0 flex-1">@include('pagination::tailwind')</div>
</div>
