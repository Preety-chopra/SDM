@props(['handover'])

<li data-timeline-state="handed-over" class="flex flex-col gap-1 rounded-xl border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900">
    <h5 class="text-sm font-semibold text-gray-950 dark:text-white">SDM handover · {{ $handover['stage'] }}</h5>
    <p class="break-words text-xs text-gray-600 dark:text-gray-300">From {{ $handover['from'] }}</p>
    <p class="break-words text-xs text-gray-600 dark:text-gray-300">To {{ $handover['to'] }}</p>
    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $handover['acted_at']?->format('d-m-Y H:i') }}</p>
</li>
