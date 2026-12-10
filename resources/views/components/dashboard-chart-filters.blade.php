@props(['filters', 'statuses' => null])

@php
    $statuses ??= collect(\App\Enums\MemoStatus::cases())->map(fn ($status) => ['value' => $status->value, 'label' => $status->label()])->all();
@endphp

<form method="GET" action="{{ route('dashboard') }}" aria-label="SDM chart filters" class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800 sm:p-5">
    @if (!empty($filters['serial_number']))<input type="hidden" name="serial_number" value="{{ $filters['serial_number'] }}">@endif
    @if (!empty($filters['aging']))<input type="hidden" name="aging" value="{{ $filters['aging'] }}">@endif
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5 xl:items-end">
        @foreach (['date_from' => 'From', 'date_to' => 'To'] as $name => $label)
            <label class="block"><span class="mb-1.5 block text-xs font-bold text-gray-600 dark:text-gray-300">{{ $label }}</span><input type="date" name="{{ $name }}" value="{{ $filters[$name] }}" class="block min-h-10 w-full rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white"></label>
        @endforeach
        <label class="block"><span class="mb-1.5 block text-xs font-bold text-gray-600 dark:text-gray-300">Service</span><select name="service_type" class="block min-h-10 w-full rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
            <option value="">All services</option>
            @foreach (\App\Enums\SdmType::cases() as $service)<option value="{{ $service->value }}" @selected($filters['service_type'] === $service->value)>{{ $service->label() }}</option>@endforeach
        </select></label>
        <label class="block"><span class="mb-1.5 block text-xs font-bold text-gray-600 dark:text-gray-300">Current status</span><select name="status" class="block min-h-10 w-full rounded-xl border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
            <option value="">All statuses</option>
            @foreach ($statuses as $status)<option value="{{ $status['value'] }}" @selected($filters['status'] === $status['value'])>{{ $status['label'] }}</option>@endforeach
        </select></label>
        <div class="flex gap-2"><button type="submit" class="min-h-10 rounded-xl bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500">Apply</button><a href="{{ route('dashboard') }}" class="inline-flex min-h-10 items-center rounded-xl border border-gray-300 px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Reset</a></div>
    </div>
</form>
