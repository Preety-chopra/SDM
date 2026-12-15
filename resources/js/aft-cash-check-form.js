import { formatLineCode } from './line-code.js';

export function createAftCashCheckForm() {
    return {
        entries: [],
        stations: [],
        lines: [],
        operatorUrl: '',
        today: '',
        nextKey: 0,
        init() {
            this.today = this.$el.dataset.today || '';
            this.stations = JSON.parse(this.$el.dataset.stations || '[]');
            this.lines = JSON.parse(this.$el.dataset.lines || '[]');
            this.operatorUrl = this.$el.dataset.operatorUrl || '';
            this.entries = JSON.parse(this.$el.dataset.entries || '[]').map((entry) => this.row(entry));
            if (this.entries.length === 0) this.add();
        },
        row(values = {}) {
            const station = this.stations.find((option) => String(option.id) === String(values.station_id));
            const line = this.lines.find((option) => option.code === values.line_code);
            const row = {
                check_date: this.today, line_id: '', station_id: '', check_type: 'SURP', tom_number: '', check_time: '',
                operator_name: '', employee_number: '', employer: '', eos_number: '',
                cash_as_per_eos: '', actual_cash: '', hidden_amount: '', overcharge_amount: '', aft_remarks: '',
                ...values, _key: this.nextKey++, _operators: [], _autoOperator: '', _autoEmployer: '', _resolvedEmployee: '', _lookupVersion: 0, _operatorMessage: '',
            };
            row.line_id = String(values.line_id || station?.line_id || line?.id || '');
            row.check_type = 'SURP';
            row.station_search = station ? this.stationLabel(station) : '';
            row.check_date = String(row.check_date || '').replace(/^(\d{2})-(\d{2})-(\d{4})$/, '$3-$2-$1');
            for (const field of ['cash_as_per_eos', 'actual_cash', 'hidden_amount', 'overcharge_amount']) {
                row[field] = String(row[field] ?? '').replace(/^(\d+)\.00$/, '$1');
            }
            return row;
        },
        add() {
            if (this.entries.length < 100) this.entries.push(this.row());
        },
        remove(index) {
            if (this.entries.length > 1) this.entries.splice(index, 1);
        },
        lineFor(row) {
            return formatLineCode(this.stations.find((station) => String(station.id) === String(row.station_id))?.line_code) || '—';
        },
        stationsFor(row) {
            return this.stations.filter((station) => String(station.line_id) === String(row.line_id));
        },
        stationLabel(station) {
            return station.label || `${station.code} · ${station.name}`;
        },
        changeLine(row) {
            row.station_id = '';
            row.station_search = '';
        },
        selectStation(row) {
            const search = row.station_search.trim().toLocaleLowerCase();
            const matches = this.stationsFor(row).filter((station) =>
                [this.stationLabel(station), station.code, station.name].some((value) => value.toLocaleLowerCase() === search));
            row.station_id = matches.length === 1 ? String(matches[0].id) : '';
        },
        async lookupOperator(row) {
            const term = row.employee_number.trim();
            const version = ++row._lookupVersion;
            row._operatorMessage = '';
            row._operators = [];
            if (row._resolvedEmployee && !row._resolvedEmployee.startsWith(`${term}|`)) {
                if (row.operator_name === row._autoOperator) row.operator_name = '';
                if (row.employer === row._autoEmployer) row.employer = '';
                row._resolvedEmployee = '';
                row._autoOperator = '';
                row._autoEmployer = '';
            }
            if (!term || !this.operatorUrl) return;
            const operatorName = row.operator_name;
            try {
                const response = await fetch(`${this.operatorUrl}?${new URLSearchParams({ term })}`, { headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('Lookup unavailable');
                const data = await response.json();
                if (version !== row._lookupVersion || term !== row.employee_number.trim()) return;
                row._operators = data.operators;
                this.applyOperator(row, row.operator_name !== operatorName);
            } catch {
                if (version === row._lookupVersion && term === row.employee_number.trim()) {
                    row._operatorMessage = 'Suggestions are unavailable. Enter the operator name manually.';
                }
            }
        },
        applyOperator(row, preserveName = false) {
            const matches = row._operators.filter((operator) => operator.employee_number.toLocaleLowerCase() === row.employee_number.trim().toLocaleLowerCase());
            const scoped = matches.length > 1 && row.employer ? matches.filter((operator) => operator.employer === row.employer) : matches;
            if (scoped.length !== 1) {
                row._operatorMessage = matches.length > 1 ? 'Choose the employer to identify the operator, or enter the name manually.' : '';
                return;
            }
            const operator = scoped[0];
            const key = `${row.employee_number.trim()}|${operator.employer}`;
            if (row._resolvedEmployee === key) return;
            if (!preserveName) row.operator_name = operator.operator_name;
            row.employer = operator.employer;
            row._autoOperator = operator.operator_name;
            row._autoEmployer = operator.employer;
            row._resolvedEmployee = key;
            row._operatorMessage = '';
        },
        cashSummary(row) {
            const whole = (amount) => {
                if (!/^\d{1,12}$/.test(String(amount ?? ''))) return null;
                return Number(amount);
            };
            const actual = whole(row.actual_cash);
            const expected = whole(row.cash_as_per_eos);
            if (actual === null || expected === null) return { amount: '—', status: 'Awaiting cash amounts', deposit: '—' };
            const difference = actual - expected;
            return { amount: String(difference), status: difference === 0 ? 'OK' : (difference < 0 ? 'Short' : 'Excess'), deposit: String(Math.max(0, difference)) };
        },
    };
}
