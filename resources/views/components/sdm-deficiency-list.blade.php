@props(['labels' => [], 'chart' => false])

@if($chart)
    <ul x-show="(memo.deficiency_labels ?? []).length" {{ $attributes->class(['grid list-disc gap-0.5 whitespace-normal break-words pl-4']) }}>
        <template x-for="(deficiency, deficiencyIndex) in memo.deficiency_labels ?? []" :key="deficiencyIndex">
            <li x-text="deficiency"></li>
        </template>
    </ul>
    <span x-show="!(memo.deficiency_labels ?? []).length">—</span>
@else
    @php($items = collect(is_string($labels) ? preg_split('/\R/u', $labels) : $labels)->filter(fn ($label) => filled($label)))
    @if($items->isNotEmpty())
        <ul {{ $attributes->class(['grid list-disc gap-0.5 whitespace-normal break-words pl-4']) }}>
            @foreach($items as $label)
                <li>{{ $label }}</li>
            @endforeach
        </ul>
    @else
        <span>—</span>
    @endif
@endif
