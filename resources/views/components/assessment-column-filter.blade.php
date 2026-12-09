@props(['field', 'label', 'options' => [], 'selected' => '', 'form' => null, 'dynamic' => false, 'tone' => 'header'])

<x-column-filter-dropdown :label="$label" :active="filled($selected)" :tone="$tone">
    @if($dynamic)
        <select x-ref="picker" data-filter-picker aria-label="Filter by {{ $label }}"
            x-model="chartAssessmentFilters.{{ $field }}" @change="loadChartMemos()"
            class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
            <option value="">All values</option>
            <template x-for="option in chartAssessmentOptions.{{ $field }} || []" :key="option.value">
                <option :value="option.value" x-text="option.label"></option>
            </template>
        </select>
    @else
        @php($filterFormId = $form ?? 'assessment-filter-'.\Illuminate\Support\Str::uuid())
        @unless($form)
            <form id="{{ $filterFormId }}" method="GET" action="{{ request()->url() }}">
                @foreach(request()->query() as $name => $value)
                    @if(is_scalar($value) && ! in_array($name, [$field, 'page', 'memos_page', 'historical_page', 'filled_page', 'acknowledge_notifications'], true))
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endif
                @endforeach
        @endunless
        <select x-ref="picker" data-filter-picker form="{{ $filterFormId }}" name="{{ $field }}" aria-label="Filter by {{ $label }}" @change="$el.form.requestSubmit()"
            class="block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
            <option value="">All values</option>
            @if(filled($selected) && ! collect($options)->contains(fn ($option) => (string) $option['value'] === (string) $selected))
                <option value="{{ $selected }}" selected>{{ \App\Support\AssessmentColumnFilters::options(collect([$selected]), $field)->first()['label'] }}</option>
            @endif
            @foreach($options as $option)
                <option value="{{ $option['value'] }}" @selected((string) $selected === (string) $option['value'])>{{ $option['label'] }}</option>
            @endforeach
        </select>
        <x-input-error :messages="$errors->get($field)" class="mt-2" />
        @unless($form)</form>@endunless
    @endif
</x-column-filter-dropdown>
