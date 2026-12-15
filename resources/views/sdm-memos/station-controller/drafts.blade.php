<x-app-layout title="SDM Drafts">
    <x-slot name="header">
        <div>
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">Drafts</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">Open a draft to continue editing or submit it.</p>
        </div>
    </x-slot>

    <div class="py-10">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="overflow-x-auto">
                    <table data-server-paginated class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                @foreach (['S. No.', 'SDM type', 'Deficiency', 'Line', 'Station', 'Last Updated On', 'Actions'] as $heading)
                                    <th scope="col" class="whitespace-nowrap px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $heading }}@if($heading === 'Last Updated On')<x-table-date-sort column="updated_at" :label="$heading" />@endif</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            @forelse ($memos as $memo)
                                <tr>
                                    <td class="px-5 py-4 text-sm font-semibold text-gray-900 dark:text-white">{{ $memos->firstItem() + $loop->index }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->service_type === \App\Enums\SdmType::Marshal ? $memo->service_type->label() : $memo->service_type->code() }}</td>
                                    <td class="min-w-64 px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->deficiencyLabels()->join(', ') ?: '—' }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ \App\Support\LineCode::display($memo->line_code) ?: ($memo->line_name ?: '—') }}</td>
                                    <td class="px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->station_name ?: '—' }}</td>
                                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-700 dark:text-gray-200">{{ $memo->updated_at?->format('d-m-Y H:i') ?? '—' }}</td>
                                    <td class="px-5 py-4">
                                        <div class="flex items-center justify-end gap-4">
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
