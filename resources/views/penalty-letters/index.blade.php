<x-app-layout title="Generate Penalty Letter">
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-900 dark:text-white">Generate Penalty Letter</h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
            Open a Dy. HOD/CMC-approved memo in a new tab to view its letter or issue a signed letter for an SDM assigned to you.
        </p>
    </x-slot>

    @php
        $tabs = ['pending' => 'Pending SDMs', 'processed' => 'Processed SDMs'];
        $selectClass = 'w-full rounded-lg border-gray-300 bg-white py-2 text-sm font-normal text-gray-900 focus:border-emerald-600 focus:ring-emerald-600 dark:border-gray-600 dark:bg-gray-900 dark:text-white';
        $buttonClass = 'rounded-lg px-3 py-2 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 disabled:cursor-not-allowed disabled:opacity-50';
        $outlineClass = $buttonClass.' border border-gray-300 hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-700';
        $primaryClass = $buttonClass.' border border-transparent bg-emerald-700 text-white hover:bg-emerald-800';
    @endphp

    <form method="POST" action="{{ route('penalty-letters.index', ['tab' => $tab]) }}" autocomplete="off"
        class="mx-auto flex max-w-screen-2xl flex-col gap-4 px-4 py-6 text-sm text-gray-900 sm:px-6 lg:px-8 dark:text-gray-100">
        @csrf
        {{-- Enter in a column filter should apply it on the current tab. --}}
        <button type="submit" hidden>Apply filters</button>
        <x-input-error :messages="$errors->all()" role="alert" />

        <div class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
            <nav aria-label="Penalty letter status" class="flex border-b border-gray-200 px-2 sm:px-4 dark:border-gray-700">
                @foreach($tabs as $key => $label)
                    <button type="submit" formaction="{{ route('penalty-letters.index', ['tab' => $key]) }}"
                        @if($tab === $key) aria-current="page" @endif
                        @class([
                            'flex-1 border-b-2 px-3 py-3 font-semibold focus-visible:outline-emerald-600 sm:flex-none',
                            'border-emerald-600 text-emerald-700 dark:border-emerald-400 dark:text-emerald-300' => $tab === $key,
                            'border-transparent text-gray-600 hover:border-gray-300 hover:text-gray-900 dark:text-gray-300 dark:hover:text-white' => $tab !== $key,
                        ])>{{ $label }}</button>
                @endforeach
            </nav>

            <div class="flex flex-wrap items-end gap-3 p-4">
                <label class="grid min-w-0 basis-full gap-1 font-semibold sm:min-w-52 sm:flex-1">
                    Contractor
                    <select name="contractor_id" class="{{ $selectClass }} truncate">
                        <option value="">All contractors</option>
                        @foreach($contractors as $contractor)
                            <option value="{{ $contractor->id }}" @selected($contractorId === $contractor->id)>{{ $contractor->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="grid gap-1 font-semibold">
                    Submission date
                    <select name="direction" class="{{ $selectClass }}">
                        <option value="desc" @selected($direction === 'desc')>Newest first</option>
                        <option value="asc" @selected($direction === 'asc')>Oldest first</option>
                    </select>
                </label>
                <label class="grid gap-1 font-semibold">
                    Rows per page
                    <select name="per_page" class="{{ $selectClass }}">
                        @foreach(\App\Support\TablePagination::OPTIONS as $size)
                            <option value="{{ $size }}" @selected($size === $rows->perPage())>{{ $size }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="{{ $primaryClass }}">Apply filters</button>
                <a href="{{ route('penalty-letters.index', ['tab' => $tab]) }}" class="px-2 py-2 font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Clear filters</a>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h3 class="font-semibold">{{ $tabs[$tab] }} <span class="tabular-nums">({{ $rows->total() }})</span></h3>
                <p class="text-xs text-gray-600 dark:text-gray-300">Excel and print include all matching rows across pages.</p>
            </div>
            <div x-data="{ selected: @js($selected) }" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="choose_columns" value="1">
                <button type="button" popovertarget="penalty-columns" aria-haspopup="dialog" class="{{ $outlineClass }}">
                    Choose columns (<span x-text="selected.length">{{ count($selected) }}</span>)
                </button>
                <div id="penalty-columns" popover="auto" role="dialog" aria-labelledby="penalty-columns-label"
                    class="table-column-options w-80 rounded-xl border border-gray-200 bg-white p-4 text-gray-900 shadow-xl dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                    <div class="flex items-center justify-between gap-2">
                        <h4 id="penalty-columns-label" class="font-semibold">Columns for Excel and print</h4>
                        <button type="button" popovertarget="penalty-columns" popovertargetaction="hide" aria-label="Close column chooser" class="rounded px-2 py-1 text-lg">&times;</button>
                    </div>
                    <div class="my-2 flex gap-4 font-semibold">
                        <button type="button" @click="selected = @js(array_keys($columns))" class="text-emerald-700 underline dark:text-emerald-300">Select all</button>
                        <button type="button" @click="selected = []" class="underline">Clear all</button>
                    </div>
                    @foreach($columns as $key => $label)
                        <label class="flex cursor-pointer items-center gap-3 rounded-lg p-2 hover:bg-gray-50 dark:hover:bg-gray-800">
                            <input type="checkbox" name="columns[]" value="{{ $key }}" x-model="selected" @checked(in_array($key, $selected, true))
                                class="rounded border-gray-300 text-emerald-700 focus:ring-emerald-600 dark:border-gray-600 dark:bg-gray-800">
                            {{ $label }}
                        </label>
                    @endforeach
                    <button type="button" popovertarget="penalty-columns" popovertargetaction="hide" class="{{ $primaryClass }} mt-2 w-full">Done</button>
                </div>
                <button type="submit" formaction="{{ route('penalty-letters.download', ['tab' => $tab]) }}"
                    :disabled="!selected.length" class="{{ $primaryClass }}">Download Excel</button>
                <button type="submit" formaction="{{ route('penalty-letters.print', ['tab' => $tab]) }}" formtarget="_blank"
                    :disabled="!selected.length" class="{{ $outlineClass }}">Print table</button>
            </div>
        </div>

        <x-scrollable-table :label="$tabs[$tab]">
            <table x-ref="table" data-table-output-ignore data-server-paginated class="w-full text-left">
                <caption class="sr-only">{{ $tabs[$tab] }} approved by Dy. HOD/CMC</caption>
                <thead>
                    <tr>
                        @foreach($columns as $key => $label)
                            <th scope="col" @if($key === 'date') aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif
                                @class([
                                    'p-2 align-bottom text-xs font-semibold',
                                    'min-w-20' => $key === 'sequence',
                                    'min-w-24' => $key === 'line',
                                    'min-w-36' => in_array($key, ['date', 'station', 'number', 'penalty']),
                                    'min-w-44' => in_array($key, ['memo', 'name', 'aadhaar', 'action']),
                                    'min-w-64' => $key === 'discrepancies',
                                ])>
                                {{ $label }}
                                <input type="search" name="filters[{{ $key }}]" value="{{ $filters[$key] ?? '' }}" aria-label="Filter {{ $label }}"
                                    @if($key === 'sequence') inputmode="numeric" @elseif($key === 'penalty') inputmode="decimal" @endif
                                    placeholder="{{ match ($key) { 'date' => 'DD-MMM-YYYY', 'sequence', 'penalty' => 'Exact', default => 'Filter' } }}"
                                    class="mt-2 block w-full min-w-0 rounded-md border-transparent bg-white px-2 py-1.5 text-xs font-normal text-gray-900 placeholder:text-gray-500 focus:border-emerald-600 focus:ring-emerald-600 dark:bg-gray-900 dark:text-white dark:placeholder:text-gray-400">
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr class="align-top even:bg-gray-50 hover:bg-emerald-50 dark:even:bg-gray-900 dark:hover:bg-emerald-950">
                            @foreach($columns as $key => $label)
                                <td @class([
                                    'px-3 py-3',
                                    'whitespace-nowrap tabular-nums' => in_array($key, ['sequence', 'date', 'number', 'aadhaar', 'penalty']),
                                    'text-right' => in_array($key, ['sequence', 'penalty']),
                                    '[overflow-wrap:anywhere]' => in_array($key, ['memo', 'station', 'name', 'discrepancies']),
                                ])>
                                    @if($key === 'memo')
                                        <a href="{{ route('sdm-memos.show', $row['id']) }}#penalty-letter" target="_blank" rel="noopener noreferrer"
                                            class="font-semibold text-emerald-700 underline underline-offset-2 hover:text-emerald-900 dark:text-emerald-300 dark:hover:text-emerald-100">{{ $row[$key] }}<span class="sr-only"> (opens in a new tab)</span></a>
                                    @elseif($key === 'discrepancies')
                                        <span class="whitespace-pre-line">{{ $row[$key] }}</span>
                                    @else
                                        {{ $row[$key] }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($columns) }}" class="px-4 py-8 text-gray-600 dark:text-gray-300">No {{ $tab }} SDMs match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </x-scrollable-table>

        @if($rows->hasPages())
            <nav aria-label="Penalty letter pages" class="flex flex-wrap items-center justify-between gap-2">
                <button type="submit" name="page" value="{{ $rows->currentPage() - 1 }}" @disabled($rows->onFirstPage()) class="{{ $outlineClass }}">Previous</button>
                <span>Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }}</span>
                <button type="submit" name="page" value="{{ $rows->currentPage() + 1 }}" @disabled(! $rows->hasMorePages()) class="{{ $outlineClass }}">Next</button>
            </nav>
        @endif
    </form>
</x-app-layout>
