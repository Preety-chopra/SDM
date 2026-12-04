@props(['form' => null, 'suggestions' => []])

@php
    $searchFormId = $form ?? 'serial-search-'.\Illuminate\Support\Str::uuid();
    $suggestionId = count($suggestions) ? $searchFormId.'-serial-options' : null;
    $searchParameters = collect(request()->query())->reject(
        fn ($value, $key) => ! is_scalar($value) || in_array($key, ['serial_number', 'page', 'memos_page', 'historical_page', 'filled_page', 'acknowledge_notifications'], true),
    )->all();
@endphp
<div data-sdm-serial-search x-data class="mt-2 flex min-w-56 flex-col gap-2 text-left font-normal normal-case tracking-normal">
    @unless($form)
        <form id="{{ $searchFormId }}" role="search" method="GET" action="{{ request()->url() }}" class="flex flex-wrap items-center gap-2">
            @foreach ($searchParameters as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
    @endunless
    <div class="flex w-full items-start gap-2">
        @if($suggestionId)
            <x-sdm-filter-datalist :id="$suggestionId" :options="$suggestions" class="w-40 min-w-0 flex-1">
                <x-text-input x-ref="serial" :form="$searchFormId" name="serial_number" type="search" aria-label="Search SDM serial number" :value="is_string(request('serial_number')) ? request('serial_number') : ''" :list="$suggestionId" autocomplete="off" maxlength="100" placeholder="Type serial number" class="h-10 w-full bg-white text-sm text-gray-900 placeholder:text-gray-500" />
            </x-sdm-filter-datalist>
        @else
            <x-text-input x-ref="serial" :form="$searchFormId" name="serial_number" type="search" aria-label="Search SDM serial number" :value="is_string(request('serial_number')) ? request('serial_number') : ''" maxlength="100" placeholder="Type serial number" class="h-10 w-40 min-w-0 flex-1 bg-white text-sm text-gray-900 placeholder:text-gray-500" />
        @endif
        <button form="{{ $searchFormId }}" type="submit" class="h-10 rounded-lg bg-emerald-700 px-3 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500">Search</button>
    </div>
    @if(request()->filled('serial_number'))
        @if($form)
            <button type="button" @click="const serial = $el.parentElement.querySelector('[name=serial_number]'); serial.value = ''; serial.form.requestSubmit()" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Clear search</button>
        @else
            <a href="{{ request()->url().(count($searchParameters) ? '?'.http_build_query($searchParameters) : '') }}" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Clear search</a>
        @endif
    @endif
    <x-input-error :messages="$errors->get('serial_number')" class="w-full" />
    @unless($form)
        </form>
    @endunless
</div>
