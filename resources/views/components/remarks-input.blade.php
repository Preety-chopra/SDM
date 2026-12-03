@props(['value' => '', 'as' => 'textarea'])

@php
    $value = is_string($value) ? $value : '';
    $id = $attributes->get('id') ?? 'remarks-'.\Illuminate\Support\Str::uuid();
    $counterId = $id.'-count';
    $describedBy = trim($attributes->get('aria-describedby', '').' '.$counterId);
    // Match the browser's UTF-16 maxlength count and normalized textarea line breaks.
    $normalizedValue = str_replace(["\r\n", "\r"], "\n", $value);
    $characterCount = (int) (strlen(mb_convert_encoding($normalizedValue, 'UTF-16LE', 'UTF-8')) / 2);
    $remaining = max(0, 5000 - $characterCount);
    $fieldAttributes = $attributes->except(['id', 'aria-describedby', 'maxlength'])->merge([
        'id' => $id,
        'maxlength' => 5000,
        'aria-describedby' => $describedBy,
        'x-character-count' => true,
    ]);
@endphp

@if($as === 'input')
    <input {{ $fieldAttributes }} value="{{ $value }}">
@else
    <textarea {{ $fieldAttributes }}>{{ $value }}</textarea>
@endif
<p id="{{ $counterId }}" class="mt-1 flex flex-wrap justify-between gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
    <span>Maximum 5,000 characters.</span>
    <span data-characters-left aria-live="polite" aria-atomic="true">{{ number_format($remaining) }} characters left</span>
</p>
