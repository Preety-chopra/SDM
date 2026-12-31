import test from 'node:test';
import assert from 'node:assert/strict';

import { createSdmConfirmation } from '../../resources/js/sdm-confirmation.js';

const confirmation = (overrides = {}) => Object.assign(createSdmConfirmation(), {
    $dispatch: () => {},
    ...overrides,
});

for (const source of ['saved memo', 'current form']) {
    test(`SM confirmation displays ${source} details in the requested seven-field order`, () => {
        const details = [
            { label: 'Line', value: 'L-5 · Green Line' },
            { label: 'Station', value: 'Paschim Vihar West' },
            { label: 'Incident date', value: '19-08-2026' },
            { label: 'SDM type', value: 'Ticket Vending Services' },
            { label: 'Deficiencies', value: 'Poor dress code, Late reporting' },
            { label: 'Staff name', value: 'Operator1', highlight: true },
            { label: 'Staff employee number', value: '001234', highlight: true },
            { label: 'Incident time', value: '10:30' },
            { label: 'Priority', value: 'Urgent' },
        ];
        const controls = new Map(details.map((item) => [item.label, { value: item.value, type: 'text' }]));
        controls.set('forward_to_employee_number', {
            value: 'AM12345', type: 'text', dataset: { previewValue: 'am01(AM12345)' },
        });
        const form = {
            dataset: {
                confirmationLayout: 'station-manager',
                confirmationShowAction: 'false',
                confirmationPreview: JSON.stringify(source === 'saved memo' ? details : []),
                confirmationFields: JSON.stringify([
                    ...(source === 'current form' ? details.map(({ value, ...item }) => ({ ...item, name: item.label })) : []),
                    { label: 'Forward to', name: 'forward_to_employee_number', actions: ['forward'] },
                ]),
            },
            elements: { namedItem: (name) => controls.get(name) ?? null },
        };

        assert.deepEqual(confirmation().buildSdmPreview(form, { value: 'forward', dataset: {} }), [
            { label: 'Line', value: 'L-5 · Green Line' },
            { label: 'Station', value: 'Paschim Vihar West' },
            { label: 'SDM type', value: 'Ticket Vending Services' },
            { label: 'Deficiencies', value: 'Poor dress code, Late reporting' },
            { label: 'Incident date', value: '19-08-2026' },
            { label: 'Staff Details', value: 'Operator1 / 001234', highlight: true },
            { label: 'Forward To', value: 'am01(AM12345)' },
        ]);
    });
}

for (const source of ['saved assessment', 'current assessment']) {
    test(`line manager confirmation shows only the eight requested details using the ${source}`, () => {
        const amount = { value: '2500', type: 'hidden' };
        const form = {
            dataset: {
                confirmationLayout: 'line-manager',
                confirmationPreview: JSON.stringify([
                    { label: 'Line', value: 'L-5 · Green Line' },
                    { label: 'Station', value: 'Paschim Vihar West' },
                    { label: 'Incident date', value: '19-08-2026' },
                    { label: 'SDM type', value: 'Ticket Vending Services' },
                    { label: 'Deficiencies', value: 'Poor dress code, Late reporting' },
                    { label: 'Staff name', value: 'Operator1', highlight: true },
                    { label: 'Staff employee number', value: '001234', highlight: true },
                    { label: 'Incident time', value: '10:30' },
                ]),
                confirmationFields: JSON.stringify([
                    { label: 'Forward to', value: 'Recipient / 000222', actions: ['forward'] },
                    source === 'saved assessment'
                        ? { label: 'Proposed penalty amount', value: '₹2,500' }
                        : { label: 'Proposed penalty amount', name: 'proposed_total', format: 'rupees' },
                    { label: 'Staff action', value: 'Warning' },
                    { label: 'Bill month', value: '2026-08' },
                    { label: 'Monthly bill value', value: '100000' },
                    { label: 'Remarks', value: 'Private review remarks' },
                ]),
            },
            elements: { namedItem: (name) => name === 'proposed_total' ? amount : null },
        };
        const state = confirmation();
        const expected = [
            { label: 'Line', value: 'L-5 · Green Line' },
            { label: 'Station', value: 'Paschim Vihar West' },
            { label: 'SDM Type', value: 'Ticket Vending Services' },
            { label: 'Deficiencies', value: 'Poor dress code, Late reporting' },
            { label: 'Incident Date', value: '19-08-2026' },
            { label: 'Staff Details', value: 'Operator1 / 001234', highlight: true },
            { label: 'Forward to', value: 'Recipient / 000222' },
            { label: 'Total Proposed Penalty Amount', value: '₹2,500' },
        ];

        assert.deepEqual(state.buildSdmPreview(form, { value: 'forward', dataset: {} }), expected);
        assert.deepEqual(state.buildSdmPreview(form, { value: 'cancel_after_counselling', dataset: {} }), expected.filter((item) => item.label !== 'Forward to'));

        if (source === 'current assessment') {
            amount.value = '0';
            assert.deepEqual(state.buildSdmPreview(form, { value: 'forward', dataset: {} }), [
                ...expected.slice(0, -1),
                { label: 'Total Proposed Penalty Amount', value: '₹0' },
            ]);
        }
    });
}

