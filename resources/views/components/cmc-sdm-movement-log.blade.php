@props(['rows', 'filters'])

@php
    $columns = \App\Services\CmcSdmMovementLogService::COLUMNS;
    $sort = request('log_sort', 'received_at');
    $direction = request('log_direction', 'desc');
@endphp

<section aria-labelledby="cmc-sdm-movement-log-heading" class="flex min-w-0 flex-col gap-4 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800 sm:p-5">
    <div class="flex flex-col gap-2">
        <h2 id="cmc-sdm-movement-log-heading" class="text-lg font-black text-gray-950 dark:text-white">My SDM movement log</h2>
        {{-- <p class="text-sm text-gray-500 dark:text-gray-400">Receipts and onward handoffs for SDMs you have acted on, including repeat workflow visits. Uses the dashboard From/To dates for the date received. Dates and times are in {{ config('app.timezone') }}.</p> --}}
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $rows->count() }} entries · {{ $filters['date_from'] }} to {{ $filters['date_to'] }}</p>
    </div>

    <form method="GET" action="{{ route('dashboard') }}#cmc-sdm-movement-log-heading" class="flex flex-wrap items-end gap-3">
        <x-pagination-query :values="[...request()->except(['log_sort', 'log_direction', 'page']), 'date_from' => $filters['date_from'], 'date_to' => $filters['date_to']]" />
        <label class="flex flex-col gap-1 text-sm font-semibold text-gray-700 dark:text-gray-300">
            <span>Sort log by</span>
            <select name="log_sort" class="rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                @foreach ($columns as $key => $label)
                    <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="flex flex-col gap-1 text-sm font-semibold text-gray-700 dark:text-gray-300">
            <span>Sort direction</span>
            <select name="log_direction" class="rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                <option value="asc" @selected($direction === 'asc')>Ascending</option>
                <option value="desc" @selected($direction === 'desc')>Descending</option>
            </select>
        </label>
        <button type="submit" class="min-h-10 rounded-xl bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500">Sort log</button>
    </form>

    <div class="flex min-w-0 flex-col gap-3">
      <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-gray-700">
        <table aria-labelledby="cmc-sdm-movement-log-heading" class="w-full text-left text-sm text-gray-700 dark:text-gray-200">
            <thead class="bg-gray-50 text-xs uppercase text-gray-600 dark:bg-gray-900 dark:text-gray-300">
                <tr>
                    @foreach ($columns as $key => $label)
                        <th scope="col" aria-sort="{{ $sort === $key ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}" class="whitespace-nowrap px-4 py-3">
                            <a href="{{ route('dashboard', [...request()->except('page'), 'date_from' => $filters['date_from'], 'date_to' => $filters['date_to'], 'log_sort' => $key, 'log_direction' => $sort === $key && $direction === 'asc' ? 'desc' : 'asc']) }}#cmc-sdm-movement-log-heading" class="inline-flex items-center gap-2 rounded focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500">
                                {{ $label }}
                                <span aria-hidden="true" data-export-ignore>{{ $sort === $key ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span>
                            </a>
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse ($rows as $row)
                    <tr class="hover:bg-emerald-50/50 dark:hover:bg-gray-700/50">
                        <td class="whitespace-nowrap px-4 py-3 font-bold"><a href="{{ route('sdm-memos.show', $row['memo_id']) }}" class="rounded text-emerald-700 underline underline-offset-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500 dark:text-emerald-400">{{ $row['serial_number'] }}</a></td>
                        <td class="whitespace-nowrap px-4 py-3">{{ $row['received_at']->format('d M Y H:i') }}</td>
                        <td class="px-4 py-3">{{ $row['sent_to'] ?? '—' }}</td>
                        <td class="whitespace-nowrap px-4 py-3">{{ $row['sent_at']?->format('d M Y H:i') ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-gray-500 dark:text-gray-400">No SDMs you have acted on match the dashboard filters.</td></tr>
                @endforelse
            </tbody>
        </table>
      </div>
    </div>
</section>
