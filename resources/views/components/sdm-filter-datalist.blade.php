@props(['id', 'options'])

<div x-data="sdmTextSuggestions" @input="search($event.target.value)" @click.outside="close()" @focusout="close()"
    @keydown.down="move($event, 1)" @keydown.up="move($event, -1)" @keydown.enter="enter($event)" @keydown.escape="close()"
    {{ $attributes }}>
    {{ $slot }}
    <datalist id="{{ $id }}">
        @foreach($options as $value => $label)
            <option value="{{ $value }}" label="{{ $label }}"></option>
        @endforeach
    </datalist>
    <ul x-ref="matches" id="{{ $id }}-matches" role="listbox" aria-label="Suggestions" x-cloak x-show="matches.length"
        class="mt-2 max-h-52 divide-y divide-gray-100 overflow-y-auto overscroll-contain rounded-lg border border-gray-200 bg-white text-sm font-normal normal-case tracking-normal text-gray-900 dark:divide-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
        <template x-for="(option, index) in matches" :key="option.value">
            <li role="option" :id="`${$refs.matches.id}-${index}`" :aria-selected="active === index" @mousedown.prevent @click="choose(option.value)"
                class="cursor-pointer whitespace-normal break-words px-3 py-2.5 leading-5 hover:bg-emerald-50 dark:hover:bg-gray-800"
                :class="active === index ? 'bg-emerald-50 dark:bg-gray-700' : ''">
                <span x-text="option.label"></span>
                <span x-show="option.value !== option.label" x-text="option.value" class="block text-xs text-gray-600 dark:text-gray-300"></span>
            </li>
        </template>
    </ul>
</div>
