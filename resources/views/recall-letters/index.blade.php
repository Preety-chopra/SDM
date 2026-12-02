<x-app-layout title="Recall letters">
    <x-slot name="header"><h1 class="text-xl font-semibold text-gray-900 dark:text-white">Recall letters</h1></x-slot>
    <div class="mx-auto grid max-w-5xl gap-8 px-4 py-8 text-gray-900 sm:px-6 dark:text-gray-100">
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
        <section>
            <h2 class="mb-3 text-lg font-semibold">Generated letters</h2>
            <ul class="divide-y divide-gray-200 rounded-lg border border-gray-200 bg-white dark:divide-gray-700 dark:border-gray-700 dark:bg-gray-800">
                @forelse ($letters as $letter)
                    <li class="flex flex-wrap items-start justify-between gap-2 p-4">
                        <div class="min-w-0">
                            <a class="break-words font-semibold text-emerald-700 hover:underline dark:text-emerald-300" href="{{ route('recall-letters.show', $letter) }}">{{ $letter->letter_number }}</a>
                            <p class="text-sm">{{ $letter->agency_name }} · {{ $letter->contract_number }}</p>
                        </div>
                        <time class="text-sm" datetime="{{ $letter->letter_date->toDateString() }}">{{ $letter->letter_date->format('d-m-Y') }}</time>
                    </li>
                @empty
                    <li class="p-4 text-sm">No recall letters have been generated.</li>
                @endforelse
            </ul>
            <div class="mt-4">{{ $letters->links() }}</div>
        </section>
    </div>
</x-app-layout>
