@props(['column', 'label', 'local' => false, 'rows' => null])

@php
    $sorting = app(\App\Support\TableDateSorting::class);
    $active = ! $local && $sorting->column === $column;
    $resetPages = array_fill_keys(array_filter(array_keys(request()->query()), fn ($key) => $key !== 'per_page' && ($key === 'page' || str_ends_with($key, '_page'))), null);
@endphp

<span hidden data-date-sort="{{ $column }}" data-sort-label="{{ $label }}"
    data-sort-direction="{{ $active ? ($sorting->direction === 'asc' ? 'ascending' : 'descending') : 'none' }}"
    @if($local)
        data-sort-local
        @if($rows)
            data-sort-rows
            @table-sort-date="{{ $rows }} = $sortDates({{ $rows }}, '{{ $column }}', $event.detail.direction); $nextTick(() => $el.closest('table').dispatchEvent(new Event('table-sorted')))"
        @endif
    @else
        data-sort-asc-url="{{ request()->fullUrlWithQuery([...$resetPages, 'sort' => $column, 'direction' => 'asc']) }}"
        data-sort-desc-url="{{ request()->fullUrlWithQuery([...$resetPages, 'sort' => $column, 'direction' => 'desc']) }}"
    @endif
></span>
