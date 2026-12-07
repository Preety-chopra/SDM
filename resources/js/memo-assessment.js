export function createMemoAssessment(selectedClauses = []) {
    return {
        selectedClauses,
        showAllClauses: false,
        clauseAmounts: {},
        proposedTotal: '',

        init() {
            this.clauseAmounts = Object.fromEntries(
                Array.from(this.$el.querySelectorAll('[data-clause-amount]'))
                    .map((input) => [input.dataset.clauseAmount, input.value]),
            );
            this.proposedTotal = this.$el.querySelector('[name="proposed_total"]')?.value ?? '';

            if (this.proposedTotal === '') {
                this.updateProposedTotal();
            }

            this.$watch('selectedClauses', () => this.updateProposedTotal());
            this.$watch('clauseAmounts', () => this.updateProposedTotal());
        },

        updateProposedTotal() {
            this.proposedTotal = this.selectedClauses.reduce(
                (total, id) => total + (Number(this.clauseAmounts[id]) || 0),
                0,
            );
        },
    };
}
