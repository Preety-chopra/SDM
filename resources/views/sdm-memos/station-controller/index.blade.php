<x-app-layout :title="$category === 'reverted' ? 'Reverted SDMs' : 'View All SDMs'">
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">{{ $category === 'reverted' ? 'Reverted SDMs' : 'View All SDMs' }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $category === 'reverted' ? 'Your SDMs currently reverted to the Station Manager, most recent first.' : 'Your submitted SDMs, most recent first.' }}</p>
        </div>
    </x-slot>

    @php
        $serialSuggestions = $memos->pluck('serial_number')->filter()->mapWithKeys(fn ($serial) => [$serial => $serial]);
        $recipientSuggestions = $memos->mapWithKeys(function ($memo) {
            $recipient = $memo->workflow_version >= 2 ? $memo->stationManagerWorkflowStep : $memo->stationManagerApproval;
            $number = $recipient?->assigned_employee_number;
            $name = $recipient?->assigned_name;

            return filled($number) || filled($name) ? [($number ?: $name) => $name ?: $number] : [];
        });
    @endphp

    <div class="py-6">
        <div class="mx-auto max-w-none px-4">
            <x-memo-category-tabs :tabs="[['category' => null, 'label' => 'View All'], ['category' => 'reverted', 'label' => 'Reverted SDMs']]" :category="$category" :filters="$filters" />
            <form id="sdm-filter-form" method="GET" action="{{ route('sdm-memos.index') }}">
                @if($category)<input type="hidden" name="category" value="{{ $category }}">@endif
                @foreach($filters as $name => $value)
                    @if(! in_array($name, ['serial_number', 'deficiency_type', 'service_type', 'line_code', 'station_id', 'submitted_date_from', 'submitted_date_to', 'updated_date', 'submitted_to', 'status'], true))<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
                @endforeach
            </form>
            <div class="mb-3 flex justify-end">
                <a href="{{ route('sdm-memos.index', ['category' => $category]) }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-emerald-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-emerald-300">Clear filters</a>
            </div>
            <x-input-error :messages="$errors->all()" class="mb-3" />
            <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="overflow-x-auto">
                    <table data-server-paginated class="sdm-table min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                @foreach (['S. No.', 'SDM serial number', 'SDM type', 'Deficiency', 'Line', 'Station', 'Submitted on', 'Submitted to', 'Status', 'Last Updated On'] as $heading)
                                    <th scope="col" class="whitespace-nowrap px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        @if($heading === 'Submitted on')<x-table-date-sort column="submitted_at" :label="$heading" />@endif
                                        @if($heading === 'Last Updated On')<x-table-date-sort column="updated_at" :label="$heading" />@endif
                                        @if($heading === 'Last Updated On')
                                            <x-sdm-date-column-filter label="Last Updated On" name="updated_date" :value="$filters['updated_date'] ?? ''" />
                                        @elseif($heading === 'SDM serial number')
                                            {{ $heading }}
                                            <x-sdm-serial-search form="sdm-filter-form" :suggestions="$serialSuggestions" />
                                        @elseif($heading === 'Deficiency')
                                            <x-sdm-deficiency-column-filter :options="$deficiencyOptions" :selected="$filters['deficiency_type'] ?? null" />
                                        @elseif($heading === 'SDM type')
                                            <x-column-filter-dropdown label="SDM type" :active="filled($filters['service_type'] ?? null)">
                                                <select form="sdm-filter-form" name="service_type" aria-label="Filter by SDM type" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                                                    <option value="">All types</option>
                                                    @foreach($sdmTypes as $type)<option value="{{ $type->value }}" data-search-label="{{ $type->label() }}" @selected(($filters['service_type'] ?? '') === $type->value)>{{ $type->code() }}</option>@endforeach
                                                </select>
                                            </x-column-filter-dropdown>
                                        @elseif($heading === 'Line')
                                            <x-column-filter-dropdown label="Line" :active="filled($filters['line_code'] ?? null)">
                                                <select form="sdm-filter-form" name="line_code" aria-label="Filter by line" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                                                    <option value="">All lines</option>
                                                    @foreach($lines as $line)<option value="{{ $line->code }}" data-search-label="{{ $line->name }}" data-option-detail="{{ $line->name }}" @selected(($filters['line_code'] ?? '') === $line->code)>{{ \App\Support\LineCode::display($line->code) }}</option>@endforeach
                                                </select>
                                            </x-column-filter-dropdown>
                                        @elseif($heading === 'Station')
                                            <x-column-filter-dropdown label="Station" :active="filled($filters['station_id'] ?? null)" width="w-96">
                                                <x-station-line-filter form="sdm-filter-form" :stations="$stations" :line-code="$filters['line_code'] ?? ''" :station-id="$filters['station_id'] ?? ''" :show-name="true" aria-label="Filter by station" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" />
                                            </x-column-filter-dropdown>
                                        @elseif($heading === 'Submitted on')
                                            <x-column-filter-dropdown label="Submitted on" :active="filled($filters['submitted_date_from'] ?? null) || filled($filters['submitted_date_to'] ?? null)">
                                                <fieldset aria-label="Submission date range" class="grid gap-3">
                                                    <label class="grid gap-1 text-xs font-semibold text-gray-600 dark:text-gray-300">From<input form="sdm-filter-form" name="submitted_date_from" type="date" autocomplete="off" value="{{ $filters['submitted_date_from'] ?? '' }}" aria-label="Submitted from" class="block w-full rounded-md border-gray-300 text-sm font-normal dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"></label>
                                                    <label class="grid gap-1 text-xs font-semibold text-gray-600 dark:text-gray-300">Till<input form="sdm-filter-form" name="submitted_date_to" type="date" autocomplete="off" value="{{ $filters['submitted_date_to'] ?? '' }}" aria-label="Submitted till" class="block w-full rounded-md border-gray-300 text-sm font-normal dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"></label>
                                                </fieldset>
                                                <button form="sdm-filter-form" type="submit" class="mt-3 w-full rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Apply date range</button>
                                            </x-column-filter-dropdown>
                                        @elseif($heading === 'Submitted to')
                                            <x-column-filter-dropdown label="Submitted to" :active="filled($filters['submitted_to'] ?? null)">
                                                <x-sdm-filter-datalist id="sdm-recipient-options" :options="$recipientSuggestions">
                                                    <x-text-input form="sdm-filter-form" name="submitted_to" type="search" aria-label="Filter by submitted to" :value="$filters['submitted_to'] ?? ''" list="sdm-recipient-options" autocomplete="off" maxlength="100" placeholder="Name or employee number" class="block w-full bg-white text-sm text-gray-900" />
                                                </x-sdm-filter-datalist>
                                                <button form="sdm-filter-form" type="submit" class="mt-3 w-full rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Apply recipient filter</button>
                                            </x-column-filter-dropdown>
                                        @elseif($heading === 'Status')
                                            <x-column-filter-dropdown label="Status" :active="filled($filters['status'] ?? null)">
                                                <select form="sdm-filter-form" name="status" aria-label="Filter by status" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                                                    <option value="">All statuses</option>
                                                    @foreach($statuses as $status)<option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>@endforeach
                                                </select>
                                            </x-column-filter-dropdown>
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
                                    <td class="px-4 py-4 text-sm font-semibold text-gray-900 dark:text-white">{{ $memos->firstItem() + $loop->index }}</td>
                                    <td class="sdm-table-serial px-4 py-4 text-sm text-gray-700 dark:text-gray-200">
                                        <span class="inline-flex flex-wrap items-center gap-1"><a href="{{ route('sdm-memos.show', $memo) }}" class="rounded font-semibold text-emerald-700 hover:underline focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:text-emerald-400">{{ $memo->serial_number ?: '—' }}</a><x-urgent-flag :memo="$memo" /></span>
                                        <x-memo-revert-remarks :memo="$memo" />
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $typeLabel }}</td>
                                    <td class="sdm-table-description px-4 py-4 text-sm text-gray-700 dark:text-gray-200" data-export-value="{{ $memo->deficiencyLabels()->join(', ') ?: '—' }}">
                                        <x-sdm-deficiency-list :labels="$memo->deficiencyLabels()" />
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ \App\Support\LineCode::display($memo->line_code) ?: ($memo->line_name ?: '—') }}</td>
                                    <td class="px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->station_name ?: '—' }}</td>
                                    <td class="sdm-table-date px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->submitted_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                    <td class="px-4 py-4 text-sm text-gray-700 dark:text-gray-200">
                                        <span class="block font-medium text-gray-900 dark:text-white">{{ $submittedTo?->assigned_name ?: '—' }}</span>
                                        @if ($submittedTo?->assigned_employee_number)
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $submittedTo->assigned_employee_number }}</span>
                                        @endif
                                    </td>
                                    <td class="sdm-table-status px-4 py-4">
                                        <span @class([
                                            'inline-flex rounded-md px-2.5 py-1 text-xs font-semibold',
                                            'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200' => $isPending,
                                            'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200' => ! $isPending,
                                        ])>{{ $memo->revertedStageLabel(auth()->user()) ?? $memo->stationControllerStatusLabel() }}</span>
                                    </td>
                                    <td class="sdm-table-date px-4 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->updated_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="10" class="px-5 py-12 text-center text-gray-500 dark:text-gray-400">{{ isset($filters['serial_number']) ? 'No SDM found in this list' : (count($filters) ? 'No SDMs match the selected filters.' : ($category === 'reverted' ? 'No reverted SDMs found.' : 'You have not submitted any SDMs yet.')) }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                    {{ $memos->links() }}
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
