@props(['model', 'load'])

<form data-sdm-serial-search role="search" x-id="['popup-serial-search']" @submit.prevent="{{ $load }}" class="mt-2 flex min-w-56 flex-wrap items-center gap-2 font-normal normal-case tracking-normal">
    <label :for="$id('popup-serial-search')" class="sr-only">Search SDM serial number</label>
    <x-text-input ::id="$id('popup-serial-search')" x-model="{{ $model }}" type="search" maxlength="100" placeholder="Type serial number" class="h-10 w-40 min-w-0 flex-1 bg-white text-sm text-gray-900 placeholder:text-gray-500" />
    <button type="submit" class="h-10 rounded-lg bg-emerald-700 px-3 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500">Search</button>
    <button type="button" x-show="{{ $model }}" @click="{{ $model }} = ''; {{ $load }}" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Clear search</button>
</form>
