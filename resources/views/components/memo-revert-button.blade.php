@props([
    'memo',
    'action' => 'return',
    'label' => 'Revert to SM',
])

<button
    type="button"
    x-on:click="$dispatch('open-modal', 'revert-{{ $action }}-memo-{{ $memo->id }}')"
    aria-haspopup="dialog"
    aria-controls="revert-{{ $action }}-memo-{{ $memo->id }}"
    class="rounded-lg border border-amber-600 px-5 py-2.5 text-sm font-semibold text-amber-800 hover:bg-amber-50 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 dark:text-amber-300 dark:hover:bg-amber-950/40 dark:focus:ring-offset-emerald-950"
>{{ $label }}</button>
