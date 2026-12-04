export function createEmployeeHistorySearch(url, request = (...args) => fetch(...args)) {
    return {
        contractorId: '',
        employeeNumber: '',
        suggestions: [],
        requestId: 0,
        init() {
            this.contractorId = this.$el.dataset.contractorId || '';
            this.employeeNumber = this.$el.dataset.employeeNumber || '';
        },
        clearSuggestions() {
            this.requestId++;
            this.suggestions = [];
        },
        async suggest() {
            this.clearSuggestions();
            const term = this.employeeNumber.trim();
            if (!term) {
                return;
            }

            const requestId = this.requestId;
            const parameters = new URLSearchParams({ term });
            if (this.contractorId) {
                parameters.set('contractor_id', this.contractorId);
            }
            try {
                const response = await request(`${url}?${parameters}`, { headers: { Accept: 'application/json' } });
                if (!response.ok) {
                    return;
                }
                const numbers = await response.json();
                if (requestId === this.requestId) {
                    this.suggestions = numbers;
                }
            } catch {
                // The history search remains available when suggestions cannot load.
            }
        },
    };
}
