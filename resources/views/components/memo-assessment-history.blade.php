@props(['assessment'])

<dl aria-label="Employee history at CMC submission" class="flex flex-wrap gap-3">
    <div class="flex flex-col justify-center rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-2.5 shadow-sm dark:border-indigo-900/50 dark:bg-indigo-950/40">
        <dt class="text-xs font-medium uppercase tracking-wider text-indigo-600 dark:text-indigo-400">Cumulative Negative Points</dt>
        <dd class="mt-0.5 text-lg font-bold tabular-nums text-indigo-900 dark:text-indigo-100">{{ $assessment->cumulative_negative_points === null ? 'Unavailable' : (float) $assessment->cumulative_negative_points }}</dd>
    </div>
    <div class="flex flex-col justify-center rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 shadow-sm dark:border-amber-900/50 dark:bg-amber-950/40">
        <dt class="text-xs font-medium uppercase tracking-wider text-amber-600 dark:text-amber-400">Previous Final Warnings</dt>
        <dd class="mt-0.5 text-lg font-bold tabular-nums text-amber-900 dark:text-amber-100">{{ $assessment->previous_final_warning_count ?? 'Unavailable' }}</dd>
    </div>
</dl>
