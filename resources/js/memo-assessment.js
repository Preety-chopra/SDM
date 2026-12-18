export function createMemoAssessment(selectedClauses = []) {
    return {
        selectedClauses,
        showAllClauses: false,
        clauseAmounts: {},
        proposedTotal: '',
        deficiencyOptions: [],
        clauses: {},
        additionalDeficiencies: {},
        editingDeficiencies: true,
        originalClauses: [...selectedClauses],
        baseNegativePoints: 0,
        negativePoints: 0,

        init() {
            this.deficiencyOptions = JSON.parse(this.$el.dataset?.deficiencyOptions || '[]');
            this.clauses = JSON.parse(this.$el.dataset?.assessmentClauses || '{}');
            this.additionalDeficiencies = JSON.parse(this.$el.dataset?.additionalDeficiencies || '{}');
            this.baseNegativePoints = Number(this.$el.dataset?.negativePoints || 0);
            this.negativePoints = Number(this.$el.dataset?.currentNegativePoints ?? this.baseNegativePoints);
            for (const input of this.$el.querySelectorAll('[data-calculation-clause]')) {
                const clause = this.clauses[input.dataset.calculationClause];
                if (clause) clause.inputs = { ...clause.inputs, [input.dataset.calculationField]: input.value };
            }
            this.clauseAmounts = Object.fromEntries(
                Array.from(this.$el.querySelectorAll('[data-clause-amount]'))
                    .map((input) => [input.dataset.clauseAmount, input.value]),
            );
            this.proposedTotal = this.$el.querySelector('[name="proposed_total"]')?.value ?? '';

            if (this.proposedTotal === '') {
                this.updateProposedTotal();
            }

            this.$watch('selectedClauses', () => {
                for (const option of this.deficiencyOptions) {
                    if (option.clause_id && !this.selectedClauses.includes(String(option.clause_id))) {
                        delete this.additionalDeficiencies[option.value];
                    }
                }
                this.updateNegativePoints();
                this.updateProposedTotal();
            });
            this.$watch('clauseAmounts', () => this.updateProposedTotal());
        },

        get availableDeficiencies() {
            return this.deficiencyOptions.filter((option) => !this.additionalDeficiencies[option.value]
                && (!option.recorded || (option.clause_id && !this.selectedClauses.includes(String(option.clause_id)))));
        },

        clauseLabel(id, fallback) {
            return this.deficiencyOptions
                .filter((option) => option.clause_id != null && String(option.clause_id) === String(id)
                    && (option.recorded || this.additionalDeficiencies[option.value]))
                .map((option) => option.label)
                .join('; ') || fallback;
        },

        addDeficiency(type) {
            const option = this.deficiencyOptions.find((item) => item.value === type);
            if (!option || this.additionalDeficiencies[type]) return;

            if (!option.recorded) this.additionalDeficiencies[type] = { type };
            this.editingDeficiencies = true;
            if (option.clause_id) {
                const id = String(option.clause_id);
                if (!this.selectedClauses.includes(id)) {
                    this.selectedClauses.push(id);
                    this.clauseAmounts[id] = this.clauses[id]?.amount ?? '';
                }
            }
            this.showAllClauses = false;
            this.updateNegativePoints();
            this.updateProposedTotal();
        },

        removeDeficiency(type) {
            const option = this.deficiencyOptions.find((item) => item.value === type);
            delete this.additionalDeficiencies[type];
            const id = String(option?.clause_id || '');
            const stillUsed = this.deficiencyOptions.some((item) => String(item.clause_id) === id && this.additionalDeficiencies[item.value]);
            if (id && !this.originalClauses.includes(id) && !stillUsed) {
                this.selectedClauses = this.selectedClauses.filter((selected) => selected !== id);
            }
            this.updateNegativePoints();
            this.updateProposedTotal();
        },

        completeDeficiencies() {
            const inputs = this.$el.querySelectorAll('[data-additional-deficiency-editor] input, [data-additional-deficiency-editor] select, [data-additional-deficiency-editor] textarea');
            for (const input of inputs) {
                if (!input.disabled && !input.reportValidity()) return false;
            }

            for (const type of Object.keys(this.additionalDeficiencies)) {
                this.updateDeficiency(type);
            }
            this.updateNegativePoints();
            this.updateProposedTotal();
            this.showAllClauses = false;
            this.editingDeficiencies = false;
            return true;
        },

        updateDeficiency(type) {
            const details = this.additionalDeficiencies[type];
            const option = this.deficiencyOptions.find((item) => item.value === type);
            const id = String(option?.clause_id || '');
            const clause = this.clauses[id];
            if (!details) return;

            if (type === 'late_reporting' && details.booked_shift_from && details.actual_reporting_time) {
                const minutes = (time) => time.split(':').reduce((hours, part) => hours * 60 + Number(part), 0);
                const delay = (minutes(details.actual_reporting_time) - minutes(details.booked_shift_from) + 1440) % 1440;
                const amount = delay <= 10 ? 0 : delay <= 30 ? 100 : delay <= 60 ? 200 : delay <= 120 ? 300 : 500;
                this.clauseAmounts[id] = Math.min(amount, clause?.maximum ?? amount);
            }
            if (type === 'cash_check' && clause && (details.amount || details.hidden_cash_amount)) {
                const mismatch = Number(details.amount || 0);
                const limits = [10, 15, 25, 35, 45, 55, 65, 75, 85, 99.99, Infinity];
                const amounts = clause.cash_amounts || [0, 100, 200, 300, 400, 500, 600, 700, 800, 900, 1000];
                const amount = Number(amounts[limits.findIndex((limit) => mismatch <= limit)]);
                this.clauseAmounts[id] = Math.min(amount, clause.maximum ?? amount);
            }
            this.updateNegativePoints();
            this.updateProposedTotal();
        },

        clauseMaximum(id) {
            const clause = this.clauses[id];

            return clause?.calculation_type === 'maximum' ? clause.maximum ?? null : null;
        },

        clauseAmountError(id) {
            const maximum = this.clauseMaximum(id);

            return maximum !== null && Number(this.clauseAmounts[id]) > maximum
                ? `Proposed amount cannot exceed ₹${Number(maximum).toLocaleString('en-IN')}.`
                : '';
        },

        updateClauseAmount(id, value) {
            this.clauseAmounts[id] = value;
            this.updateProposedTotal();
        },

        updateCalculation(id, field, value) {
            const clause = this.clauses[id];
            if (!clause) return;
            clause.inputs = { ...clause.inputs, [field]: value };
            if (clause.calculation_type === 'per_day_per_worker') {
                this.clauseAmounts[id] = Math.round(Number(clause.base_amount) * Number(clause.inputs.days || 0) * Number(clause.inputs.workers || 0));
            } else if (clause.calculation_type === 'fixed_plus_cost') {
                this.clauseAmounts[id] = Math.round(Number(clause.base_amount) + Number(clause.inputs.additional_cost || 0));
            }
            this.updateProposedTotal();
        },

        updateNegativePoints() {
            this.negativePoints = this.deficiencyOptions.reduce((points, option) => {
                const details = this.additionalDeficiencies[option.value];
                if (!details) return points;
                if (option.value === 'cash_check') {
                    const amount = Number(details.amount || 0);
                    return Math.max(points, amount <= 50 ? 0 : amount < 100 ? 3 : 5, Number(details.hidden_cash_amount || 0) > 0 ? 10 : 0);
                }
                return Math.max(points, Number(option.points || 0));
            }, this.baseNegativePoints);
        },

        updateProposedTotal() {
            this.proposedTotal = this.selectedClauses.reduce(
                (total, id) => total + (Number(this.clauseAmounts[id]) || 0),
                0,
            );
        },
    };
}
