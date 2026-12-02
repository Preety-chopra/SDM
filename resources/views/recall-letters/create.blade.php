<x-app-layout title="Prepare recall letter">
    <x-slot name="header"><h1 class="text-xl font-semibold text-gray-900 dark:text-white">Prepare recall letter</h1></x-slot>
    <div class="mx-auto max-w-4xl px-4 py-8 sm:px-6">
        <form method="POST" action="{{ route('recall-letters.store', $contract) }}"
            x-data="recallLetterNumber(@js($numberTemplate), @js(filled($contract->contractor->code) ? $contract->contractor->code : old('agency_code')), @js(old('suggested_number', $suggestedNumber)), @js(old('letter_number', $suggestedNumber)))"
            class="grid gap-5 rounded-lg border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-800">
            @csrf
            @foreach (['date_from', 'date_to'] as $filter)
                @if (isset($filters[$filter]))
                    <input type="hidden" name="{{ $filter }}" value="{{ $filters[$filter] }}">
                @endif
            @endforeach
            <div class="text-gray-900 dark:text-white">
                <h2 class="font-semibold">{{ $contract->contractor->name }}</h2>
                <p class="text-sm">{{ $contract->contract_number }}</p>
                @if (isset($filters['date_from']) || isset($filters['date_to']))
                    <p class="mt-2 text-sm">
                        Approval dates
                        @isset($filters['date_from']) from {{ $filters['date_from'] }} @endisset
                        @isset($filters['date_to']) to {{ $filters['date_to'] }} @endisset
                    </p>
                @endif
            </div>
            <x-input-error :messages="$errors->get('contract')" />
            <x-input-error :messages="$errors->get('date_from')" />
            <x-input-error :messages="$errors->get('date_to')" />
            @if ($employees->isEmpty())
                <p class="text-sm text-gray-700 dark:text-gray-200">No outstanding approved recalls match this contract and date filter.</p>
            @else
                <div class="grid gap-4 sm:grid-cols-[12rem_1fr]">
                    <div class="grid gap-1">
                        <x-input-label for="agency_code" value="Agency code" :required="blank($contract->contractor->code)" />
                        @if (filled($contract->contractor->code))
                            <x-text-input id="agency_code" :value="$contract->contractor->code" readonly />
                        @else
                            <x-text-input id="agency_code" name="agency_code" maxlength="50" :value="old('agency_code')" x-model="agencyCode" required />
                        @endif
                        <x-input-error :messages="$errors->get('agency_code')" />
                    </div>
                    <div class="grid gap-1">
                        <x-input-label for="agency_address" value="Agency address" :required="blank($contract->contractor->address)" />
                        <textarea id="agency_address" rows="3" maxlength="2000"
                            @if (filled($contract->contractor->address)) readonly @else name="agency_address" required @endif
                            class="rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">{{ filled($contract->contractor->address) ? $contract->contractor->address : old('agency_address') }}</textarea>
                        <x-input-error :messages="$errors->get('agency_address')" />
                    </div>
                </div>
                <input type="hidden" name="suggested_number" value="{{ old('suggested_number', $suggestedNumber) }}" x-bind:value="suggestedNumber">
                @include('recall-letters.fields', ['letterNumber' => $suggestedNumber])
                <section class="grid gap-3" aria-labelledby="recall-employees-heading">
                    <h2 id="recall-employees-heading" class="font-semibold text-gray-900 dark:text-white">Employees in this letter</h2>
                    @foreach ($employees as $memoId => $employee)
                        @include('recall-letters.employee-fields')
                    @endforeach
                </section>
                <div><x-primary-button>Generate recall letter</x-primary-button></div>
            @endif
        </form>
    </div>
</x-app-layout>
