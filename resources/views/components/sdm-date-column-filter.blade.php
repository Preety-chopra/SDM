@props(['label', 'name', 'value' => '', 'form' => 'sdm-filter-form'])

<x-column-filter-dropdown :label="$label" :active="filled($value)">
    <input x-ref="picker" form="{{ $form }}" name="{{ $name }}" type="date" value="{{ $value }}" autocomplete="off"
        aria-label="Filter by {{ strtolower($label) }}" @change="$el.form.requestSubmit()"
        class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
    @if(filled($value))
        <button type="button" @click="$refs.picker.value = ''; $refs.picker.form.requestSubmit()"
            class="mt-3 text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Clear date</button>
    @endif
</x-column-filter-dropdown>
