@php($printing = $printing ?? false)
@if($report->rows->isEmpty() && ! filled($filters['serial_number'] ?? null) && empty(array_intersect_key($filters, \App\Support\CmcSdmTableRow::ASSESSMENT_COLUMNS)))
    <p class="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
        {{ filled($filters['serial_number'] ?? null) ? 'No SDM found in this list' : 'No working records found for employee '.$filters['employee_number'].'.' }}
    </p>
@else
    <section class="employee-history-record flex min-w-0 flex-col gap-4 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6 dark:border-gray-700 dark:bg-gray-800">
        @if(! $printing && filled($filters['contractor_id'] ?? null))
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ route('employee-history.download', $filters) }}" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Download Excel</a>
                <a href="{{ route('employee-history.print', $filters) }}" target="_blank" rel="noopener" class="rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600 dark:border-emerald-400 dark:text-emerald-300 dark:hover:bg-gray-900">Print</a>
            </div>
        @endif
        <div>
            <div role="region" aria-labelledby="working-record-heading" tabindex="0" class="overflow-x-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500">
                <div class="min-w-[64rem]">
                    <h3 id="working-record-heading" class="border border-b-0 border-gray-400 px-3 py-1 text-center text-base font-bold text-gray-950 underline dark:border-gray-500 dark:text-gray-100">{{ $report->heading }}</h3>
                    <div class="grid grid-cols-[3fr_2fr] gap-8 border-x border-gray-400 bg-[#e8ebf5] px-3 py-6 text-sm text-gray-950 dark:border-gray-500 dark:bg-gray-900 dark:text-gray-100">
                        @foreach([['name', 'number', 'aadhaar'], ['contractor', 'contract']] as $keys)
                            <dl class="grid content-start grid-cols-[auto_1fr] gap-x-6 gap-y-1">
                                @foreach($keys as $key)
                                    <dt>{{ $report::DETAIL_LABELS[$key] }}</dt>
                                    <dd class="whitespace-pre-line font-bold [overflow-wrap:anywhere]">{{ filled($report->details[$key]) ? $report->details[$key] : '—' }}</dd>
                                @endforeach
                            </dl>
                        @endforeach
                    </div>
                    <table data-server-paginated aria-labelledby="working-record-heading" class="employee-working-record w-full bg-[#e8ebf5] text-left text-sm text-gray-950 dark:bg-gray-900 dark:text-gray-100">
                        <thead class="text-center">
                            <tr>
                                @foreach($report::COLUMNS as $key => $label)
                                    <th scope="col" @class(['px-2 py-3 align-middle', 'w-1/5 min-w-48' => $key === 'discrepancies', 'min-w-40' => $key === 'action'])>
                                        @if(! $printing && $key === 'date')<x-table-date-sort column="incident_date" :label="$label" />@endif
                                        @if(! $printing && ($field = array_search($key, \App\Support\AssessmentColumnFilters::REPORT_FIELDS, true)))
                                            <x-assessment-column-filter :field="$field" :label="$label" :options="$assessmentFilterOptions[$field] ?? []" :selected="$filters[$field] ?? ''" tone="plain" />
                                        @else
                                            {{ $label }}
                                        @endif
                                    </th>
                                    @if($key === 'sequence')
                                        <th scope="col" class="px-2 py-3 align-middle">SDM serial number @unless($printing)<x-sdm-serial-search />@endunless</th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($printing ? $report->rows : $records) as $row)
                                <tr @class(['bg-yellow-100 text-yellow-950 dark:bg-yellow-200 dark:text-yellow-950' => $row['pending'] ?? false])>
                                    @foreach($report::COLUMNS as $key => $label)
                                        <td @class(['px-2 py-1 align-bottom', 'text-center' => in_array($key, ['sequence', 'date', 'penalty']), 'text-right tabular-nums' => in_array($key, ['points', 'cumulative']), 'whitespace-nowrap' => $key === 'date'])>
                                            @if($key === 'sequence' && isset($row['memo_id']))
                                                <a href="{{ route('sdm-memos.show', $row['memo_id']) }}" aria-label="View SDM {{ $row['memo'] }}" @class(['font-semibold hover:underline', 'text-yellow-950' => $row['pending'] ?? false, 'text-emerald-700 dark:text-emerald-300' => ! ($row['pending'] ?? false)])>{{ $row['sequence'] }}</a>
                                            @else
                                                <span @class(['whitespace-pre-line [overflow-wrap:anywhere]' => in_array($key, ['discrepancies', 'action'])])>{{ $row[$key] instanceof \DateTimeInterface ? \App\Support\IncidentDateTime::format($row[$key], $row['incident_time'] ?? null, 'd-M-y') : ($row[$key] ?? '—') }}</span>
                                            @endif
                                        </td>
                                        @if($key === 'sequence')
                                            <td class="whitespace-nowrap px-2 py-1 align-bottom">{{ $row['memo'] ?? '—' }}</td>
                                        @endif
                                    @endforeach
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($report::COLUMNS) + 1 }}" class="px-3 py-6 text-center">No SDM found in this list</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <p class="text-xs text-gray-600 dark:text-gray-300">Yellow rows are under process/scrutiny. Their proposed points use the latest assessment or discrepancy points and are excluded from cumulative awarded points. Other live SDM penalties and points use the latest approved assessment.</p>
        @unless($printing)
            {{ $records->links() }}
        @endunless
    </section>
@endif
