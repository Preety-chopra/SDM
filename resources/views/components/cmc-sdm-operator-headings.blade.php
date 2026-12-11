@props([
    'options',
    'filters',
    'only' => ['contractor_name', 'staff_name', 'employee_number'],
])

@foreach(['contractor_name' => ['Contractor', 'All contractors'], 'staff_name' => ['Operator Name', 'All operators'], 'employee_number' => ['Operator Emp NO', 'All employee numbers']] as $name => [$label, $allLabel])
    @continue(! in_array($name, $only, true))
    <th scope="col" class="whitespace-nowrap px-5 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
        <x-column-filter-dropdown :label="$label" :active="filled($filters[$name] ?? null)">
            <select x-ref="picker" data-filter-picker form="sdm-filter-form" name="{{ $name }}" aria-label="Filter by {{ $label }}" @change="$el.form.requestSubmit()" class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                <option value="">{{ $allLabel }}</option>
                @if(filled($filters[$name] ?? null) && ! $options[$name]->containsStrict($filters[$name]))
                    <option value="{{ $filters[$name] }}" selected>{{ $filters[$name] }}</option>
                @endif
                @foreach($options[$name] as $value)
                    <option value="{{ $value }}" @selected(($filters[$name] ?? '') === $value)>{{ $value }}</option>
                @endforeach
            </select>
        </x-column-filter-dropdown>
    </th>
@endforeach
