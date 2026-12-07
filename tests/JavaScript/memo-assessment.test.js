import test from 'node:test';
import assert from 'node:assert/strict';
import { createMemoAssessment } from '../../resources/js/memo-assessment.js';

function assessment({ selected = ['11'], amounts = { 11: '100', 12: '250', 13: '' }, total = '100' } = {}) {
    const form = createMemoAssessment(selected);
    const watchers = {};
    form.$watch = (name, callback) => { watchers[name] = callback; };
    form.$el = {
        querySelectorAll: () => Object.entries(amounts).map(([id, value]) => ({ dataset: { clauseAmount: id }, value })),
        querySelector: () => total === null ? null : { value: total },
    };
    form.init();

    return { form, watchers };
}

test('adding a discrepancy includes its proposed amount in the total', () => {
    const { form, watchers } = assessment();

    form.selectedClauses.push('12');
    watchers.selectedClauses();

    assert.equal(form.proposedTotal, 350);
});

test('removing a discrepancy excludes its amount and reselecting restores it', () => {
    const { form, watchers } = assessment({ selected: ['11', '12'], total: '350' });

    form.selectedClauses = ['12'];
    watchers.selectedClauses();

    assert.equal(form.proposedTotal, 250);

    form.selectedClauses.push('11');
    watchers.selectedClauses();

    assert.equal(form.proposedTotal, 350);
});

test('editing a selected amount updates the total without including unselected amounts', () => {
    const { form, watchers } = assessment();

    form.clauseAmounts['11'] = '175';
    watchers.clauseAmounts();

    assert.equal(form.proposedTotal, 175);
});

test('blank selected amounts contribute zero and removing all discrepancies clears the total', () => {
    const { form, watchers } = assessment();

    form.selectedClauses.push('13');
    watchers.selectedClauses();

    assert.equal(form.proposedTotal, 100);

    form.selectedClauses = [];
    watchers.selectedClauses();

    assert.equal(form.proposedTotal, 0);
});

test('saved and validation-restored overrides survive initialization until a discrepancy changes', () => {
    const { form, watchers } = assessment({ selected: ['11', '12'], total: '300' });

    assert.equal(form.proposedTotal, '300');
    assert.deepEqual(form.selectedClauses, ['11', '12']);

    form.proposedTotal = '325';

    assert.equal(form.proposedTotal, '325');

    form.clauseAmounts['12'] = '200';
    watchers.clauseAmounts();

    assert.equal(form.proposedTotal, 300);
});

test('a missing initial total is calculated from restored selected amounts', () => {
    const { form } = assessment({ selected: ['11', '12'], total: '' });

    assert.equal(form.proposedTotal, 350);
});

test('line review works without a total input', () => {
    const { form, watchers } = assessment({ total: null });

    form.selectedClauses.push('12');
    watchers.selectedClauses();

    assert.equal(form.proposedTotal, 350);
});
