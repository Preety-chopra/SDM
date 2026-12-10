<x-app-layout :title="$title ?? 'AFT Cash Check Reports'">
    @isset($title)
        <x-slot name="topbarHeading">
            <h1 id="dashboard-heading" class="truncate text-xl font-bold tracking-tight text-gray-950 sm:text-3xl dark:text-white">{{ $title }}</h1>
        </x-slot>
    @else
        <x-slot name="header"><div class="flex flex-wrap items-center justify-between gap-3"><div><h1 class="text-xl font-bold text-gray-900 dark:text-white">AFT Cash Check Reports</h1><p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Cash inspections and review progress.</p></div>@can('create', \App\Models\AftCashCheckReport::class)<a href="{{ route('aft-cash-check-reports.create') }}" class="rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800">New cash-check report</a>@endcan</div></x-slot>
    @endisset
    <div class="py-8"><div class="mx-auto flex max-w-7xl flex-col gap-5 px-4 sm:px-6 lg:px-8">
        <x-auth-session-status :status="session('status')" />
        <x-input-error :messages="$errors->all()" />
        @isset($sdmChart)
            <x-dashboard-chart-filters :filters="$sdmChartFilters" />
            <x-assigned-sdm-chart :distribution="$sdmChart" />
        @endisset
        <nav class="flex gap-3" aria-label="Cash-check report filters"><a href="{{ route('aft-cash-check-reports.index') }}" @if(! $pending) aria-current="page" @endif class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800">All my reports</a><a href="{{ route('aft-cash-check-reports.index', ['pending' => 1]) }}" @if($pending) aria-current="page" @endif class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800">Pending with me</a></nav>
        <div class="overflow-x-auto rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"><table data-server-paginated class="w-full text-left text-sm"><thead class="bg-gray-50 text-gray-600 dark:bg-gray-900 dark:text-gray-300"><tr><x-table-serial-heading />@foreach(['Report', 'Period', 'Cash checks', 'Submitted by', 'Status / current reviewer', 'Submitted on'] as $heading)<th scope="col" class="whitespace-nowrap px-5 py-4 font-semibold">{{ $heading }}</th>@endforeach</tr></thead><tbody class="divide-y divide-gray-100 dark:divide-gray-700">
            @forelse($reports as $report)<tr><x-table-serial-cell :number="$reports->firstItem() + $loop->index" /><td class="whitespace-nowrap px-5 py-4"><a href="{{ route('aft-cash-check-reports.show', $report) }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">{{ $report->report_number }}</a></td><td class="whitespace-nowrap px-5 py-4 text-gray-600 dark:text-gray-300">{{ $report->period_from?->format('d-m-Y') ?? '—' }} – {{ $report->period_to?->format('d-m-Y') ?? '—' }}</td><td class="px-5 py-4 text-gray-600 dark:text-gray-300">{{ $report->entries_count }}</td><td class="px-5 py-4 text-gray-600 dark:text-gray-300">{{ $report->creator_name }}</td><td class="min-w-48 px-5 py-4 text-gray-700 dark:text-gray-200"><strong>{{ str($report->status)->headline() }}</strong>@if($report->currentStep)<span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ $report->currentStep->stage->label() }} · {{ $report->currentStep->assigned_name ?? 'Awaiting staff assignment' }}</span>@endif</td><td class="whitespace-nowrap px-5 py-4 text-gray-600 dark:text-gray-300">{{ $report->submitted_at?->format('d-m-Y H:i') ?? 'Draft' }}</td></tr>
            @empty<tr><td colspan="7" class="px-5 py-12 text-center text-gray-500 dark:text-gray-400">{{ $pending ? 'No cash-check reports are awaiting your action.' : 'No cash-check reports are available.' }}</td></tr>@endforelse
        </tbody></table></div>{{ $reports->links() }}
    </div></div>
</x-app-layout>
