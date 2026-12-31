<x-scrollable-table label="Transferred SDMs">
    <table data-server-paginated x-ref="table" class="sdm-table min-w-full divide-y divide-gray-200 dark:divide-gray-700">
        <thead class="bg-gray-50 dark:bg-gray-900">
            <tr>
                @foreach(['S.No.', 'SDM Serial Number', 'Received On', 'Sent To', 'Sent on'] as $heading)
                    <th scope="col" class="whitespace-nowrap px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
            @forelse($memos as $memo)
                @php($transfer = $transfers->get($memo->id))
                <tr class="align-top">
                    <x-table-serial-cell :number="$memos->firstItem() + $loop->index" />
                    <td class="sdm-table-serial px-5 py-4 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $memo->serial_number }}</td>
                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600 dark:text-gray-300">
                        @if($transfer['received_at'])
                            <time datetime="{{ $transfer['received_at']->format('Y-m-d') }}">{{ $transfer['received_at']->format('d-m-Y') }}</time>
                        @else
                            —
                        @endif
                    </td>
                    <td class="px-5 py-4 text-sm text-gray-600 dark:text-gray-300">
                        <span class="block font-medium">{{ $transfer['name'] ?? '—' }}</span>
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $transfer['employee_number'] ?? '—' }}</span>
                    </td>
                    <td class="whitespace-nowrap px-5 py-4 text-sm text-gray-600 dark:text-gray-300"><time datetime="{{ $transfer['sent_at']->format('Y-m-d') }}">{{ $transfer['sent_at']->format('d-m-Y') }}</time></td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-5 py-12 text-center text-gray-500 dark:text-gray-400">{{ isset($filters['serial_number']) ? 'No SDM found in this list' : 'No SDMs have been transferred by you.' }}</td></tr>
            @endforelse
        </tbody>
    </table>
</x-scrollable-table>
