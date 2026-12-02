@props(['options', 'value' => ''])

<div class="relative" x-data="loginStationSelect" @click.outside="close">
    <select
        id="station_id" name="station_id"
        x-ref="select"
        x-model="selectedId"
        :class="{ 'hidden': enhanced }"
        aria-label="Station"
        class="block h-[52px] w-full rounded-xl border border-slate-200 bg-white px-4 py-3.5 text-[15px] text-slate-900 shadow-sm outline-none transition hover:border-slate-300 focus:border-emerald-600 focus:ring-4 focus:ring-emerald-100"
    >
        <option value="">Select station</option>
        @foreach($options as $station)
            <option value="{{ $station['id'] }}" @selected((string) $value === (string) $station['id'])>{{ $station['label'] }}</option>
        @endforeach
    </select>

    <input
        x-cloak
        id="station_search"
        type="text"
        :value="query"
        @input="search($event.target.value)"
        @focus="open = true"
        @blur="close"
        @keydown.down.prevent="move(1); scrollToActive()"
        @keydown.up.prevent="move(-1); scrollToActive()"
        @keydown.enter="choose($event)"
        @keydown.escape.prevent.stop="close"
        autocomplete="off"
        placeholder="Type a station name"
        role="combobox"
        aria-autocomplete="list"
        aria-controls="station-suggestions"
        :aria-expanded="open"
        :aria-activedescendant="activeDescendant"
        class="block h-[52px] w-full rounded-xl border border-slate-200 bg-white px-4 py-3.5 text-[15px] text-slate-900 shadow-sm outline-none transition placeholder:text-slate-400 hover:border-slate-300 focus:border-emerald-600 focus:ring-4 focus:ring-emerald-100"
    />

    <ul
        x-cloak
        x-show="open"
        id="station-suggestions"
        x-ref="suggestions"
        role="listbox"
        aria-label="Stations"
        class="absolute z-30 mt-1 max-h-32 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-xl"
    >
        <template x-for="(station, index) in filteredStations" :key="station.id">
            <li
                :id="`station-suggestion-${station.id}`"
                role="option"
                :aria-selected="activeIndex === index"
                @mousedown.prevent
                @click="select(station)"
                :class="{ 'bg-emerald-50': activeIndex === index }"
                class="cursor-pointer px-4 py-2 text-sm text-slate-900 hover:bg-emerald-50"
                x-text="station.label"
            ></li>
        </template>
        <li x-show="filteredStations.length === 0" role="presentation" class="px-4 py-2 text-sm text-slate-500">
            <span role="status">No stations found.</span>
        </li>
    </ul>
</div>
