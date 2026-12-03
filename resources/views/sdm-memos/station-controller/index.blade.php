<x-app-layout title="View All SDMs">
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">View All SDMs</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">Your 10 most recently submitted SDMs.</p>
        </div>
    </x-slot>

    <div class="py-10">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <form id="sdm-filter-form" method="GET" action="{{ route('sdm-memos.index') }}">
                @foreach($filters as $name => $value)
                    @if(! in_array($name, ['deficiency_type', 'serial_number'], true))<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
                @endforeach
            </form>
            <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                @foreach (['S. No.', 'SDM serial number', 'SDM type', 'Deficiency', 'Line', 'Station', 'Submitted on', 'Submitted to', 'Status'] as $heading)
                                    <th scope="col" class="whitespace-nowrap px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        @if($heading === 'SDM serial number')
                                            {{ $heading }}
                                            <x-sdm-serial-search form="sdm-filter-form" />
                                        @elseif($heading === 'Deficiency')
                                            <x-sdm-deficiency-column-filter :options="$deficiencyOptions" :selected="$filters['deficiency_type'] ?? null" />
                                        @else
                                            {{ $heading }}
                                        @endif
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($memos as $memo)
                                @php
                                    $submittedTo = $memo->workflow_version >= 2
                                        ? $memo->stationManagerWorkflowStep
                                        : $memo->stationManagerApproval;
                                    $typeLabel = $memo->service_type === \App\Enums\SdmType::Marshal
                                        ? $memo->service_type->label()
                                        : $memo->service_type->code();
                                    $isPending = $memo->stationControllerStatusLabel() === 'Pending';
                                @endphp
                                <tr>
                                    <td class="px-4 py-4 text-sm font-semibold text-gray-900 dark:text-white">{{ $loop->iteration }}</td>
                                    <td class="min-w-64 px-4 py-4 text-sm text-gray-700 dark:text-gray-200">
                                        <span class="inline-flex items-center gap-2"><a href="{{ route('sdm-memos.show', $memo) }}" class="rounded font-semibold text-emerald-700 hover:underline focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:text-emerald-400">{{ $memo->serial_number ?: '—' }}</a><x-urgent-flag :memo="$memo" /></span>
                                        <x-memo-revert-remarks :memo="$memo" />
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $typeLabel }}</td>
                                    <td class="min-w-64 px-4 py-4 text-sm text-gray-700 dark:text-gray-200">
                                        {{ $memo->deficiencyLabels()->join(', ') ?: '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->line_code ?: ($memo->line_name ?: '—') }}</td>
                                    <td class="px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->station_name ?: '—' }}</td>
                                    <td class="whitespace-nowrap px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->submitted_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                    <td class="px-4 py-4 text-sm text-gray-700 dark:text-gray-200">
                                        <span class="block font-medium text-gray-900 dark:text-white">{{ $submittedTo?->assigned_name ?: '—' }}</span>
                                        @if ($submittedTo?->assigned_employee_number)
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $submittedTo->assigned_employee_number }}</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-4">
                                        <span @class([
                                            'inline-flex rounded-full px-2.5 py-1 text-xs font-semibold',
                                            'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200' => $isPending,
                                            'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200' => ! $isPending,
                                        ])>{{ $memo->stationControllerStatusLabel() }}</span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="9" class="px-5 py-12 text-center text-gray-500 dark:text-gray-400">{{ isset($filters['serial_number']) ? 'No SDM found in this list' : (isset($filters['deficiency_type']) ? 'No SDMs match the selected deficiency.' : 'You have not submitted any SDMs yet.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
