@props(['stations', 'lineCode' => '', 'stationId' => '', 'showName' => false])

<select
    {{ $attributes->merge(['name' => 'station_id']) }}
    x-data="stationLineFilter"
    @change.window.capture="lineChanged($event)"
>
    <option value="">All stations</option>
    @foreach ($stations as $station)
        @php($matchesLine = blank($lineCode) || $station->metroLine?->code === $lineCode || $station->lineSection?->code === $lineCode)
        <option
            value="{{ $station->id }}"
            data-search-label="{{ $station->name }}"
            @unless($showName) data-option-detail="{{ $station->name }}" @endunless
            data-line-code="{{ $station->metroLine?->code }}"
            data-section-code="{{ $station->lineSection?->code }}"
            @selected($matchesLine && (string) $stationId === (string) $station->id)
            @disabled(! $matchesLine)
            @if (! $matchesLine) hidden @endif
        >{{ $station->code }}{{ $showName ? ' · '.$station->name : '' }}</option>
    @endforeach
</select>
