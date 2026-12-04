@props(['options', 'selected' => null])

<x-column-filter-dropdown label="SDM deficiency" :active="filled($selected)" width="w-[38rem]">
    <select x-ref="picker" data-filter-picker form="sdm-filter-form" name="deficiency_type" aria-label="Filter by SDM deficiency" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
        <option value="">All deficiencies</option>
        @foreach($options as $option)
            <option value="{{ $option['value'] }}" @selected($selected === $option['value'])>{{ $option['label'] }}</option>
        @endforeach
    </select>
</x-column-filter-dropdown>
