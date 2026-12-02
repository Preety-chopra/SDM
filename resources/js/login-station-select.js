export function createLoginStationSelect() {
    return {
        stations: [],
        selectedId: '',
        query: '',
        open: false,
        enhanced: false,
        activeIndex: -1,
        init() {
            this.stations = Array.from(this.$refs.select.options)
                .filter((option) => option.value !== '')
                .map((option) => ({ id: option.value, label: option.text }));
            this.selectedId = this.$refs.select.value;
            this.query = this.stations.find((station) => station.id === this.selectedId)?.label || '';
            this.enhanced = true;
        },
        get filteredStations() {
            const query = this.query.trim().toLowerCase();

            return this.stations.filter((station) => station.label.toLowerCase().includes(query));
        },
        get activeDescendant() {
            return this.open && this.activeIndex >= 0
                ? `station-suggestion-${this.filteredStations[this.activeIndex]?.id}`
                : null;
        },
        search(value) {
            this.query = value;
            this.selectedId = '';
            this.activeIndex = -1;
            this.open = true;
        },
        select(station) {
            this.selectedId = station.id;
            this.query = station.label;
            this.close();
        },
        move(direction) {
            this.open = true;
            const count = this.filteredStations.length;

            if (count === 0) {
                this.activeIndex = -1;
                return;
            }

            this.activeIndex = this.activeIndex < 0
                ? (direction > 0 ? 0 : count - 1)
                : (this.activeIndex + direction + count) % count;
        },
        choose(event) {
            if (!this.open) {
                return;
            }

            event.preventDefault();
            const station = this.filteredStations[this.activeIndex < 0 ? 0 : this.activeIndex];

            if (station) {
                this.select(station);
            }
        },
        close() {
            this.open = false;
            this.activeIndex = -1;
        },
        scrollToActive() {
            this.$nextTick(() => {
                this.$refs.suggestions.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
            });
        },
    };
}
