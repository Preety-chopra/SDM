@props(['summary'])

<div class="overflow-x-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500 print:overflow-visible" role="region" aria-label="CMC SDM summary report" tabindex="0">
    <table class="w-full text-center text-sm text-gray-700 dark:text-gray-200 print:text-black">
        <caption class="sr-only">Submitted SDMs by month and type, with current pending stages, processed counts and totals.</caption>
        <thead>
            <tr>
                <th scope="col" rowspan="2" class="px-3 py-3">S. No.</th>
                <th scope="col" rowspan="2" class="min-w-28 px-3 py-3">SDM raised in month</th>
                <th scope="col" rowspan="2" class="px-3 py-3">SDM type</th>
                <th scope="colgroup" colspan="{{ count($summary['columns']) }}" class="px-3 py-2">Pending</th>
                <th scope="col" rowspan="2" class="px-3 py-3">Processed</th>
                <th scope="col" rowspan="2" class="px-3 py-3">Total SDM</th>
            </tr>
            <tr>
                @foreach ($summary['columns'] as $label)
                    <th scope="col" class="min-w-24 px-3 py-3">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @php($serial = 0)
            @foreach ($summary['periods'] as $period)
            @forelse ($period['rows'] as $row)
                <tr class="odd:bg-gray-50 dark:odd:bg-gray-900/40">
                    <x-table-serial-cell :number="++$serial" />
                    <th scope="row" class="whitespace-nowrap px-3 py-3 font-semibold">{{ $row['month_label'] }}</th>
                    <td class="px-3 py-3 font-bold">{{ $row['type'] }}</td>
                    @foreach ($row['pending'] as $count)
                        <td class="px-3 py-3 tabular-nums">{{ $count }}</td>
                    @endforeach
                    <td class="px-3 py-3 tabular-nums">{{ $row['processed'] }}</td>
                    <td class="px-3 py-3 font-bold tabular-nums">{{ $row['total'] }}</td>
                </tr>
            @empty
                <tr>
                    <x-table-serial-cell :number="++$serial" />
                    <th scope="row" class="whitespace-nowrap px-3 py-3 font-semibold">{{ $period['label'] }}</th>
                    <td colspan="{{ count($summary['columns']) + 3 }}" class="px-4 py-5 text-gray-500 dark:text-gray-400">No SDMs for the selected types.</td>
                </tr>
            @endforelse
            @endforeach
        </tbody>
        <tfoot class="bg-emerald-50 font-bold dark:bg-emerald-950/40">
            <tr>
                <th scope="row" colspan="3" class="px-3 py-3">Grand total</th>
                @foreach ($summary['totals']['pending'] as $count)
                    <td class="px-3 py-3 tabular-nums">{{ $count }}</td>
                @endforeach
                <td class="px-3 py-3 tabular-nums">{{ $summary['totals']['processed'] }}</td>
                <td class="px-3 py-3 tabular-nums">{{ $summary['totals']['total'] }}</td>
            </tr>
        </tfoot>
    </table>
</div>
