export function createSdmTextSuggestions() {
    return {
        input: null,
        listBox: null,
        options: [],
        matches: [],
        active: -1,
        init() {
            this.input = this.$el.querySelector('input[type="search"]');
            this.listBox = this.$el.querySelector('[role="listbox"]');
            const list = this.$el.querySelector('datalist');
            this.options = Array.from(list.options, ({ value, label }) => ({ value, label }));
            this.input.removeAttribute('list');
            this.input.setAttribute('role', 'combobox');
            this.input.setAttribute('aria-autocomplete', 'list');
            this.input.setAttribute('aria-controls', this.listBox.id);
            this.close();
        },
        search(value) {
            const term = value.trim().toLowerCase();
            if (!term) {
                this.close();
                return;
            }

            this.matches = this.options.filter(({ value, label }) => `${value} ${label}`.toLowerCase().includes(term));
            this.active = -1;
            this.input.setAttribute('aria-expanded', String(this.matches.length > 0));
            this.input.removeAttribute('aria-activedescendant');
        },
        move(event, direction) {
            if (!this.matches.length) {
                return;
            }

            event.preventDefault();
            const count = this.matches.length;
            this.active = this.active === -1 ? (direction === 1 ? 0 : count - 1) : (this.active + direction + count) % count;
            this.input.setAttribute('aria-activedescendant', `${this.listBox.id}-${this.active}`);
            this.listBox.querySelectorAll('[role="option"]')[this.active]?.scrollIntoView({ block: 'nearest' });
        },
        enter(event) {
            if (this.active >= 0) {
                event.preventDefault();
                this.choose(this.matches[this.active].value);
            }
        },
        choose(value) {
            this.input.value = value;
            this.close();
            this.input.form.requestSubmit();
        },
        close() {
            this.matches = [];
            this.active = -1;
            this.input.setAttribute('aria-expanded', 'false');
            this.input.removeAttribute('aria-activedescendant');
        },
    };
}
