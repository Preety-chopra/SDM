@props(['field', 'label', 'type' => 'text', 'money' => false, 'maxLength' => 100, 'required' => true])
<div>
    <label :for="'cash-' + row._key + '-{{ $field }}'" class="sr-only">{{ $label }} {{ $required ? '(required on submission)' : '(optional)' }} <span x-text="'· cash check ' + (index + 1)"></span></label>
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
        class="block h-10 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-500 focus:ring-emerald-500 read-only:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100 dark:read-only:bg-gray-800"
    >
</div>
