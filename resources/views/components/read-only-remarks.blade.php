@props(['label' => 'Remarks', 'value' => null])

<dl {{ $attributes }}>
    <dt class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ $label }} <span class="text-xs font-normal">(read-only)</span></dt>
    <dd class="mt-1 whitespace-pre-wrap break-words rounded-md border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">{{ filled($value) ? $value : '—' }}</dd>
</dl>