test('forwarding recipients are shown only for actions that send the SDM', () => {
    const form = {
        dataset: {
            confirmationShowAction: 'false',
            confirmationFields: JSON.stringify([
                { label: 'Forward to', value: 'Recipient · 001234', actions: ['forward', 'request_cancellation'] },
            ]),
        },
    };
    const state = confirmation();

    assert.deepEqual(state.buildSdmPreview(form, { value: 'forward', dataset: {} }), [
        { label: 'Forward to', value: 'Recipient · 001234' },
    ]);
    assert.deepEqual(state.buildSdmPreview(form, { value: 'request_cancellation', dataset: {} }), [
        { label: 'Forward to', value: 'Recipient · 001234' },
    ]);
    assert.deepEqual(state.buildSdmPreview(form, { value: 'cancel_after_counselling', dataset: {} }), []);
});

test('line manager preview formats the current proposed penalty including zero', () => {
    const amount = { value: '2500', type: 'hidden' };
    const form = {
        dataset: {
            confirmationShowAction: 'false',
            confirmationFields: JSON.stringify([
                { label: 'Proposed penalty amount', name: 'proposed_total', format: 'rupees' },
            ]),
        },
        elements: { namedItem: () => amount },
    };
    const state = confirmation();

    assert.deepEqual(state.buildSdmPreview(form, { dataset: {} }), [
        { label: 'Proposed penalty amount', value: '₹2,500' },
    ]);
    amount.value = '0';
    assert.deepEqual(state.buildSdmPreview(form, { dataset: {} }), [
        { label: 'Proposed penalty amount', value: '₹0' },
    ]);
});

test('an inspected station supplies its current line to the confirmation', () => {
    const option = { dataset: { line: 'L-1 · Red Line' } };
    const form = {
        dataset: {
            confirmationShowAction: 'false',
            confirmationFields: JSON.stringify([{ label: 'Line', name: 'station_id', optionData: 'line' }]),
        },
        elements: { namedItem: () => ({ type: 'select-one', selectedOptions: [option] }) },
    };

    assert.deepEqual(confirmation().buildSdmPreview(form, { dataset: {} }), [
        { label: 'Line', value: 'L-1 · Red Line' },
    ]);
    option.dataset.line = 'L-2 · Yellow Line';
    assert.deepEqual(confirmation().buildSdmPreview(form, { dataset: {} }), [
        { label: 'Line', value: 'L-2 · Yellow Line' },
    ]);
});

