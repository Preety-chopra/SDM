@php
    $searchParameters = collect(request()->query())->reject(
        fn ($value, $key) => ! is_scalar($value) || in_array($key, ['serial_number', 'page', 'memos_page', 'historical_page', 'filled_page', 'acknowledge_notifications'], true),
    )->all();
@endphp
<form data-sdm-serial-search role="search" method="GET" action="{{ request()->url() }}" class="flex w-full flex-wrap items-center gap-2 lg:w-auto">
    @foreach ($searchParameters as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <label for="sdm-serial-search" class="sr-only">Search SDM serial number</label>
    <x-text-input id="sdm-serial-search" name="serial_number" type="search" :value="is_string(request('serial_number')) ? request('serial_number') : ''" maxlength="100" placeholder="SDM serial number" class="h-10 min-w-0 flex-1 text-sm lg:w-56" />
    <button type="submit" class="h-10 rounded-lg bg-emerald-700 px-3 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500">Search</button>
    @if(request()->filled('serial_number'))
        <a href="{{ request()->url().(count($searchParameters) ? '?'.http_build_query($searchParameters) : '') }}" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Clear search</a>
    @endif
    <x-input-error :messages="$errors->get('serial_number')" class="w-full" />
</form>
