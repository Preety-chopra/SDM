<x-app-layout title="SDM Drafts">
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">Drafts</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">Open a draft to continue editing or submit it.</p>
        </div>
    </x-slot>

    <div class="py-6">
        <div class="mx-auto max-w-none px-4">
            <form id="sdm-filter-form" method="GET" action="{{ route('sdm-memos.drafts') }}"></form>
            <x-input-error :messages="$errors->all()" class="mb-3" />
            <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="overflow-x-auto">
                    <table data-server-paginated class="sdm-table min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                @foreach (['S. No.', 'SDM type', 'Deficiency', 'Line', 'Station', 'Last Updated On', 'Actions'] as $heading)
                                    <th scope="col" class="whitespace-nowrap px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        @if($heading === 'Last Updated On')
                                            <x-table-date-sort column="updated_at" :label="$heading" />
                                            <x-sdm-date-column-filter label="Last Updated On" name="updated_date" :value="$filters['updated_date'] ?? ''" />
                                        @else
                                            {{ $heading }}
                                        @endif
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($memos as $memo)
                                <tr>
                                    <td class="px-5 py-4 text-sm font-semibold text-gray-900 dark:text-white">{{ $memos->firstItem() + $loop->index }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->service_type === \App\Enums\SdmType::Marshal ? $memo->service_type->label() : $memo->service_type->code() }}</td>
                                    <td class="sdm-table-description px-5 py-4 text-sm text-gray-700 dark:text-gray-200" data-export-value="{{ $memo->deficiencyLabels()->join(', ') ?: '—' }}"><x-sdm-deficiency-list :labels="$memo->deficiencyLabels()" /></td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ \App\Support\LineCode::display($memo->line_code) ?: ($memo->line_name ?: '—') }}</td>
                                    <td class="px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->station_name ?: '—' }}</td>
                                    <td class="sdm-table-date px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->updated_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                    <td class="px-5 py-4">
                                        <div class="flex flex-wrap items-center justify-end gap-2 text-xs">
                                            <a href="{{ route('sdm-memos.edit', $memo) }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Edit</a>
                                            <form method="POST" action="{{ route('sdm-memos.destroy', $memo) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="font-semibold text-rose-700 hover:underline dark:text-rose-400">Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-5 py-12 text-center text-gray-500 dark:text-gray-400">You do not have any drafts.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            @if ($memos->hasPages())
                <div class="mt-5">{{ $memos->links() }}</div>
            @endif
        </div>
    </div>
</x-app-layout>
