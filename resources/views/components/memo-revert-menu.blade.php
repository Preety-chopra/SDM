@props(['memo', 'action', 'label'])

<details class="relative">
    <summary class="cursor-pointer list-none font-semibold text-amber-700 hover:underline dark:text-amber-300">{{ $label }}</summary>
    <form method="POST" action="{{ route('sdm-memos.workflow.store', $memo) }}" class="absolute right-0 z-10 mt-2 flex w-72 flex-col gap-2 rounded-xl border border-gray-200 bg-white p-3 shadow-xl dark:border-gray-700 dark:bg-gray-900">
        @csrf
        <input type="hidden" name="action" value="{{ $action }}">
        <x-remarks-input as="input" name="remarks" required aria-label="Revert remark" placeholder="Reason for rechecking" class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800" />
        <button class="rounded-lg bg-amber-600 px-3 py-2 text-sm font-semibold text-white">Revert</button>
    </form>
</details>
