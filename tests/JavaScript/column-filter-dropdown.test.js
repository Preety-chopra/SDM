import test from 'node:test';
import assert from 'node:assert/strict';
import { createColumnFilterDropdown } from '../../resources/js/column-filter-dropdown.js';

function initialize(select) {
    const dropdown = createColumnFilterDropdown();
    dropdown.$el = { querySelector: () => select };
    dropdown.$refs = {};
    dropdown.init();

    return dropdown;
}

test('opening a header reveals its choices instead of another collapsed selector', () => {
    const select = {
        value: '2',
        form: { id: 'sdm-filter-form' },
        options: [{ value: '' }, { value: '1' }, { value: '2' }],
    };

    const dropdown = initialize(select);

    assert.deepEqual(dropdown.matches.map(({ value }) => value), ['', '1', '2']);
    assert.equal(select.value, '2');
    assert.equal(select.form.id, 'sdm-filter-form');
});

test('long choice lists retain every choice for scrolling and search', () => {
    const select = { options: Array.from({ length: 20 }, (_, index) => ({ label: `Station ${index}`, value: String(index) })) };
    const dropdown = initialize(select);

    assert.equal(dropdown.matches.length, 20);
    dropdown.filter('Station 19');
    assert.deepEqual(dropdown.matches.map(({ value }) => value), ['19']);
});

test('line-specific station lists count only available options', () => {
    const select = {
        options: [{ value: '' }, { value: '1' }, { value: '2' }, { value: '3', hidden: true }, { value: '4', disabled: true }],
    };

    assert.deepEqual(initialize(select).matches.map(({ value }) => value), ['', '1', '2']);
});

test('even a single all-stations option remains an expanded list', () => {
    const select = { options: [{ value: '', label: 'All stations' }] };

    assert.deepEqual(initialize(select).matches.map(({ label }) => label), ['All stations']);
});

test('date-range and recipient-search panels do not require a select', () => {
    const dropdown = initialize(null);

    assert.doesNotThrow(() => dropdown.open({ newState: 'open' }));
    assert.equal(dropdown.isOpen, true);
    dropdown.open({ newState: 'closed' });
    assert.equal(dropdown.isOpen, false);
});

test('reopening a popover restores all options and focuses its search input', () => {
    const select = { options: [{ label: 'Red' }, { label: 'Blue' }] };
    const dropdown = initialize(select);
    let focused = false;
    dropdown.$refs = { optionSearch: { value: 'red', focus: () => { focused = true; } } };
    dropdown.filter('red');

    dropdown.open({ newState: 'open' });

    assert.equal(dropdown.isOpen, true);
    assert.equal(dropdown.matches.length, 2);
    assert.equal(dropdown.$refs.optionSearch.value, '');
    assert.equal(focused, true);

    focused = false;
    dropdown.open({ newState: 'closed' });
    assert.equal(dropdown.isOpen, false);
    assert.equal(focused, false);
});

test('typing matches labels and search aliases without changing the applied selection', () => {
    const all = { value: '', label: 'All lines' };
    const red = { value: '1', label: '1', dataset: { searchLabel: 'Red Line' } };
    const blue = { value: '2', label: '2', dataset: { searchLabel: 'Blue Line' } };
    const unlisted = { value: '3', label: 'Blue Extension', disabled: true, hidden: true };
    const select = { size: 0, value: '1', options: [all, red, blue, unlisted] };
    const dropdown = initialize(select);

    dropdown.filter(' bLUE ');

    assert.deepEqual(dropdown.matches.map(({ value }) => value), ['2']);
    assert.equal(select.value, '1');

    dropdown.filter('no match');
    assert.equal(dropdown.matches.length, 0);

    dropdown.filter('');
    assert.deepEqual(dropdown.matches.map(({ value }) => value), ['', '1', '2']);
    assert.equal(unlisted.hidden, true);
});

test('choosing a result dispatches the existing filter change even for the active option', () => {
    const events = [];
    const select = {
        value: '1',
        options: [{ value: '1', label: 'Red' }],
        dispatchEvent: (event) => events.push(event),
    };
    const dropdown = initialize(select);

    dropdown.chooseFirst('Red');

    assert.equal(select.value, '1');
    assert.deepEqual(events.map(({ type, bubbles }) => ({ type, bubbles })), [{ type: 'change', bubbles: true }]);
});

test('results preserve the full deficiency statement and the applied selection', () => {
    const statement = 'Any other violation of the terms and conditions specified in the service contract, including noncompliance with operational instructions issued by the authorized representative.';
    const select = {
        value: 'contract_terms_violation',
        options: [
            { value: '', label: 'All deficiencies' },
            { value: 'contract_terms_violation', label: statement },
        ],
    };
    const dropdown = initialize(select);

    dropdown.filter('authorized representative');

    assert.deepEqual(dropdown.matches.map(({ label, value, applied }) => ({ label, value, applied })), [
        { label: statement, value: 'contract_terms_violation', applied: true },
    ]);
    assert.equal(select.value, 'contract_terms_violation');
});
