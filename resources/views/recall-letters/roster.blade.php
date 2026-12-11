<div class="overflow-x-auto">
    <table class="w-full text-left text-sm text-gray-900 dark:text-gray-100">
        <caption class="sr-only">Employees awaiting a recall letter</caption>
        <thead class="bg-gray-50 text-gray-600 dark:bg-gray-900 dark:text-gray-300">
            <tr><x-table-serial-heading />
                <th scope="col" class="px-3 py-2 sm:px-4">Employee name</th>
                <th scope="col" class="px-3 py-2 sm:px-4">Employee number</th>
                <th scope="col" class="px-3 py-2 sm:px-4">Latest recall approval<x-table-date-sort column="approved_at" label="Latest recall approval" local /></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
            @foreach ($employees as $employee)
                <tr><x-table-serial-cell :number="$loop->iteration" />
                    <td class="px-3 py-2 font-medium sm:px-4">{{ $employee['name'] }}</td>
                    <td class="px-3 py-2 sm:px-4">{{ $employee['employee_number'] ?: '—' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 sm:px-4">{{ $employee['approved_at']?->format('d-m-Y') ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