test('cancel closes the preview without submitting the form', () => {
    let submissions = 0;
    const form = {
        reportValidity: () => true,
        requestSubmit: () => submissions++,
        dataset: { confirmationPreview: '[]', confirmationFields: '[]' },
    };
    const submitter = { dataset: { sdmConfirm: '', confirmationAction: 'Submit SDM' } };
    const state = confirmation();

    state.requestSdmConfirmation({
        currentTarget: form,
        preventDefault: () => {},
        submitter,
    });
    state.cancelSdmConfirmation();

    assert.equal(submissions, 0);
    assert.equal(state.pendingForm, null);
    assert.equal(state.pendingSubmitter, null);
    assert.equal(state.isSubmitting, false);
});

test('confirm resumes the original action exactly once', () => {
    let submittedWith = null;
    let submissions = 0;
    const submitter = { dataset: { sdmConfirm: '', confirmationAction: 'Forward SDM' } };
    const form = {
        reportValidity: () => true,
        requestSubmit: (button) => {
            submissions++;
            submittedWith = button;
        },
        dataset: { confirmationPreview: '[]', confirmationFields: '[]' },
    };
    const state = confirmation();

    state.requestSdmConfirmation({
        currentTarget: form,
        preventDefault: () => {},
        submitter,
    });
    state.confirmSdmAction();
    state.confirmSdmAction();

    assert.equal(submissions, 1);
    assert.equal(submittedWith, submitter);
    assert.equal(state.isSubmitting, true);
});

test('invalid forms show validation instead of the preview', () => {
    let dispatched = false;
    const state = confirmation({ $dispatch: () => dispatched = true });

    state.requestSdmConfirmation({
        currentTarget: {
            reportValidity: () => false,
            dataset: { confirmationPreview: '[]', confirmationFields: '[]' },
        },
        preventDefault: () => {},
        submitter: { dataset: { sdmConfirm: '', confirmationAction: 'Submit SDM' } },
    });

    assert.equal(dispatched, false);
    assert.equal(state.pendingForm, null);
});

test('confirmation revalidates current fields and stays usable when validation fails', () => {
    let valid = true;
    let submissions = 0;
    const form = {
        dataset: {}, reportValidity: () => valid,
        requestSubmit: () => submissions++,
    };
    const state = confirmation();
    state.requestSdmConfirmation({ currentTarget: form, preventDefault() {},
        submitter: { dataset: { sdmConfirm: '' }, value: 'forward' },
    });
    valid = false;

    state.confirmSdmAction();

    assert.equal(submissions, 0);
    assert.equal(state.isSubmitting, false);
    assert.equal(state.confirmationApproved, false);
    valid = true;
    state.confirmSdmAction();
    assert.equal(submissions, 1);
});

test('preview combines safe fixed values with current form values', () => {
    const fields = new Map([
        ['incident_date', { value: '2026-09-23', type: 'date' }],
        ['service_type', {
            value: 'cfs',
            type: 'select-one',
            selectedOptions: [{ textContent: 'CFA · Customer Facilitation' }],
        }],
    ]);
    const state = confirmation();
    const form = {
        dataset: {
            confirmationPreview: JSON.stringify([{ label: 'From', value: 'Station Controller' }]),
            confirmationFields: JSON.stringify([
                { label: 'Incident date', name: 'incident_date' },
                { label: 'Type', name: 'service_type' },
            ]),
        },
        elements: { namedItem: (name) => fields.get(name) ?? null },
    };

    assert.deepEqual(state.buildSdmPreview(form, { dataset: { confirmationAction: 'Submit SDM' } }), [
        { label: 'Action', value: 'Submit SDM' },
        { label: 'From', value: 'Station Controller' },
        { label: 'Incident date', value: '2026-09-23' },
        { label: 'Type', value: 'CFA · Customer Facilitation' },
    ]);
});

