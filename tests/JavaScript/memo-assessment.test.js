import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { createMemoAssessment } from '../../resources/js/memo-assessment.js';

function assessment({ selected = ['11'], amounts = { 11: '100', 12: '250', 13: '' }, total = '100' } = {}) {
    const form = createMemoAssessment(selected);
    const watchers = {};
    form.$watch = (name, callback) => { watchers[name] = callback; };
    form.$el = {
        querySelectorAll: (selector) => selector === '[data-clause-amount]'
            ? Object.entries(amounts).map(([id, value]) => ({ dataset: { clauseAmount: id }, value })) : [],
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

test('maximum penalties show an immediate error above the limit and clear when corrected', () => {
    const { form } = assessment();
    form.clauses = { 11: { calculation_type: 'maximum', maximum: 2500 } };

    form.updateClauseAmount('11', '2501');

    assert.equal(form.clauseAmountError('11'), 'Proposed amount cannot exceed ₹2,500.');
    assert.equal(form.clauseAmounts['11'], '2501');
    assert.equal(form.clauseMaximum('11'), 2500);

    for (const value of ['2500', '2499', '0', '']) {
        form.updateClauseAmount('11', value);

        assert.equal(form.clauseAmountError('11'), '');
    }
});

test('zero maximum is enforced and uncapped or other calculation types have no maximum restriction', () => {
    const { form } = assessment();
    form.clauses = {
        11: { calculation_type: 'maximum', maximum: 0 },
        12: { calculation_type: 'maximum', maximum: null },
        13: { calculation_type: 'fixed_plus_cost', maximum: 500 },
    };

    form.updateClauseAmount('11', '1');
    form.updateClauseAmount('12', '10000');
    form.updateClauseAmount('13', '10000');

    assert.equal(form.clauseAmountError('11'), 'Proposed amount cannot exceed ₹0.');
    for (const id of ['12', '13', 'unknown']) {
        assert.equal(form.clauseMaximum(id), null);
        assert.equal(form.clauseAmountError(id), '');
    }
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

test('choosing a deficiency closes the list, adds its clause once and updates the proposal', () => {
    const { form } = assessment();
    form.deficiencyOptions = [
        { value: 'overcharging', clause_id: '12', points: 10 },
        { value: 'undervalued_tickets', clause_id: '12', points: 10 },
    ];
    form.clauses = { 12: { amount: 250 } };
    form.baseNegativePoints = 3;
    form.showAllClauses = true;

    form.addDeficiency('overcharging');
    form.addDeficiency('undervalued_tickets');

    assert.equal(form.showAllClauses, false);
    assert.deepEqual(form.selectedClauses, ['11', '12']);
    assert.equal(form.proposedTotal, 350);
    assert.equal(form.negativePoints, 10);
    assert.equal(form.additionalDeficiencies.overcharging.type, 'overcharging');
});

for (const template of ['assessment-clauses', 'additional-deficiency-details']) {
    test(`${template}: amount input updates its accessible red error before submission`, () => {
        const { form } = assessment();
        form.clauses = { 11: { calculation_type: 'maximum', maximum: 500 } };
        const source = readFileSync(new URL(`../../resources/views/sdm-memos/partials/${template}.blade.php`, import.meta.url), 'utf8');
        const input = source.match(/<input\b(?:[^">]|"[^"]*")*>/g)
            .find((element) => element.includes('x-model="clauseAmounts['));
        const error = readFileSync(new URL('../../resources/views/components/penalty-amount-error.blade.php', import.meta.url), 'utf8');
        const evaluate = (expression, value) => runInNewContext(`with (form) { ${expression.replaceAll('{{ $clause->id }}', '11').replaceAll('{{ $clauseId }}', '11')} }`, {
            form, $event: { target: { value } },
        });
        const onInput = input.match(/@input="([^"]+)"/)[1];
        const invalid = input.match(/:aria-invalid="([^"]+)"/)?.[1];
        const maximum = input.match(/:max="([^"]+)"/)?.[1];
        const visible = error.match(/x-show="([^"]+)"/)[1];
        const message = error.match(/x-text="([^"]+)"/)[1];

        evaluate(onInput, '501');

        assert.equal(evaluate(invalid), true);
        assert.equal(evaluate(maximum), 500);
        assert.ok(evaluate(visible));
        assert.equal(evaluate(message), 'Proposed amount cannot exceed ₹500.');
        assert.match(error, /text-red-600/);
        assert.match(input, /aria-describedby="[^"]+-error"/);
        assert.match(source, /<x-penalty-amount-error\b/);

        evaluate(onInput, '500');

        assert.equal(evaluate(invalid), false);
        assert.equal(evaluate(visible), '');
        assert.equal(evaluate(message), '');
    });

    test(`${template}: the last added penalty updates the total during its input event`, () => {
        const { form } = assessment();
        form.deficiencyOptions = [
            { value: 'dress_code_or_instructions', clause_id: '12', points: 0 },
            { value: 'overcharging', clause_id: '13', points: 10 },
        ];
        form.clauses = { 12: { amount: 200 }, 13: { amount: 1000 } };
        form.addDeficiency('dress_code_or_instructions');
        form.addDeficiency('overcharging');
        assert.equal(form.proposedTotal, 1300);

        const source = readFileSync(new URL(`../../resources/views/sdm-memos/partials/${template}.blade.php`, import.meta.url), 'utf8');
        const input = source.match(/<input\b(?:[^">]|"[^"]*")*>/g)
            .find((element) => element.includes('x-model="clauseAmounts['));
        const handler = input.match(/@input="([^"]+)"/)?.[1]
            ?? `${input.match(/x-model="([^"]+)"/)[1]} = $event.target.value`;
        const onInput = (value) => runInNewContext(`with (form) { ${handler.replaceAll('{{ $clause->id }}', '13')} }`, {
            form, $event: { target: { value } },
        });

        onInput('750');

        assert.equal(form.proposedTotal, 1050);
        assert.equal(form.clauseAmounts['13'], '750');

        onInput('');

        assert.equal(form.proposedTotal, 300);

        onInput('500');
        form.removeDeficiency('dress_code_or_instructions');

        assert.equal(form.proposedTotal, 600);
    });
}

test('removing an added deficiency restores points and removes only its newly added clause', () => {
    const { form } = assessment();
    form.deficiencyOptions = [{ value: 'overcharging', clause_id: '12', points: 10 }];
    form.clauses = { 12: { amount: 250 } };
    form.baseNegativePoints = 3;
    form.addDeficiency('overcharging');

    form.removeDeficiency('overcharging');

    assert.deepEqual(form.selectedClauses, ['11']);
    assert.equal(form.proposedTotal, 100);
    assert.equal(form.negativePoints, 3);
});

test('cash details recalculate points and contractual amount including hidden cash', () => {
    const { form } = assessment();
    form.deficiencyOptions = [{ value: 'cash_check', clause_id: '12', points: null }];
    form.clauses = { 12: { amount: 0, cash_amounts: [0, 100, 200, 300, 400, 500, 600, 700, 800, 900, 1200] } };
    form.addDeficiency('cash_check');
    form.additionalDeficiencies.cash_check.amount = 100;
    form.updateDeficiency('cash_check');

    assert.equal(form.proposedTotal, 1300);
    assert.equal(form.negativePoints, 5);

    form.additionalDeficiencies.cash_check.hidden_cash_amount = 1;
    form.updateDeficiency('cash_check');

    assert.equal(form.negativePoints, 10);
});

test('late reporting inputs recalculate the penalty across midnight', () => {
    const { form } = assessment();
    form.deficiencyOptions = [{ value: 'late_reporting', clause_id: '12', points: 0 }];
    form.clauses = { 12: { amount: 500, maximum: 500 } };
    form.addDeficiency('late_reporting');
    Object.assign(form.additionalDeficiencies.late_reporting, { booked_shift_from: '22:00', actual_reporting_time: '00:30' });

    form.updateDeficiency('late_reporting');

    assert.equal(form.clauseAmounts['12'], 500);
    assert.equal(form.proposedTotal, 600);
});

test('restoring an existing deficiency selects its clause without adding a duplicate record', () => {
    const { form } = assessment({ selected: [], total: '' });
    form.deficiencyOptions = [{ value: 'dress_code_or_instructions', clause_id: '11', points: 0, recorded: true }];
    form.clauses = { 11: { amount: 200 } };

    form.addDeficiency('dress_code_or_instructions');

    assert.deepEqual(form.selectedClauses, ['11']);
    assert.deepEqual(form.additionalDeficiencies, {});
    assert.equal(form.proposedTotal, 200);
});

test('shared clauses remain selected until the last added deficiency is removed', () => {
    const { form } = assessment();
    form.deficiencyOptions = [{ value: 'late_reporting', clause_id: '12', points: 0 }, { value: 'leaving_duty', clause_id: '12', points: 0 }];
    form.clauses = { 12: { amount: 500 } };
    form.addDeficiency('late_reporting');
    form.addDeficiency('leaving_duty');

    form.removeDeficiency('late_reporting');

    assert.deepEqual(form.selectedClauses, ['11', '12']);
    assert.equal(form.proposedTotal, 600);
});

test('assessment headings keep the selected deficiency labels when a clause is shared', () => {
    const { form } = assessment();
    form.deficiencyOptions = [
        { value: 'late_reporting', label: 'Late reporting', clause_id: 12 },
        { value: 'leaving_duty', label: 'Leaving duty before scheduled time or leaving without informing the on-duty SM/SC', clause_id: 12 },
    ];

    form.addDeficiency('late_reporting');

    assert.equal(form.clauseLabel('12', 'Combined contractual clause'), 'Late reporting');

    form.addDeficiency('leaving_duty');

    assert.equal(form.clauseLabel('12', 'Combined contractual clause'), 'Late reporting; Leaving duty before scheduled time or leaving without informing the on-duty SM/SC');

    form.removeDeficiency('late_reporting');

    assert.equal(form.clauseLabel('12', 'Combined contractual clause'), 'Leaving duty before scheduled time or leaving without informing the on-duty SM/SC');
});

test('assessment headings retain recorded labels and fall back for clauses without a deficiency', () => {
    const { form } = assessment();
    form.deficiencyOptions = [
        { value: 'personal_cash_at_tom', label: 'Working at TOM with personal cash', clause_id: 11, recorded: true },
        { value: 'indulgence_in_malpractices', label: 'Indulgence in malpractices', clause_id: 11 },
    ];

    assert.equal(form.clauseLabel('11', 'Combined contractual clause'), 'Working at TOM with personal cash');
    assert.equal(form.clauseLabel('99', 'Custom contractual clause'), 'Custom contractual clause');

    form.addDeficiency('indulgence_in_malpractices');

    assert.equal(form.clauseLabel('11', 'Combined contractual clause'), 'Working at TOM with personal cash; Indulgence in malpractices');
});

test('the review card heading updates to the chosen deficiency label', () => {
    const { form } = assessment();
    form.deficiencyOptions = [{ value: 'late_reporting', label: 'Late reporting', clause_id: 12 }];
    const source = readFileSync(new URL('../../resources/views/sdm-memos/partials/assessment-clauses.blade.php', import.meta.url), 'utf8');
    const expression = source.match(/<strong x-text="([^"]+)"/)[1]
        .replaceAll('{{ $clause->id }}', '12')
        .replace('@js($clause->description)', JSON.stringify('Combined contractual clause'));

    form.addDeficiency('late_reporting');

    assert.equal(runInNewContext(`with (form) { ${expression} }`, { form }), 'Late reporting');
});

test('worker-day and loss-cost inputs recalculate their selected contractual penalties', () => {
    const { form } = assessment({ selected: ['11', '12'], total: '' });
    form.clauses = {
        11: { calculation_type: 'per_day_per_worker', base_amount: 1000, inputs: { workers: 2 } },
        12: { calculation_type: 'fixed_plus_cost', base_amount: 5000 },
    };

    form.updateCalculation('11', 'days', 3);
    form.updateCalculation('12', 'additional_cost', 1500);

    assert.equal(form.clauseAmounts['11'], 6000);
    assert.equal(form.clauseAmounts['12'], 6500);
    assert.equal(form.proposedTotal, 12500);
});

test('Done refreshes added penalties and points and finishes editing without submitting', () => {
    const { form } = assessment();
    form.deficiencyOptions = [
        { value: 'overcharging', clause_id: '12', points: 10 },
        { value: 'late_reporting', clause_id: '13', points: 0 },
    ];
    form.clauses = { 12: { amount: 1000 }, 13: { amount: 500, maximum: 500 } };
    form.addDeficiency('overcharging');
    form.addDeficiency('late_reporting');
    form.clauseAmounts['12'] = '750';
    Object.assign(form.additionalDeficiencies.late_reporting, { booked_shift_from: '09:00', actual_reporting_time: '09:20' });
    form.proposedTotal = '100';
    form.negativePoints = 0;

    form.completeDeficiencies();

    assert.equal(form.proposedTotal, 950);
    assert.equal(form.negativePoints, 10);
    assert.equal(form.editingDeficiencies, false);
    assert.equal(form.additionalDeficiencies.overcharging.type, 'overcharging');

    form.removeDeficiency('late_reporting');
    form.addDeficiency('late_reporting');

    assert.equal(form.editingDeficiencies, true);
});

test('Done keeps the added details open and reports invalid inputs', () => {
    const { form } = assessment();
    let reported = false;
    form.$el.querySelectorAll = () => [{ reportValidity: () => { reported = true; return false; } }];

    form.completeDeficiencies();

    assert.equal(reported, true);
    assert.equal(form.editingDeficiencies, true);
});

test('Done clears a previous cash mismatch penalty when only hidden cash remains', () => {
    const { form } = assessment();
    form.deficiencyOptions = [{ value: 'cash_check', clause_id: '12', points: null }];
    form.clauses = { 12: { amount: 0 } };
    form.addDeficiency('cash_check');
    Object.assign(form.additionalDeficiencies.cash_check, { amount: 100, hidden_cash_amount: 1 });
    form.updateDeficiency('cash_check');
    form.additionalDeficiencies.cash_check.amount = '';

    form.completeDeficiencies();

    assert.equal(form.proposedTotal, 100);
    assert.equal(form.negativePoints, 10);
});
