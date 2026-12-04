@props(['dates', 'from', 'to' => null])

@php($dates = collect($dates)->filter()->unique(fn ($date) => $date->toDateString()))

@if($dates->isNotEmpty())
    <select form="sdm-filter-form" aria-label="Suggested dates" data-from="{{ $from }}" data-to="{{ $to }}"
        @change="const form = $el.form; form.elements.namedItem($el.dataset.from).value = $el.value; if ($el.dataset.to) form.elements.namedItem($el.dataset.to).value = $el.value; form.requestSubmit()"
        class="mb-3 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
        <option value="" hidden disabled selected>Suggested dates</option>
        @foreach($dates as $date)
            <option value="{{ $date->toDateString() }}" data-search-label="{{ $date->format('j F Y') }}">{{ $date->format('d-m-Y') }}</option>
        @endforeach
    </select>
@endif
