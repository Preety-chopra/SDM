export function createColumnFilterDropdown() {
    return {
        isOpen: false,
        select: null,
        matches: [],
        init() {
            this.select = this.$el.querySelector('select');
            this.filter('');
        },
        open(event) {
            this.isOpen = event.newState === 'open';

            if (!this.isOpen) {
                return;
            }

            if (!this.select) {
                this.$refs.controls?.querySelector('input')?.focus({ preventScroll: true });
                return;
            }

            this.$refs.optionSearch.value = '';
            this.filter('');
            this.$refs.optionSearch.focus({ preventScroll: true });
        },
        filter(query) {
            if (!this.select) {
                return;
            }

            const term = query.trim().toLowerCase();
            this.matches = Array.from(this.select.options)
                .filter((option) => !option.hidden && !option.disabled)
                .filter(({ label, value, dataset }) => `${label} ${value} ${dataset?.searchLabel ?? ''}`.toLowerCase().includes(term))
                .map(({ label, value, dataset }) => ({
                    label,
                    value,
                    detail: dataset?.optionDetail,
                    applied: value === this.select.value,
                }));
        },
        chooseFirst(query) {
            if (query.trim() && this.matches.length) {
                this.choose(this.matches[0].value);
            }
        },
        choose(value) {
            this.select.value = value;
            this.select.dispatchEvent(new Event('change', { bubbles: true }));
        },
        moveFocus(event, direction) {
            const buttons = Array.from(this.$refs.choices.querySelectorAll('button'));
            if (!buttons.length) {
                return;
            }

            event.preventDefault();
            const focused = buttons.indexOf(event.target);
            const next = focused < 0 ? (direction > 0 ? 0 : buttons.length - 1) : focused + direction;

            (buttons[next] ?? this.$refs.optionSearch).focus();
        },
    };
}
