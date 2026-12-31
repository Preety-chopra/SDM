import test from 'node:test';
import assert from 'node:assert/strict';

import { validateSdmAction, installSdmActionValidation } from '../../resources/js/sdm-action-validation.js';

const control = (overrides = {}) => ({
    type: 'text', name: 'remarks', value: '', required: false, disabled: false,
    dataset: {}, validationMessage: '',
    setCustomValidity(message) { this.validationMessage = message; },
    matches() { return this.disabled; },
    closest() { return null; },
    ...overrides,
});

const form = (fields = [], overrides = {}) => ({
    dataset: {},
    elements: fields,
    querySelectorAll: () => fields.filter((field) => field.dataset.requiredActions !== undefined),
    querySelector: () => null,
    reportValidity: () => fields.every((field) => field.disabled || (!field.validationMessage
        && (!field.required || (field.type === 'checkbox' ? field.checked : String(field.value).trim())))),
    ...overrides,
});

for (const action of ['forward', 'request_cancellation']) {
    test(`SM ${action} rejects a missing or whitespace-only AM/Line employee number`, () => {
        const recipient = control({ name: 'forward_to_employee_number', required: true, value: '  ' });

        assert.equal(validateSdmAction(form([recipient]), action), false);

        recipient.value = '00123';
        assert.equal(validateSdmAction(form([recipient]), action), true);
    });
}

test('recipient must match an eligible employee and leading zeros remain intact', () => {
    const recipient = control({ value: '123', closest: () => ({ dataset: {
        candidates: JSON.stringify([{ employee_number: '00123', name: 'AM Line' }]),
    } }) });

    assert.equal(validateSdmAction(form([recipient]), 'forward'), false);
    assert.match(recipient.validationMessage, /eligible active employee/);

    recipient.value = '00123';
    assert.equal(validateSdmAction(form([recipient]), 'forward'), true);
    assert.equal(recipient.value, '00123');
});

for (const action of ['return', 'return_to_line', 'return_to_cmc_sm', 'return_to_cmc_manager', 'cancel', 'cancel_after_counselling']) {
    test(`${action} requires nonblank remarks before proceeding`, () => {
        const remarks = control({ value: ' \n ', dataset: { requiredActions: 'return return_to_line return_to_cmc_sm return_to_cmc_manager cancel cancel_after_counselling' } });

        assert.equal(validateSdmAction(form([remarks]), action), false);
        remarks.value = 'Correction required';
        assert.equal(validateSdmAction(form([remarks]), action), true);
    });
}

test('switching from cancellation to forwarding makes remarks optional again', () => {
    const remarks = control({ dataset: { requiredActions: 'cancel' } });
    const actionForm = form([remarks]);

    assert.equal(validateSdmAction(actionForm, 'cancel'), false);
    assert.equal(validateSdmAction(actionForm, 'forward'), true);
    assert.equal(remarks.required, false);
});

test('CMC assignment requires a staff member while direct verification does not', () => {
    const staff = control({ name: 'cmc_staff_id', type: 'select-one', dataset: { requiredActions: 'assign' } });
    const actionForm = form([staff]);

    assert.equal(validateSdmAction(actionForm, 'assign'), false);
    assert.equal(validateSdmAction(actionForm, 'verify'), true);
});

test('DGM acknowledgement is required for approval and optional for return or cancellation', () => {
    const acknowledgement = control({ name: 'cap_acknowledged', type: 'checkbox', checked: false, dataset: { requiredActions: 'approve' } });
    const actionForm = form([acknowledgement]);

    assert.equal(validateSdmAction(actionForm, 'approve'), false);
    assert.equal(validateSdmAction(actionForm, 'cancel'), true);
    assert.equal(validateSdmAction(actionForm, 'return'), true);
    acknowledgement.checked = true;
    assert.equal(validateSdmAction(actionForm, 'approve'), true);
});

test('assessment forwarding requires a selected contractual clause', () => {
    const messages = [];
    const actionForm = form([], {
        dataset: { sdmRequiresAssessment: 'true' },
        dispatchEvent: (event) => messages.push(event.detail.messages),
    });

    assert.equal(validateSdmAction(actionForm, 'forward'), false);
    assert.deepEqual(messages, [['Select at least one contractual clause before forwarding.']]);
    assert.equal(validateSdmAction(actionForm, 'cancel'), true);
    actionForm.querySelector = () => control({ type: 'hidden', name: 'items[0][contract_penalty_clause_id]', value: '1' });
    assert.equal(validateSdmAction(actionForm, 'forward'), true);
});

