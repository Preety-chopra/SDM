<x-app-layout title="Recall letter">
    @push('styles')<link rel="stylesheet" href="{{ asset('css/recall-letter.css') }}">@endpush
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-semibold text-gray-900 dark:text-white">Recall letter</h1>
            <nav aria-label="Letter actions" class="flex flex-wrap items-center gap-4 text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                <a class="hover:underline" href="{{ route('recall-letters.print', $letter) }}" target="_blank" rel="noopener">Print on A4 letterhead<span class="sr-only"> (opens in a new tab)</span></a>
                <a class="hover:underline" href="{{ route('recall-letters.download', [$letter, 'xlsx']) }}">Download Excel</a>
                @can(\App\Enums\UserPermission::ManageRecallLetters->value)
                <a class="hover:underline" href="{{ route('recall-letters.download', [$letter, 'docx']) }}">Download Word</a>
                @endcan
            </nav>
        </div>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Print the complete letter and employee table on A4 letterhead. The Excel download includes both; select Print Entire Workbook to include continuation sheets.</p>
    </x-slot>
    <div class="mx-auto grid max-w-5xl gap-4 px-4 py-6 sm:px-6">
        @if (session('status'))
            <p role="status" class="text-sm font-semibold text-emerald-700 dark:text-emerald-300">{{ session('status') }}</p>
        @endif
        @can(\App\Enums\UserPermission::ManageRecallLetters->value)
        <details @if($errors->any()) open @endif class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
            <summary class="cursor-pointer font-semibold text-gray-900 dark:text-white">Edit letter details</summary>
            <form method="POST" action="{{ route('recall-letters.update', $letter) }}" class="mt-4 grid gap-4">
                @csrf
                @method('PATCH')
                @include('recall-letters.fields', ['letterNumber' => $letter->letter_number, 'letterDate' => $letter->letter_date->toDateString(), 'copyTo' => $letter->copy_to])
                <div><x-primary-button>Save changes</x-primary-button></div>
            </form>
        </details>
        @endcan
        <div class="overflow-x-auto rounded-lg border border-gray-200 bg-white p-4 sm:p-8">
            @include('recall-letters.letter')
        </div>
    </div>
</x-app-layout>
