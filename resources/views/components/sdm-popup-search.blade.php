@props(['model', 'load', 'back'])

<form role="search" x-id="['popup-serial-search']" @submit.prevent="{{ $load }}" class="flex flex-wrap items-center gap-2 border-b border-gray-200 px-5 py-3 dark:border-gray-700 sm:px-6">
    <button type="button" @click="{{ $back }}" class="h-10 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Back</button>
    <label :for="$id('popup-serial-search')" class="sr-only">Search SDM serial number</label>
    <x-text-input ::id="$id('popup-serial-search')" x-model="{{ $model }}" type="search" maxlength="100" placeholder="SDM serial number" class="h-10 min-w-0 flex-1 text-sm" />
    <button type="submit" class="h-10 rounded-lg bg-emerald-700 px-3 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500">Search</button>
    <button type="button" x-show="{{ $model }}" @click="{{ $model }} = ''; {{ $load }}" class="text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-300">Clear search</button>
</form>
