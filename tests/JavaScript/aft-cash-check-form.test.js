import test from 'node:test';
import assert from 'node:assert/strict';
import { createAftCashCheckForm } from '../../resources/js/aft-cash-check-form.js';

const form = (entries = []) => {
    const component = createAftCashCheckForm();
    component.$el = { dataset: { entries: JSON.stringify(entries), today: '2026-11-10', stations: JSON.stringify([{ id: 1, line_code: '7' }]) } };
    component.init();
    return component;
};

test('cash differences subtract EOS from actual and derive the excess deposit', () => {
    const component = form();
    assert.deepEqual(component.cashSummary({ cash_as_per_eos: '1490', actual_cash: '1486' }), { amount: '-4', status: 'Short', deposit: '0' });
    assert.deepEqual(component.cashSummary({ cash_as_per_eos: '6581', actual_cash: '6585' }), { amount: '4', status: 'Excess', deposit: '4' });
    assert.deepEqual(component.cashSummary({ cash_as_per_eos: '0', actual_cash: '0' }), { amount: '0', status: 'OK', deposit: '0' });
    assert.equal(component.cashSummary({ cash_as_per_eos: '', actual_cash: '0' }).status, 'Awaiting cash amounts');
    assert.equal(component.cashSummary({ cash_as_per_eos: '1.5', actual_cash: '0' }).status, 'Awaiting cash amounts');
});

test('removing a cash-check row keeps the other values and gives new rows stable unique keys', () => {
    const component = form([{ operator_name: 'First' }, { operator_name: 'Second' }]);
    const secondKey = component.entries[1]._key;
    component.remove(0);
    component.add();
    assert.equal(component.entries[0].operator_name, 'Second');
    assert.equal(component.entries[0]._key, secondKey);
    assert.notEqual(component.entries[1]._key, secondKey);
    assert.equal(component.entries[1].check_type, 'SURP');
    assert.equal(component.entries[1].check_date, '2026-11-10');
    assert.equal(component.lineFor({ station_id: '1' }), 'L-7');
    assert.equal(component.lineFor({ station_id: '' }), '—');
});

test('calendar dates restore saved ISO dates and legacy display dates without changing the day', () => {
    const component = form([
        { check_date: '2026-10-15' },
        { check_date: '15-10-2026' },
        { check_date: null },
    ]);

    assert.deepEqual(component.entries.map((row) => row.check_date), ['2026-10-15', '2026-10-15', '']);
});

test('the editor always retains at least one row and restores draft values', () => {
    const component = form([{ operator_name: 'Saved', cash_as_per_eos: '0.00', check_type: null }]);
    component.remove(0);
    assert.equal(component.entries.length, 1);
    assert.equal(component.entries[0].operator_name, 'Saved');
    assert.equal(component.entries[0].cash_as_per_eos, '0');
    assert.equal(component.entries[0].check_type, 'SURP');
});

test('AFT overcharge and remarks restore independently for each row and start blank on new rows', () => {
    const component = form([
        { overcharge_amount: 0, aft_remarks: 'First remark' },
        { overcharge_amount: 125, aft_remarks: 'Second remark\nNext line' },
    ]);
    assert.equal(component.entries[0].overcharge_amount, '0');
    assert.equal(component.entries[0].aft_remarks, 'First remark');
    assert.equal(component.entries[1].overcharge_amount, '125');
    assert.equal(component.entries[1].aft_remarks, 'Second remark\nNext line');
    component.remove(0);
    component.add();
    assert.equal(component.entries[0].aft_remarks, 'Second remark\nNext line');
    assert.equal(component.entries[1].overcharge_amount, '');
    assert.equal(component.entries[1].aft_remarks, '');
});

test('station suggestions follow the selected line and clear stale selections', () => {
    const component = form();
    component.stations = [
        { id: 1, line_id: 7, code: 'VN', name: 'Vinobapuri', line_code: '7' },
        { id: 2, line_id: 2, code: 'CT', name: 'Central', line_code: '2' },
    ];
    const row = component.row({ station_id: '1', cash_as_per_eos: '500.00', actual_cash: '501.00' });
    assert.equal(row.line_id, '7');
    assert.equal(row.station_search, 'VN · Vinobapuri');
    assert.equal(row.cash_as_per_eos, '500');
    assert.deepEqual(component.stationsFor(row).map((station) => station.id), [1]);
    row.line_id = '2';
    component.changeLine(row);
    assert.equal(row.station_id, '');
    assert.equal(row.station_search, '');
    row.station_search = 'CT · Central';
    component.selectStation(row);
    assert.equal(row.station_id, '2');
    row.station_search = 'VN · Vinobapuri';
    component.selectStation(row);
    assert.equal(row.station_id, '');
});

