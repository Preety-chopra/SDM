export function createStationLineFilter() {
    return {
        options: [],
        init() {
            this.options = Array.from(this.$el.options);
            this.update(this.$el.form.elements.namedItem('line_code')?.value || '');
        },
        lineChanged(event) {
            if (event.target.name === 'line_code' && event.target.form === this.$el.form) {
                this.update(event.target.value);
            }
        },
        update(lineCode) {
            const selected = this.$el.value;
            const visible = this.options.filter((option) => option.value === '' || !lineCode
                || option.dataset.lineCode === lineCode || option.dataset.sectionCode === lineCode);

            for (const option of visible) {
                option.hidden = false;
                option.disabled = false;
            }

            this.$el.replaceChildren(...visible);
            this.$el.value = visible.some((option) => option.value === selected) ? selected : '';
        },
    };
}
