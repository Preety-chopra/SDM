@props(['summary'])

<div class="flex flex-col gap-1 text-xs leading-relaxed text-gray-500 dark:text-gray-400 print:text-black">
    {{-- <p>All CMC SDMs, grouped by first submission month. Drafts and deleted SDMs are excluded. Counts show the current workflow position.</p>
    <p>Processed: any recorded action by DGM CMC, counted once even after return or further review. Total SDM = all pending columns + processed.</p> --}}
    {{-- <p>Cancelled before DGM CMC action: <strong>{{ $summary['totals']['excluded_cancelled'] }}</strong> (excluded from pending and total).</p> --}}
    @if (isset($summary['columns']['dgm_aft']))<p>DGM AFT pending inspections are shown separately until DGM CMC takes action.</p>@endif
    @if (isset($summary['columns']['unclassified']))<p>Unclassified stage identifies submitted records without a recognised current workflow stage.</p>@endif
</div>