test('employee lookup fills known names, preserves edits, and allows unknown IDs', async () => {
    const component = form();
    component.operatorUrl = '/operators';
    const row = component.row({ employee_number: 'EMP-1', employer: 'Different Agency' });
    const originalFetch = globalThis.fetch;
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ operators: [
        { employee_number: 'EMP-1', operator_name: 'Known Operator', employer: 'DMRC' },
    ] }) });
    try {
        await component.lookupOperator(row);
        assert.equal(row.operator_name, 'Known Operator');
        assert.equal(row.employer, 'DMRC');
        row.operator_name = 'Corrected Operator';
        component.applyOperator(row);
        assert.equal(row.operator_name, 'Corrected Operator');
        row.employee_number = 'UNKNOWN';
        await component.lookupOperator(row);
        assert.equal(row.employee_number, 'UNKNOWN');
        assert.equal(row.operator_name, 'Corrected Operator');
        assert.equal(row.employer, '');
    } finally {
        globalThis.fetch = originalFetch;
    }
});

test('late employee responses cannot overwrite a newer selection', async () => {
    const component = form();
    component.operatorUrl = '/operators';
    const row = component.row({ employee_number: 'OLD' });
    const originalFetch = globalThis.fetch;
    let release;
    globalThis.fetch = () => new Promise((resolve) => { release = resolve; });
    try {
        const pending = component.lookupOperator(row);
        row.employee_number = 'NEW';
        release({ ok: true, json: async () => ({ operators: [{ employee_number: 'OLD', operator_name: 'Old Operator', employer: 'DMRC' }] }) });
        await pending;
        assert.equal(row.operator_name, '');
        assert.equal(row.employee_number, 'NEW');
        assert.equal(row.employer, '');
    } finally {
        globalThis.fetch = originalFetch;
    }
});

test('operator names typed while a lookup is pending remain editable', async () => {
    const component = form();
    component.operatorUrl = '/operators';
    const row = component.row({ employee_number: 'EMP-1' });
    const originalFetch = globalThis.fetch;
    let release;
    globalThis.fetch = () => new Promise((resolve) => { release = resolve; });
    try {
        const pending = component.lookupOperator(row);
        row.operator_name = 'User Correction';
        release({ ok: true, json: async () => ({ operators: [{ employee_number: 'EMP-1', operator_name: 'System Name', employer: 'DMRC' }] }) });
        await pending;
        assert.equal(row.operator_name, 'User Correction');
        assert.equal(row.employer, 'DMRC');
    } finally {
        globalThis.fetch = originalFetch;
    }
});

test('contractor employee lookup fills the employer and clears it when the ID is removed', async () => {
    const component = form();
    component.operatorUrl = '/operators';
    const row = component.row({ employee_number: ' EMP-2 ' });
    const originalFetch = globalThis.fetch;
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ operators: [
        { employee_number: 'EMP-2', operator_name: 'Contract Operator', employer: 'Known Agency' },
        { employee_number: 'EMP-20', operator_name: 'Other Operator', employer: 'Other Agency' },
    ] }) });
    try {
        await component.lookupOperator(row);
        assert.equal(row.operator_name, 'Contract Operator');
        assert.equal(row.employer, 'Known Agency');

        row.employee_number = '';
        await component.lookupOperator(row);
        assert.equal(row.operator_name, '');
        assert.equal(row.employer, '');
    } finally {
        globalThis.fetch = originalFetch;
    }
});

test('unknown employee IDs retain manually selected employers', async () => {
    const component = form();
    component.operatorUrl = '/operators';
    const row = component.row({ employee_number: 'EMP-1' });
    const originalFetch = globalThis.fetch;
    globalThis.fetch = async () => ({ ok: true, json: async () => ({ operators: [
        { employee_number: 'EMP-1', operator_name: 'Known Operator', employer: 'DMRC' },
    ] }) });
    try {
        await component.lookupOperator(row);
        row.employer = 'Manual Agency';
        row.employee_number = 'UNKNOWN';
        await component.lookupOperator(row);
        assert.equal(row.employer, 'Manual Agency');
    } finally {
        globalThis.fetch = originalFetch;
    }
});

test('shared employee IDs require an employer choice before filling the operator', () => {
    const component = form();
    const row = component.row({ employee_number: 'EMP-1' });
    row._operators = [
        { employee_number: 'EMP-1', operator_name: 'DMRC Operator', employer: 'DMRC' },
        { employee_number: 'EMP-1', operator_name: 'Contract Operator', employer: 'Known Agency' },
    ];

    component.applyOperator(row);
    assert.equal(row.operator_name, '');
    assert.equal(row.employer, '');
    assert.match(row._operatorMessage, /Choose the employer/);

    row.employer = 'Known Agency';
    component.applyOperator(row);
    assert.equal(row.operator_name, 'Contract Operator');
    assert.equal(row.employer, 'Known Agency');
    assert.equal(row._operatorMessage, '');
});
