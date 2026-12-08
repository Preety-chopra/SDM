@props(['dashboard', 'summary' => null])

@php
    $filters = $dashboard['filters'];
    $cmcSdmTable = $dashboard['cmc_sdm_table'];
    $total = max(1, $dashboard['total_received']);
    $chartConfig = [
        'monthlyTrend' => $dashboard['monthly_trend'],
        'serviceDistribution' => $dashboard['service_distribution'],
        'statusDistribution' => $dashboard['status_distribution'],
        'chartMemosUrl' => route('dashboard.chart-sdms'),
        'filters' => $filters,
    ];
@endphp

<section aria-labelledby="dashboard-heading" class="flex flex-col gap-6" x-data="workflowRoleDashboardCharts(@js($chartConfig))">
    @if ($summary)
        <h2 class="text-lg font-black text-gray-950 dark:text-white">My assigned SDMs</h2>
    @endif

    <form method="GET" action="{{ route('dashboard') }}" class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800 sm:p-5">
        @foreach ($summary['months'] ?? [] as $month)<input type="hidden" name="summary_months[]" value="{{ $month }}">@endforeach
        @foreach ($summary['types'] ?? [] as $type)<input type="hidden" name="summary_types[]" value="{{ $type }}">@endforeach
        @if(request()->filled('serial_number'))<input type="hidden" name="serial_number" value="{{ request('serial_number') }}">@endif
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.3fr)_minmax(0,1.3fr)_auto] xl:items-end">
            <label class="block">
                <span class="mb-1.5 block text-xs font-bold text-gray-600 dark:text-gray-300">From</span>
                <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="block min-h-10 w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
            </label>
            <label class="block">
                <span class="mb-1.5 block text-xs font-bold text-gray-600 dark:text-gray-300">To</span>
                <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="block min-h-10 w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
            </label>
            <label class="block">
                <span class="mb-1.5 block text-xs font-bold text-gray-600 dark:text-gray-300">Service</span>
                <select name="service_type" class="block min-h-10 w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                    <option value="">All services</option>
                    @foreach ($dashboard['services'] as $service)
                        <option value="{{ $service->value }}" @selected($filters['service_type'] === $service->value)>{{ $service->label() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block">
                <span class="mb-1.5 block text-xs font-bold text-gray-600 dark:text-gray-300">Current status</span>
                <select name="status" class="block min-h-10 w-full rounded-xl border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                    <option value="">All statuses</option>
                    @foreach ($dashboard['statuses'] as $status)
                        <option value="{{ $status->value }}" @selected($filters['status'] === $status->value)>{{ $status->label() }}</option>
                    @endforeach
                </select>
            </label>
            <div class="flex gap-2">
                <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-xl bg-emerald-700 px-4 py-2 text-sm font-bold text-white transition hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500">Apply</button>
                <a href="{{ route('dashboard', $summary ? ['summary_months' => $summary['months'], 'summary_types' => $summary['types']] : []) }}" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 transition hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Reset</a>
            </div>
        </div>
    </form>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['label' => 'Total assigned', 'count' => $dashboard['total_received'], 'tone' => 'emerald'],
            ['label' => 'Pending with me', 'count' => $dashboard['pending_count'], 'tone' => 'amber'],
            ['label' => $dashboard['completed_label'], 'count' => $dashboard['completed_count'], 'tone' => 'cyan'],
            ['label' => 'Returned or cancelled', 'count' => $dashboard['exception_count'], 'tone' => 'rose'],
        ] as $metric)
            <article @class([
                'rounded-2xl border p-5 shadow-sm',
                'border-emerald-700 bg-emerald-700 text-white' => $metric['tone'] === 'emerald',
                'border-amber-200 bg-white dark:border-amber-900 dark:bg-gray-800' => $metric['tone'] === 'amber',
                'border-cyan-200 bg-white dark:border-cyan-900 dark:bg-gray-800' => $metric['tone'] === 'cyan',
                'border-rose-200 bg-white dark:border-rose-900 dark:bg-gray-800' => $metric['tone'] === 'rose',
            ])>
                <p @class(['text-sm font-bold', 'text-white' => $metric['tone'] === 'emerald', 'text-gray-700 dark:text-gray-200' => $metric['tone'] !== 'emerald'])>{{ $metric['label'] }}</p>
                <p @class(['mt-2 text-3xl font-black', 'text-white' => $metric['tone'] === 'emerald', 'text-gray-950 dark:text-white' => $metric['tone'] !== 'emerald'])>{{ $metric['count'] }}</p>
                {{-- <p @class(['mt-3 text-xs font-medium', 'text-emerald-100' => $metric['tone'] === 'emerald', 'text-gray-500 dark:text-gray-400' => $metric['tone'] !== 'emerald'])>{{ round(($metric['count'] / $total) * 100, 1) }}% of selected total</p> --}}
            </article>
        @endforeach
    </div>

    @if ($summary)
        <x-cmc-sdm-summary :summary="$summary" />
    @endif

    <div class="grid grid-cols-1 gap-5 xl:grid-cols-5">
        <article class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800 xl:col-span-3">
            <h2 class="text-lg font-black text-gray-950 dark:text-white">Assigned SDMs over time</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Latest six months, grouped by service type.</p>
            <div class="mt-5 h-72 min-w-0"><canvas x-ref="workflowRoleTrend" role="img" aria-label="Monthly assigned SDMs by service type"></canvas></div>
        </article>
        <article class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800 xl:col-span-2">
            <h2 class="text-lg font-black text-gray-950 dark:text-white">SDMs by service</h2>
            <div class="mx-auto mt-5 h-64 max-w-sm min-w-0"><canvas x-ref="workflowRoleServices" role="img" aria-label="Assigned SDMs grouped by service"></canvas></div>
        </article>
    </div>

    <article class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-800">
        <h2 class="text-lg font-black text-gray-950 dark:text-white">Current workflow status</h2>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Where your assigned SDMs currently sit in the workflow. Select a bar to view its SDMs.</p>
        <div class="mt-5 h-72 min-w-0"><canvas x-ref="workflowRoleStatuses" role="img" aria-label="Assigned SDMs grouped by current workflow status"></canvas></div>
    </article>

    <x-dashboard-sdm-modal :cmc-sdm-table="$cmcSdmTable" />
</section>
