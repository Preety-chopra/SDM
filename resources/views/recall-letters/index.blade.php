<x-app-layout title="Recall letters">
    <x-slot name="header"><h1 class="text-xl font-semibold text-gray-900 dark:text-white">Recall letters</h1></x-slot>
    <div class="mx-auto grid max-w-5xl gap-8 px-4 py-8 text-gray-900 sm:px-6 dark:text-gray-100">
        @can(\App\Enums\UserPermission::ManageRecallLetters->value)
        @php($selectedAgency = (int) ($filters['contractor_id'] ?? 0))
        <section class="grid gap-4" aria-labelledby="recall-queue-heading">
            <h2 id="recall-queue-heading" class="text-lg font-semibold">Approved recalls awaiting a letter</h2>
            <form method="GET" action="{{ route('recall-letters.index') }}" class="grid gap-3 rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
                @if ($selectedAgency)
                    <input type="hidden" name="contractor_id" value="{{ $selectedAgency }}">
                @endif
                <div class="flex flex-wrap items-end gap-3">
                    <div class="grid w-full gap-1 sm:w-auto">
                        <x-input-label for="date_from" value="From date" />
                        <x-text-input id="date_from" name="date_from" type="date" :value="$dates['date_from'] ?? ''" aria-describedby="recall-date-help" />
                    </div>
                    <div class="grid w-full gap-1 sm:w-auto">
                        <x-input-label for="date_to" value="To date" />
                        <x-text-input id="date_to" name="date_to" type="date" :value="$dates['date_to'] ?? ''" aria-describedby="recall-date-help" />
                    </div>
                    <x-primary-button>Apply dates</x-primary-button>
                    @if ($dates)
                        <a class="px-2 py-2 text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300" href="{{ route('recall-letters.index', $selectedAgency ? ['contractor_id' => $selectedAgency] : []) }}">Clear dates</a>
                    @endif
                </div>
                <p id="recall-date-help" class="text-sm text-gray-600 dark:text-gray-300">Filter by the date the recall was approved.</p>
                <x-input-error :messages="$errors->get('date_from')" />
                <x-input-error :messages="$errors->get('date_to')" />
                <x-input-error :messages="$errors->get('contractor_id')" />
            </form>

            @if ($agencies->isNotEmpty())
                <nav aria-label="Filter by contractor agency">
                    <div class="flex w-fit max-w-full flex-wrap gap-1 rounded-lg border border-gray-200 bg-gray-100 p-1 dark:border-gray-700 dark:bg-gray-900">
                        @foreach ($agencies->pluck('name', 'id')->prepend('All agencies', 0) as $agencyId => $agencyName)
                            <a href="{{ route('recall-letters.index', $agencyId ? [...$dates, 'contractor_id' => $agencyId] : $dates) }}"
                                @if ($selectedAgency === $agencyId) aria-current="page" @endif
                                @class([
                                    'max-w-full break-words rounded-md px-4 py-2 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600',
                                    'bg-white text-emerald-800 shadow-sm dark:bg-gray-800 dark:text-emerald-300' => $selectedAgency === $agencyId,
                                    'text-gray-600 hover:bg-white/70 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-800' => $selectedAgency !== $agencyId,
                                ])>{{ $agencyName }}</a>
                        @endforeach
                    </div>
                </nav>
            @endif

            @if ($queue->isEmpty())
                <p class="rounded-lg border border-gray-200 bg-white p-4 text-sm dark:border-gray-700 dark:bg-gray-800">No outstanding approved recalls match these filters.</p>
            @endif
            @foreach ($agencies as $agency)
                @if (isset($queue[$agency->id]))
                    <section class="grid gap-3" aria-labelledby="recall-agency-{{ $agency->id }}">
                        <h3 id="recall-agency-{{ $agency->id }}" class="font-semibold">{{ $agency->name }}</h3>
                        @foreach ($queue[$agency->id] as ['contract' => $contract, 'employees' => $employees])
                            <div class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                                <div class="flex flex-wrap items-center justify-between gap-3 p-4">
                                    <h4 class="font-medium">{{ $contract->contract_number }}</h4>
                                    <a class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800" href="{{ route('recall-letters.create', [$contract, ...$filters]) }}">Prepare recall letter</a>
                                </div>
                                @include('recall-letters.roster', ['employees' => $employees])
                            </div>
                        @endforeach
                    </section>
                @endif
            @endforeach
        </section>
        @endcan
        <section>
            <h2 class="mb-3 text-lg font-semibold">Generated letters</h2>
            <div class="overflow-x-auto rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                <table data-server-paginated class="w-full text-left text-sm text-gray-900 dark:text-gray-100">
                    <caption class="sr-only">Generated recall letters</caption>
                    <thead class="bg-gray-50 text-gray-600 dark:bg-gray-900 dark:text-gray-300">
                        <tr>
                            <th scope="col" class="whitespace-nowrap px-4 py-3">S.No.</th>
                            <th scope="col" class="px-4 py-3">Recall Letter</th>
                            <th scope="col" class="px-4 py-3">Contractor Name</th>
                            <th scope="col" class="px-4 py-3">Contract code</th>
                            <th scope="col" class="px-4 py-3">Employee Details (Name/Employee number)</th>
                            <th scope="col" class="px-4 py-3" title="Date of creating the recall letter">Date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @forelse ($letters as $letter)
                            <tr class="align-top">
                                <x-table-serial-cell :number="$letters->firstItem() + $loop->index" />
                                <td class="min-w-64 break-words px-4 py-3">
                                    <a class="font-semibold text-emerald-700 hover:underline dark:text-emerald-300" href="{{ route('recall-letters.show', $letter) }}">{{ $letter->letter_number }}</a>
                                </td>
                                <td class="min-w-48 px-4 py-3">{{ $letter->agency_name }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ $letter->contract_number }}</td>
                                <td class="min-w-48 px-4 py-3">
                                    <ul class="grid gap-2">
                                        @foreach ($letter->employees as $employee)
                                            <li>{{ $employee['name'] }} / {{ $employee['employee_number'] }}</li>
                                        @endforeach
                                    </ul>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3">
                                    <time datetime="{{ $letter->created_at->toDateString() }}">{{ $letter->created_at->format('d-m-Y') }}</time>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-3">No recall letters have been generated.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $letters->links() }}</div>
        </section>
    </div>
</x-app-layout>
