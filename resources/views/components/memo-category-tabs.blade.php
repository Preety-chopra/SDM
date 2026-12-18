@props(['tabs', 'category' => null, 'filters' => [], 'pendingStage' => null])

<nav aria-label="SDM categories" class="mb-5 overflow-x-auto">
    <div @class([
        'inline-flex min-w-full gap-1 rounded-xl border border-gray-200 bg-gray-100 p-1 sm:min-w-0 dark:border-gray-700 dark:bg-gray-900',
        'flex-wrap' => count($tabs) > 3,
    ])>
        @foreach ($tabs as $tab)
            @php
                $tabIsActive = $category === $tab['category']
                    || ($tab['category'] === 'pending_action' && $category === 'urgent_pending_action');
                $tabParameters = array_filter([
                    ...$filters,
                    'pending_stage' => $pendingStage?->value,
                    'category' => $tab['category'],
                ], filled(...));
            @endphp
            <a
                href="{{ route('sdm-memos.index', $tabParameters) }}"
                @if($tabIsActive) aria-current="page" @endif
                @class([
                    'flex-1 whitespace-nowrap rounded-lg px-4 py-2.5 text-center text-sm font-semibold transition focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 sm:flex-none dark:focus:ring-offset-gray-900',
                    'bg-white text-emerald-800 shadow-sm dark:bg-gray-800 dark:text-emerald-300' => $tabIsActive,
                    'text-gray-600 hover:bg-white/70 hover:text-gray-950 dark:text-gray-300 dark:hover:bg-gray-800/70 dark:hover:text-white' => ! $tabIsActive,
                ])
            >{{ $tab['label'] }}</a>
        @endforeach
    </div>
</nav>