test('upload validation rejects unsupported files, excess size and excess count', () => {
    const file = control({ type: 'file', name: 'evidence[]', accept: '.pdf,.jpg',
        dataset: { maxFileSize: '10485760', maxFiles: '2' }, files: [{ name: 'script.exe', size: 50 }] });
    const actionForm = form([file]);

    assert.equal(validateSdmAction(actionForm, 'forward'), false);
    assert.match(file.validationMessage, /file type/);
    file.files = [{ name: 'scan.PDF', size: 10485761 }];
    assert.equal(validateSdmAction(actionForm, 'forward'), false);
    assert.match(file.validationMessage, /10 MB/);
    file.files = Array.from({ length: 3 }, () => ({ name: 'scan.pdf', size: 50 }));
    assert.equal(validateSdmAction(actionForm, 'forward'), false);
    assert.match(file.validationMessage, /2 files/);
    file.files = [{ name: 'scan.PDF', size: 10485760 }];
    assert.equal(validateSdmAction(actionForm, 'forward'), true);
});

test('disabled fields and unrelated existing calculation errors are preserved', () => {
    const disabled = control({ required: true, disabled: true });
    const amount = control({ type: 'number', validationMessage: 'Contractual maximum exceeded.' });

    assert.equal(validateSdmAction(form([disabled, amount]), 'forward'), false);
    assert.equal(amount.validationMessage, 'Contractual maximum exceeded.');
});

test('bulk actions and memo submissions require at least one selected SDM or deficiency', () => {
    for (const [attribute, name, message] of [
        ['sdmRequiresSelection', 'memo_ids[]', 'Select at least one SDM before continuing.'],
        ['sdmRequiresDeficiencies', 'deficiencies[]', 'Select at least one deficiency before continuing.'],
    ]) {
        const messages = [];
        const actionForm = form([], { dataset: { [attribute]: 'true' },
            dispatchEvent: (event) => messages.push(event.detail.messages),
        });

        assert.equal(validateSdmAction(actionForm, 'forward'), false);
        assert.deepEqual(messages, [[message]]);
        actionForm.elements.push(control({ type: 'checkbox', name, checked: true }));
        assert.equal(validateSdmAction(actionForm, 'forward'), true);
    }
});

test('bulk actions accept selections submitted from another table page', () => {
    const actionForm = form([control({ type: 'hidden', name: 'memo_ids[]', value: '31' })], {
        dataset: { sdmRequiresSelection: 'true' }, dispatchEvent() {},
    });
    assert.equal(validateSdmAction(actionForm, 'verify'), true);
});

test('late reporting validates ordinary and overnight shift boundaries', () => {
    const start = control({ type: 'time', value: '09:00' });
    const end = control({ type: 'time', value: '18:00' });
    const actual = control({ type: 'time', value: '08:00',
        dataset: { shiftStart: 'start', shiftEnd: 'end' },
    });
    const fields = [start, end, actual];
    fields.namedItem = (name) => ({ start, end })[name];
    const actionForm = form(fields);

    assert.equal(validateSdmAction(actionForm, 'forward'), false);
    assert.match(actual.validationMessage, /between the shift start and end/);
    actual.value = '09:00';
    assert.equal(validateSdmAction(actionForm, 'forward'), true);
    start.value = '22:00';
    end.value = '07:00';
    actual.value = '01:00';
    assert.equal(validateSdmAction(actionForm, 'forward'), true);
    actual.value = '12:00';
    assert.equal(validateSdmAction(actionForm, 'forward'), false);
});

test('paired cash-check date and time fields require the matching value', () => {
    const date = control({ type: 'date', value: '2026-12-28', name: 'date' });
    const time = control({ type: 'time', name: 'time', dataset: { requiredWith: 'date' } });
    const fields = [date, time];
    fields.namedItem = (name) => ({ date, time })[name];

    assert.equal(validateSdmAction(form(fields), 'forward'), false);
    time.value = '10:30';
    assert.equal(validateSdmAction(form(fields), 'forward'), true);
    date.value = '';
    time.value = '';
    assert.equal(validateSdmAction(form(fields), 'forward'), true);
});

test('integer fields reject decimals and exponent notation even when their numeric value is whole', () => {
    const amount = control({ type: 'number', dataset: { integer: 'true' } });
    const actionForm = form([amount]);

    for (const value of ['1.0', '1e2', '01']) {
        amount.value = value;
        assert.equal(validateSdmAction(actionForm, 'forward'), false, value);
    }
    for (const value of ['', '0', '100', '+100']) {
        amount.value = value;
        assert.equal(validateSdmAction(actionForm, 'forward'), true, value);
    }
});

