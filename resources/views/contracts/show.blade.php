<x-app-layout :title="$contract->contract_number.' · v'.$contract->version">
    <x-slot name="header">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div><h1 class="text-xl font-semibold text-gray-900 dark:text-white">{{ $contract->contract_number }} · v{{ $contract->version }}</h1><p class="text-sm text-gray-500 dark:text-gray-400">{{ $contract->title }}</p></div>
            <span class="rounded-full px-3 py-1 text-xs font-semibold {{ $contract->status === 'published' ? 'bg-emerald-100 text-emerald-800' : ($contract->status === 'retired' ? 'bg-gray-100 text-gray-700' : 'bg-amber-100 text-amber-800') }}">{{ str($contract->status)->headline() }}</span>
        </div>
    </x-slot>

    <div class="py-10">
        <div class="mx-auto flex max-w-6xl flex-col gap-6 px-4 sm:px-6 lg:px-8">
            @if(session('status'))<div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>@endif
            @if($errors->any())
                <div role="alert" class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">
                    <p class="font-semibold">The contract could not be published:</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <section class="grid gap-5 rounded-2xl border border-gray-200 bg-white p-6 shadow-sm md:grid-cols-3 dark:border-gray-700 dark:bg-gray-800">
                @foreach(['Service'=>$contract->service_type->label(),'Contractor'=>$contract->contractor->name,'Effective from'=>$contract->effective_from->format('d-m-Y'),'Effective to'=>$contract->effective_to->format('d-m-Y'),'Referenced SDMs'=>$contract->memos_count] as $label=>$value)<div><p class="text-xs font-semibold uppercase text-gray-500">{{ $label }}</p><p class="mt-1 text-gray-950 dark:text-white">{{ $value }}</p></div>@endforeach
                <div class="md:col-span-3">
                    <p class="text-xs font-semibold uppercase text-gray-500">Lines and Stations</p>
                    <ul class="mt-2 grid gap-2 text-gray-950 dark:text-white">
                        @forelse($locationSummaries as $summary)
                            <li class="rounded-lg bg-gray-50 px-3 py-2 dark:bg-gray-900">{{ $summary }}</li>
                        @empty
                            <li>Not mapped</li>
                        @endforelse
                    </ul>
                </div>
                @if($contract->source_document_path)<a href="{{ route('contracts.source', $contract) }}" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Download private source contract PDF</a>@endif
            </section>
            <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="border-b border-gray-200 p-5 dark:border-gray-700"><h2 class="font-semibold text-gray-950 dark:text-white">Penalty clause catalog</h2></div>
                <div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700"><thead class="bg-gray-50 text-left text-xs uppercase text-gray-500 dark:bg-gray-900"><tr><th class="px-4 py-3">S/N</th><th class="px-4 py-3">Description</th><th class="px-4 py-3">Basis</th><th class="px-4 py-3">Amount</th><th class="px-4 py-3">Cap</th></tr></thead><tbody class="divide-y divide-gray-100 dark:divide-gray-700">@foreach($contract->penaltyClauses as $clause)<tr><td class="px-4 py-3 font-semibold dark:text-white">{{ $clause->serial_number }}</td><td class="px-4 py-3 dark:text-gray-200">{{ $clause->description }}@if(data_get($clause->parameters, 'cash_mismatch_penalty_amounts'))<ul class="mt-2 grid gap-1 text-xs text-gray-500 dark:text-gray-400">@foreach(\App\Support\CashMismatchPenalty::bands() as $bandIndex => $band)<li>{{ $band['label'] }}: ₹{{ \App\Support\WholeRupees::format(data_get($clause->parameters, "cash_mismatch_penalty_amounts.$bandIndex")) }}</li>@endforeach</ul>@endif</td><td class="px-4 py-3 text-gray-600 dark:text-gray-300">{{ $clause->calculation_type->label() }}</td><td class="px-4 py-3 dark:text-white">{{ \App\Support\WholeRupees::format($clause->wholeRupeeMaximum() ?? $clause->base_amount) ?? 'Authority decision' }}</td><td class="px-4 py-3">{{ $clause->cap_applicable ? 'Yes' : 'No' }}</td></tr>@endforeach</tbody></table></div>
            </section>
            <div class="flex flex-wrap justify-end gap-3">
                @if($contract->status === 'draft')<a href="{{ route('contracts.edit', $contract) }}" class="rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-700">Edit draft</a><form method="POST" action="{{ route('contracts.publish', $contract) }}">@csrf<button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white">Publish version</button></form>@if($contract->memos_count === 0)<form method="POST" action="{{ route('contracts.destroy', $contract) }}">@csrf @method('DELETE')<button class="rounded-lg border border-rose-700 px-4 py-2 text-sm font-semibold text-rose-700">Delete draft</button></form>@endif @else<form method="POST" action="{{ route('contracts.revise', $contract) }}">@csrf<button class="rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-700">Create revision</button></form>@endif
                @if($contract->status === 'published')
                    <div x-data="{ submitting: false }">
                        <button type="button" @click="$refs.retirementDialog.showModal()" aria-haspopup="dialog" aria-controls="retire-contract-confirmation" class="rounded-lg border border-rose-700 px-4 py-2 text-sm font-semibold text-rose-700">Retire</button>
                        <dialog
                            id="retire-contract-confirmation"
                            x-ref="retirementDialog"
                            aria-labelledby="retire-contract-title"
                            aria-describedby="retire-contract-description"
                            @cancel="if (submitting) $event.preventDefault()"
                            class="m-auto w-[calc(100%-2rem)] max-w-lg rounded-2xl border-0 bg-white p-6 text-gray-900 shadow-2xl backdrop:bg-gray-950/60 dark:bg-gray-800 dark:text-gray-100"
                        >
                            <form method="POST" action="{{ route('contracts.retire', $contract) }}" @submit="if (submitting) { $event.preventDefault() } else { submitting = true }" class="flex flex-col gap-5">
                                @csrf
                                <div class="flex flex-col gap-2">
                                    <h2 id="retire-contract-title" class="text-lg font-semibold">Retire contract?</h2>
                                    <p id="retire-contract-description" class="text-sm text-gray-600 dark:text-gray-300">Are you sure you want to retire this contract?</p>
                                    <p class="break-words text-sm font-semibold">{{ $contract->contract_number }} · v{{ $contract->version }}</p>
                                </div>
                                <div class="flex flex-wrap justify-end gap-3">
                                    <button type="button" autofocus @click="$refs.retirementDialog.close()" :disabled="submitting" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-gray-400 disabled:opacity-60 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">No</button>
                                    <button type="submit" :disabled="submitting" class="rounded-lg bg-rose-700 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-800 focus:outline-none focus:ring-2 focus:ring-rose-500 focus:ring-offset-2 disabled:opacity-60 dark:focus:ring-offset-gray-800">Yes, retire contract</button>
                                </div>
                            </form>
                        </dialog>
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
