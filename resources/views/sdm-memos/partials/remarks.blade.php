@if($workflowRemarks !== [])
    <section aria-label="SDM remarks" class="rounded-xl border border-amber-200 bg-amber-50 p-4 shadow-sm dark:border-amber-900 dark:bg-amber-950/40">
        <h3 class="text-sm font-semibold text-gray-900 dark:text-white">SDM remarks</h3>
        <ol class="mt-2 flex flex-col gap-2">
            @foreach($workflowRemarks as $remark)
                <li class="min-w-0 rounded-lg border border-amber-200 bg-white px-3 py-2 dark:border-amber-900 dark:bg-gray-800">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                        <div class="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-0.5">
                            <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ $remark['label'] }}</p>
                            <p class="min-w-0 break-words text-xs text-gray-600 dark:text-gray-300">Remarks by <strong>{{ $remark['author'] }}</strong></p>
                        </div>
                        @if($remark['acted_at'])
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $remark['acted_at']->format('d-m-Y H:i') }}</p>
                        @endif
                    </div>
                    <p class="mt-1 whitespace-pre-wrap break-words text-sm leading-5 text-gray-800 dark:text-gray-100">{{ $remark['remarks'] }}</p>
                </li>
            @endforeach
        </ol>
    </section>
@endif
