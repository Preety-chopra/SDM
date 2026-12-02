@if($records->total() === 0)
    <p class="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
        No working records found for employee {{ $filters['employee_number'] }} at this agency.
    </p>
@else
    <section class="flex min-w-0 flex-col gap-4 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6 dark:border-gray-700 dark:bg-gray-800">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('employee-history.download', $filters) }}" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Download Excel</a>
        </div>
        <div>
            <h3 id="working-record-heading" class="border border-b-0 border-gray-500 px-3 py-2 text-center text-base font-bold text-gray-950 dark:border-gray-400 dark:text-gray-100">{{ $report->heading }}</h3>
            <div role="region" aria-labelledby="working-record-heading" tabindex="0" class="overflow-x-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500">
                <table aria-labelledby="working-record-heading" class="w-full min-w-[72rem] border-collapse text-left text-sm text-gray-950 dark:text-gray-100">
                    <thead class="bg-gray-300 text-center dark:bg-gray-700">
                        <tr>
                            @foreach($report::COLUMNS as $key => $label)
                                <th scope="col" @class(['border border-gray-500 px-2 py-3 align-middle dark:border-gray-400', 'min-w-52' => $key === 'discrepancies', 'bg-white text-left dark:bg-gray-800' => $key === 'cumulative'])>{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($records as $row)
                            <tr>
                                @foreach($report::COLUMNS as $key => $label)
                                    <td @class(['border border-gray-500 px-2 py-1 align-bottom dark:border-gray-400', 'text-center' => in_array($key, ['sequence', 'date', 'penalty']), 'text-right tabular-nums' => in_array($key, ['points', 'cumulative']), 'whitespace-nowrap' => in_array($key, ['date', 'number', 'aadhaar'])])>
                                        @if($key === 'memo' && isset($row['memo_id']))
                                            <a href="{{ route('sdm-memos.show', $row['memo_id']) }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-300">{{ $row['memo'] }}</a>
                                        @else
                                            <span @class(['whitespace-pre-line [overflow-wrap:anywhere]' => in_array($key, ['discrepancies', 'action'])])>{{ $row[$key] instanceof \DateTimeInterface ? $row[$key]->format('d-M-y') : ($row[$key] ?? '—') }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <p class="text-xs text-gray-600 dark:text-gray-300">Live SDM penalties and points use the latest approved assessment.</p>
        {{ $records->links() }}
    </section>
@endif
