@props(['memo'])

@if($memo->is_urgent)
    <x-urgent-flag :memo="$memo" />
@else
    @can('markVisibleMemosUrgent', \App\Models\ServiceDeficiencyMemo::class)
        <form method="POST" action="{{ route('sdm-memos.mark-urgent', $memo) }}">
            @csrf
            @method('PATCH')
            <button type="submit" aria-label="Mark as urgent for SDM #{{ $memo->id }}"
                class="whitespace-nowrap rounded-lg border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-500 dark:border-red-800 dark:text-red-300 dark:hover:bg-red-950">
                Mark as urgent
            </button>
        </form>
    @endcan
@endif
