export function createMemoAssessment(selectedClauses = []) {
    return {
        selectedClauses,
        showAllClauses: false,
        clauseAmounts: {},
        clauseBadInputs: {},
        proposedTotal: '',
        proposedTotalBadInput: false,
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
                this.clauseBadInputs[id] = false;
            }
            if (type === 'cash_check' && clause && (details.amount || details.hidden_cash_amount)) {
                const mismatch = Number(details.amount || 0);
                const limits = [10, 15, 25, 35, 45, 55, 65, 75, 85, 99.99, Infinity];
                const amounts = clause.cash_amounts || [0, 100, 200, 300, 400, 500, 600, 700, 800, 900, 1000];
                const amount = Number(amounts[limits.findIndex((limit) => mismatch <= limit)]);
                this.clauseAmounts[id] = Math.min(amount, clause.maximum ?? amount);
                this.clauseBadInputs[id] = false;
            }
            this.updateNegativePoints();
            this.updateProposedTotal();
        },

        clauseMaximum(id) {
            const clause = this.clauses[id];

            return clause?.calculation_type === 'maximum' ? clause.maximum ?? null : null;
        },

        clauseAmountError(id) {
            const value = this.clauseAmounts[id];
            if (value === undefined) return '';

            const error = this.penaltyAmountError(value, 'Proposed amount', this.clauseBadInputs[id]);
            if (error) return error;

            const maximum = this.clauseMaximum(id);
            if (maximum !== null && Number(value) > maximum) {
                return `Proposed amount cannot exceed ₹${Number(maximum).toLocaleString('en-IN')}.`;
            }

            const expected = this.calculatedClauseAmount(id);

            return expected !== null && Number(value) !== expected
                ? `Proposed amount must use the contractual calculation of ₹${expected.toLocaleString('en-IN')}.`
                : '';
        },

        penaltyAmountError(value, label, badInput = false) {
            const name = label.toLowerCase();
            const text = String(value ?? '').trim();
            if (badInput) return `Enter a numeric ${name}.`;
            if (text === '') return `${label} is required.`;
            if (!/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?$/i.test(text) || !Number.isFinite(Number(text))) {
                return `Enter a numeric ${name}.`;
            }
            if (Number(text) < 0) return `${label} cannot be negative.`;
            if (!Number.isInteger(Number(text))) return `Enter the ${name} in whole rupees.`;

            return '';
        },

        calculatedClauseAmount(id) {
            const clause = this.clauses[id];
            if (!['fixed', 'per_day_per_worker', 'fixed_plus_cost'].includes(clause?.calculation_type)) return null;
            if (clause.calculated_amount != null) return Math.round(Number(clause.calculated_amount));
            if (clause?.base_amount == null) return null;
            const base = Number(clause.base_amount);
            const inputs = clause.inputs || {};
            switch (clause.calculation_type) {
                case 'fixed': return Math.round(base);
                case 'per_day_per_worker': return Math.round(base * Number(inputs.days || 0) * Number(inputs.workers || 0));
                case 'fixed_plus_cost': return Math.round(base + Number(inputs.additional_cost || 0));
                default: return null;
            }
        },

        get proposedTotalError() {
            return this.penaltyAmountError(this.proposedTotal, 'Total proposed amount', this.proposedTotalBadInput);
        },

        updateProposedTotalInput(value, badInput = false) {
            this.proposedTotal = value;
            this.proposedTotalBadInput = badInput;
        },

        updateClauseAmount(id, value, badInput = false) {
            this.clauseAmounts[id] = value;
            this.clauseBadInputs[id] = badInput;
            this.updateProposedTotal();
        },

        updateCalculation(id, field, value) {
            const clause = this.clauses[id];
            if (!clause) return;
            this.clauseBadInputs[id] = false;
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
            this.proposedTotalBadInput = false;
            this.proposedTotal = this.selectedClauses.reduce(
                (total, id) => total + (Number(this.clauseAmounts[id]) || 0),
                0,
            );
        },
    };
}