for (const count of [16, 31, 100]) {
    test(`bulk actions accept all ${count} selected SDMs without a client-side batch cap`, () => {
        const fields = Array.from({ length: count }, (_, index) => control({
            type: 'checkbox', name: 'memo_ids[]', value: String(index + 1), checked: true,
        }));
        const messages = [];
        const actionForm = form(fields, {
            dataset: { sdmRequiresSelection: 'true' },
            dispatchEvent: (event) => messages.push(...event.detail.messages),
        });

        assert.equal(validateSdmAction(actionForm), true);
        assert.deepEqual(messages, []);
    });
}

test('empty optional assessment values do not retain a required-only calculation error after switching actions', () => {
    const total = control({ type: 'number', value: '', required: true,
        validationMessage: 'Total proposed amount is required.',
        dataset: { requiredActions: 'forward' },
    });

    assert.equal(validateSdmAction(form([total]), 'cancel'), true);
    assert.equal(total.required, false);
});

test('invalid derived assessment totals are rejected even though hidden inputs do not participate in native validation', () => {
    const points = control({ type: 'hidden', name: 'negative_points', value: '-1', willValidate: false,
        dataset: { integer: 'true', min: '0' },
    });
    const messages = [];
    const actionForm = form([points], {
        reportValidity: () => true, dispatchEvent: (event) => messages.push(...event.detail.messages),
    });

    assert.equal(validateSdmAction(actionForm, 'forward'), false);
    assert.equal(messages.length, 1);
    points.value = '0';
    assert.equal(validateSdmAction(actionForm, 'forward'), true);
});

test('draft validation permits incomplete submission fields and restores their requirements for a later submission', () => {
    const staff = control({ name: 'staff_name', required: true });
    const actionForm = form([staff], { dataset: { sdmDraftOptionalFields: '["staff_name"]' } });

    assert.equal(validateSdmAction(actionForm, '', { allowIncomplete: true }), true);
    assert.equal(staff.required, true);
    assert.equal(validateSdmAction(actionForm, 'submit'), false);
});

test('draft saves reject invalid provided values instead of skipping all validation', () => {
    const handlers = {};
    const field = control({ name: 'incident_time', validationMessage: 'Invalid time' });
    const actionForm = form([field], { tagName: 'FORM', method: 'post', action: 'http://localhost/sdm-memos' });
    installSdmActionValidation({ baseURI: 'http://localhost/', querySelectorAll: () => [actionForm],
        addEventListener: (name, handler) => { handlers[name] = handler; },
    });
    const event = { target: actionForm, submitter: { formNoValidate: true },
        preventDefault() { this.prevented = true; }, stopImmediatePropagation() {},
    };

    handlers.submit(event);

    assert.equal(event.prevented, true);
});

test('delegated validation blocks invalid SDM submissions before confirmation and preserves draft saves', () => {
    const handlers = {};
    const actionForm = form([control({ required: true })], {
        tagName: 'FORM', method: 'post', action: 'http://localhost/sdm-memos/1/workflow',
        dataset: { sdmDraftOptionalFields: '["remarks"]' },
    });
    const root = {
        baseURI: 'http://localhost/',
        querySelectorAll: () => [actionForm],
        addEventListener: (name, handler) => { handlers[name] = handler; },
    };
    installSdmActionValidation(root);
    const event = { target: actionForm, submitter: { value: 'cancel' },
        preventDefault() { this.prevented = true; },
        stopImmediatePropagation() { this.stopped = true; },
    };

    handlers.submit(event);

    assert.equal(event.prevented, true);
    assert.equal(event.stopped, true);
    assert.equal(actionForm.noValidate, true);

    const draft = { ...event, prevented: false, stopped: false, submitter: { formNoValidate: true } };
    handlers.submit(draft);
    assert.equal(draft.prevented, false);
});

test('revert and bulk forms remain validated when a named action control shadows the form action property', () => {
    const handlers = {};
    const actionForm = form([control({ required: true, value: '   ' })], {
        tagName: 'FORM', method: 'post', action: { name: 'action', value: 'return' },
        getAttribute: (name) => name === 'action' ? '/sdm-memos/1/workflow' : null,
    });
    installSdmActionValidation({
        baseURI: 'http://localhost/', querySelectorAll: () => [actionForm],
        addEventListener: (name, handler) => { handlers[name] = handler; },
    });
    const event = { target: actionForm, submitter: { name: 'action', value: 'return' },
        preventDefault() { this.prevented = true; }, stopImmediatePropagation() {},
    };

    handlers.submit(event);

    assert.equal(actionForm.noValidate, true);
    assert.equal(event.prevented, true);
});
