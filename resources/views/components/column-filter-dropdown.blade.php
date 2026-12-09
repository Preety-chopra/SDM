@props([
    'label',
    'active' => false,
    'width' => 'w-80',
    'tone' => 'header',
])

@php($panelId = 'column-filter-'.\Illuminate\Support\Str::uuid())

<div
    data-column-filter="{{ $label }}"
    x-data="columnFilterDropdown"
>
    <button
        type="button"
        popovertarget="{{ $panelId }}"
        aria-label="Open {{ $label }} filter"
        aria-haspopup="dialog"
        :aria-expanded="isOpen"
        @class([
            'inline-flex items-center gap-2 rounded-lg border px-2.5 py-1.5 text-left transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2',
            'text-white hover:bg-white/20 focus-visible:outline-white' => $tone === 'header',
            'border-white/70 bg-white/20' => $tone === 'header' && $active,
            'border-white/25 bg-white/10' => $tone === 'header' && ! $active,
            'border-gray-400 text-gray-950 hover:bg-white/60 focus-visible:outline-emerald-700 dark:border-gray-500 dark:text-gray-100 dark:hover:bg-gray-800' => $tone === 'plain',
            'bg-emerald-100 dark:bg-emerald-950' => $tone === 'plain' && $active,
        ])
    >
        <span>{{ $label }}</span>
        <svg :class="{ 'rotate-180': isOpen }" class="h-4 w-4 shrink-0 transition" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.17l3.71-3.94a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" />
        </svg>
        @if($active)
            <span class="h-1.5 w-1.5 rounded-full bg-current" aria-label="Filter active"></span>
        @endif
    </button>

    <div
        id="{{ $panelId }}"
        popover="auto"
        @toggle="open($event)"
        :data-enhanced-select="select ? '' : null"
        role="dialog"
        aria-label="{{ $label }} filter options"
        class="column-filter-panel {{ $width }} rounded-xl border border-gray-200 bg-white p-0 text-left font-sans text-sm font-normal normal-case tracking-normal text-gray-900 shadow-xl dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
    >
        <div class="flex items-center justify-between gap-3 border-b border-gray-200 bg-gray-50 px-4 py-2.5 dark:border-gray-700 dark:bg-gray-800">
            <span class="text-sm font-semibold">{{ $label }}</span>
            <button type="button" popovertarget="{{ $panelId }}" popovertargetaction="hide" aria-label="Close {{ $label }} filter"
                class="rounded-md px-2 py-1 text-gray-600 hover:bg-gray-200 focus-visible:outline-emerald-600 dark:text-gray-300 dark:hover:bg-gray-700">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
        <div class="p-4">
            <div x-cloak x-show="select" class="space-y-3">
                <input x-ref="optionSearch" type="search" aria-label="Search {{ $label }} options" placeholder="Search options" autocomplete="off"
                    @input="filter($el.value)" @keydown.enter.prevent="chooseFirst($el.value)"
                    @keydown.down="moveFocus($event, 1)" @keydown.up="moveFocus($event, -1)"
                    class="block w-full rounded-lg border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:border-emerald-600 focus:ring-emerald-600 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                <div x-ref="choices" x-show="matches.length" role="group" aria-label="{{ $label }} choices"
                    @keydown.down="moveFocus($event, 1)" @keydown.up="moveFocus($event, -1)"
                    class="max-h-[min(18rem,42dvh)] divide-y divide-gray-100 overflow-y-auto overscroll-contain rounded-lg border border-gray-200 dark:divide-gray-700 dark:border-gray-700">
                    <template x-for="option in matches" :key="option.value">
                        <button type="button" @click="choose(option.value)" :aria-pressed="option.applied"
                            class="flex min-h-10 w-full items-start justify-between gap-3 px-3 py-2.5 text-left hover:bg-emerald-50 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-emerald-600 dark:hover:bg-gray-800"
                            :class="option.applied ? 'bg-emerald-50 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-100' : ''">
                            <span class="min-w-0 whitespace-normal break-words leading-5">
                                <span x-text="option.label"></span>
                                <span x-show="option.detail" x-text="option.detail" class="block text-xs text-gray-600 dark:text-gray-300"></span>
                            </span>
                            <span x-show="option.applied" aria-hidden="true" class="shrink-0 text-emerald-700 dark:text-emerald-300">&#10003;</span>
                        </button>
                    </template>
                </div>
                <p x-show="! matches.length" role="status" class="rounded-lg bg-gray-50 px-3 py-2 whitespace-normal text-gray-600 dark:bg-gray-800 dark:text-gray-300">No matching options.</p>
            </div>
            <div x-ref="controls" class="column-filter-controls">
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
