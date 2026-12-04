@props(['label' => 'Table'])

<div x-data="tableScroll" x-id="['table-scroll-viewport']" {{ $attributes->class(['min-w-0 rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800']) }}>
    <div hidden :hidden="!overflows" class="sticky top-16 z-20 rounded-t-2xl border-b border-gray-200 bg-white py-2 dark:border-gray-700 dark:bg-gray-800">
        <p class="mb-1 px-3 text-xs font-medium text-gray-600 dark:text-gray-300">Scroll horizontally to view all columns</p>
        <div x-ref="scrollbar" @scroll.passive="syncScroll($el, $refs.viewport)" role="region" aria-label="{{ $label }} horizontal scroll" :aria-controls="$id('table-scroll-viewport')" tabindex="0" class="overflow-x-scroll overflow-y-hidden focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500">
            <svg x-ref="spacer" width="0" height="1" aria-hidden="true" focusable="false"></svg>
        </div>
    </div>
    <div x-ref="viewport" :id="$id('table-scroll-viewport')" @scroll.passive="syncScroll($el, $refs.scrollbar)" role="region" aria-label="{{ $label }}" tabindex="0" class="overflow-x-auto rounded-b-2xl focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-emerald-500">
        {{ $slot }}
    </div>
</div>
