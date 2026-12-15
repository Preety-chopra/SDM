@props(['value' => '', 'model' => null])
@php($codeModel = $model ?? 'lineCodeValue')

<div @if($model === null) x-data="{ lineCodeValue: @js((string) $value) }" @endif class="flex min-w-0 items-center gap-0">
    <span aria-hidden="true" class="shrink-0 text-gray-900 dark:text-gray-100" x-text="$lineCode({{ $codeModel }}) === {{ $codeModel }} ? '' : 'L-'">{{ \App\Support\LineCode::display((string) $value) !== (string) $value ? 'L-' : '' }}</span>
    <x-text-input :value="$value" x-model="{{ $codeModel }}" {{ $attributes->merge(['class' => 'min-w-0 w-full']) }} />
</div>