test('preview can hide the action row for memo detail confirmation', () => {
    const fields = new Map([
        ['service_type', {
            value: 'cfs',
            type: 'select-one',
            selectedOptions: [{ textContent: 'CFA · Customer Facilitation' }],
        }],
        ['station_manager_employee_number', {
            value: '12345',
            type: 'text',
            dataset: { previewValue: 'Harish(12345)' },
        }],
        ['deficiencies[]', [
            {
                value: 'late_reporting',
                type: 'checkbox',
                checked: true,
                dataset: { previewValue: 'Late reporting' },
            },
            {
                value: 'public_complaint',
                type: 'checkbox',
                checked: false,
                dataset: { previewValue: 'Public complaint' },
            },
        ]],
    ]);
    const state = confirmation();
    const form = {
        dataset: {
            confirmationShowAction: 'false',
            confirmationPreview: '[]',
            confirmationFields: JSON.stringify([
                { label: 'SDM type', name: 'service_type' },
                { label: 'Line', value: 'RED · Red Line' },
                { label: 'Station', value: 'RED-01 · Central Secretariat' },
                { label: 'Deficiencies', name: 'deficiencies[]' },
                { label: 'Forward to', name: 'station_manager_employee_number' },
            ]),
        },
        elements: { namedItem: (name) => fields.get(name) ?? null },
    };

    assert.deepEqual(state.buildSdmPreview(form, { dataset: { confirmationAction: 'Submit SDM' } }), [
        { label: 'SDM type', value: 'CFA · Customer Facilitation' },
        { label: 'Line', value: 'RED · Red Line' },
        { label: 'Station', value: 'RED-01 · Central Secretariat' },
        { label: 'Deficiencies', value: 'Late reporting' },
        { label: 'Forward to', value: 'Harish(12345)' },
    ]);
});

test('preview reads urgent priority from the current checkbox state', () => {
    const urgentCheckbox = {
        value: '1',
        type: 'checkbox',
        checked: true,
        dataset: { previewValue: 'Urgent' },
    };
    const fields = new Map([
        ['is_urgent', [
            {
                value: '0',
                type: 'hidden',
                dataset: { previewIgnore: '' },
            },
            urgentCheckbox,
        ]],
    ]);
    const state = confirmation();
    const form = {
        dataset: {
            confirmationShowAction: 'false',
            confirmationPreview: '[]',
            confirmationFields: JSON.stringify([
                { label: 'Priority', name: 'is_urgent', emptyValue: 'Normal' },
            ]),
        },
        elements: { namedItem: (name) => fields.get(name) ?? null },
    };

    assert.deepEqual(state.buildSdmPreview(form, { dataset: {} }), [
        { label: 'Priority', value: 'Urgent' },
    ]);

    urgentCheckbox.checked = false;

    assert.deepEqual(state.buildSdmPreview(form, { dataset: {} }), [
        { label: 'Priority', value: 'Normal' },
    ]);
});

test('preview highlights the current staff name and preserves employee number leading zeros', () => {
    const staffName = { value: '  Updated Staff  ', type: 'text' };
    const employeeNumber = { value: '001234', type: 'text' };
    const fields = new Map([['staff_name', staffName], ['employee_number', employeeNumber]]);
    const form = {
        dataset: {
            confirmationShowAction: 'false',
            confirmationFields: JSON.stringify([
                { label: 'Staff name', name: 'staff_name', highlight: true },
                { label: 'Staff employee number', name: 'employee_number', highlight: true },
            ]),
        },
        elements: { namedItem: (name) => fields.get(name) ?? null },
    };
    const state = confirmation();

    assert.deepEqual(state.buildSdmPreview(form, { dataset: {} }), [
        { label: 'Staff name', value: 'Updated Staff', highlight: true },
        { label: 'Staff employee number', value: '001234', highlight: true },
    ]);

    staffName.value = 'Replacement Staff';
    employeeNumber.value = '000567';

    assert.deepEqual(state.buildSdmPreview(form, { dataset: {} }), [
        { label: 'Staff name', value: 'Replacement Staff', highlight: true },
        { label: 'Staff employee number', value: '000567', highlight: true },
    ]);
});
