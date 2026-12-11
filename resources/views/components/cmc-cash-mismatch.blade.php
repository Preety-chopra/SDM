@props(['amounts' => [], 'chart' => false])

<div class="flex flex-col items-start gap-1">
    @if($chart)
        <template x-for="mismatch in (memo.cash_mismatch ?? [])" :key="mismatch.type">
            <span class="inline-flex whitespace-nowrap rounded-md px-2 py-1 text-xs font-semibold tabular-nums"
                :class="{
                    'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200': mismatch.type === 'excess',
                    'bg-yellow-100 text-yellow-800 dark:bg-yellow-950 dark:text-yellow-200': mismatch.type === 'short',
                    'bg-orange-100 text-orange-800 dark:bg-orange-950 dark:text-orange-200': mismatch.type === 'hidden'
                }" x-text="mismatch.label + ': ' + mismatch.amount"></span>
        </template>
        <span x-show="!(memo.cash_mismatch ?? []).length">-</span>
    @else
        @forelse($amounts as $mismatch)
            <span @class([
                'inline-flex whitespace-nowrap rounded-md px-2 py-1 text-xs font-semibold tabular-nums',
                'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200' => $mismatch['type'] === 'excess',
                'bg-yellow-100 text-yellow-800 dark:bg-yellow-950 dark:text-yellow-200' => $mismatch['type'] === 'short',
                'bg-orange-100 text-orange-800 dark:bg-orange-950 dark:text-orange-200' => $mismatch['type'] === 'hidden',
            ])>{{ $mismatch['label'] }}: {{ $mismatch['amount'] }}</span>
        @empty
            <span>-</span>
        @endforelse
    @endif
</div>
