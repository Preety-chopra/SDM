export function createCmcSdmSummary(config) {
    return {
        months: [...config.months],
        monthToAdd: '',
        addMonth() {
            if (!/^[1-9]\d{3}-(0[1-9]|1[0-2])$/.test(this.monthToAdd)) return;
            this.months = [...new Set([...this.months, this.monthToAdd])].sort();
            this.monthToAdd = '';
        },
        applyFilters(event) {
            event.preventDefault();
            const form = event.currentTarget;
            this.addMonth();
            this.$nextTick(() => form.submit());
        },
        removeMonth(month) {
            if (this.months.length > 1) this.months = this.months.filter((value) => value !== month);
        },
        monthLabel(month) {
            const [year, number] = month.split('-');
            return `${['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][Number(number) - 1]} ${year}`;
        },
        init() {
            this.$nextTick(() => {
                if (config.print) requestAnimationFrame(() => requestAnimationFrame(() => window.print()));
            });
        },
    };
}
