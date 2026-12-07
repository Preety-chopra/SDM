@props(['field', 'label', 'type' => 'text', 'money' => false, 'maxLength' => 100, 'required' => true])
<div>
    <label :for="'cash-' + row._key + '-{{ $field }}'" class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ $label }} @if($required)<span aria-hidden="true" class="font-bold text-red-600 dark:text-red-400">*</span><span class="sr-only"> (required on submission)</span>@else<span class="text-xs text-gray-500 dark:text-gray-400">(optional)</span>@endif</label>
    <input
        :id="'cash-' + row._key + '-{{ $field }}'"
        :name="'entries[' + index + '][{{ $field }}]'"
        x-model="row.{{ $field }}"
        type="{{ $type }}"
        @if($required) required @endif
        @if($money) min="0" step="1" inputmode="numeric" max="999999999999" @endif
        @if($type === 'text') maxlength="{{ $maxLength }}" @endif
        @if($type === 'time') step="60" @endif
        {{ $attributes }}
        class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
    >
</div>
