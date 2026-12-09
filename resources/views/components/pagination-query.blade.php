@props(['values', 'prefix' => ''])

@foreach ($values as $key => $value)
    @php($name = $prefix === '' ? $key : $prefix.'['.$key.']')
    @if (is_array($value))
        <x-pagination-query :values="$value" :prefix="$name" />
    @elseif (is_scalar($value))
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endif
@endforeach
