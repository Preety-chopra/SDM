@props(['label', 'count', 'parameters', 'urgent' => false])

<a href="{{ route('sdm-memos.index', $parameters) }}" @class([
    'block rounded-xl border p-4 transition focus:outline-none focus:ring-2 focus:ring-offset-2 dark:focus:ring-offset-gray-800',
    'border-gray-200 bg-gray-50 hover:border-emerald-400 hover:bg-emerald-50 focus:ring-emerald-500 dark:border-gray-700 dark:bg-gray-900 dark:hover:border-emerald-600 dark:hover:bg-emerald-950' => ! $urgent,
    'border-red-200 bg-red-50 hover:border-red-400 hover:bg-red-100 focus:ring-red-500 dark:border-red-900 dark:bg-red-950/40 dark:hover:border-red-700 dark:hover:bg-red-950' => $urgent,
])>
    <dl>
        <dt @class(['text-sm font-semibold', 'text-gray-600 dark:text-gray-300' => ! $urgent, 'text-red-700 dark:text-red-300' => $urgent])>{{ $label }}</dt>
        <dd @class(['mt-2 text-3xl font-black', 'text-gray-950 dark:text-white' => ! $urgent, 'text-red-700 dark:text-red-300' => $urgent])>{{ $count }}</dd>
    </dl>
</a>
