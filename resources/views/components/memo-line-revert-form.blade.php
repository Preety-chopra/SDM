@props([
    'memo',
    'action' => 'return',
    'label' => 'Revert to SM',
    'description' => 'Return this SDM to the Station Manager who sent it for correction.',
    'hasCmcAttachments' => false,
])

@php
    $modalName = 'revert-'.$action.'-memo-'.$memo->id;
@endphp

<x-modal :name="$modalName" :show="old('action') === $action" max-width="lg" focusable>
    <section
        id="{{ $modalName }}"
        role="dialog"
        aria-modal="true"
        aria-labelledby="{{ $modalName }}-title"
        aria-describedby="{{ $modalName }}-description"
        class="p-6 sm:p-7"
    >
        <h2 id="{{ $modalName }}-title" class="text-lg font-semibold text-gray-950 dark:text-white">{{ $label }}</h2>
        <p id="{{ $modalName }}-description" class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $description }}</p>
        <form method="POST" action="{{ route('sdm-memos.workflow.store', $memo) }}" class="mt-5 flex flex-col gap-4">
            @csrf
            <input type="hidden" name="action" value="{{ $action }}">
            <x-input-error :messages="old('action') === $action ? $errors->get('action') : []" />
            <div>
                <x-input-label :for="$modalName.'-remarks'" value="Revert remark (mandatory)" required />
                <x-remarks-input id="{{ $modalName }}-remarks" name="remarks" rows="3" required class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-amber-500 focus:ring-amber-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100" :value="old('action') === $action ? old('remarks') : ''" />
                <x-input-error :messages="old('action') === $action ? $errors->get('remarks') : []" class="mt-2" />
            </div>
            @if($action === 'return_to_line' && $hasCmcAttachments)
                <x-cmc-revert-attachments :id="$modalName.'-attachments'" />
            @endif
            <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                <button type="button" x-on:click="$dispatch('close-modal', '{{ $modalName }}')" class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-gray-400 focus:ring-offset-2 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700 dark:focus:ring-offset-gray-800">Close</button>
                <button type="submit" class="rounded-lg bg-amber-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-amber-800 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800">{{ $label }}</button>
            </div>
        </form>
    </section>
</x-modal>
