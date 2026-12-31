import test from 'node:test';
import assert from 'node:assert/strict';
import { createCmcMemoSelection } from '../../resources/js/cmc-memo-selection.js';
import { createBulkMemoSelection } from '../../resources/js/bulk-memo-selection.js';

const storage = () => {
    const values = new Map();
    return { getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value), removeItem: (key) => values.delete(key) };
};
const initialize = (factory, data, sessionStorage) => {
    const state = factory();
    const watchers = {};
    state.$el = { dataset: data, ownerDocument: { defaultView: { sessionStorage } } };
    state.$watch = (name, callback) => { watchers[name] = callback; };
    state.init();
    return { state, save: () => watchers.selected(state.selected) };
};

for (const action of ['verify', 'handover']) {
    test(`${action} selections persist across pages and can exceed thirty SDMs`, () => {
        const session = storage();
        const firstPage = Object.fromEntries(Array.from({ length: 30 }, (_, i) => [String(i + 1), [action]]));
        const key = `user-1:pending:${action}`;
        const first = initialize(createCmcMemoSelection, { actions: JSON.stringify(firstPage), initialAction: action, selectionKey: key }, session);
        first.state.togglePage(true);
        first.save();

        const next = initialize(createCmcMemoSelection, { actions: '{"31":["'+action+'"]}', initialAction: action, selectionKey: key }, session);
        next.state.togglePage(true);
        next.save();

        assert.equal(next.state.selected.length, 31);
        assert.equal(next.state.offPageSelected.length, 30);
        assert.equal(next.state.allPageSelected, true);
        next.state.togglePage(false);
        assert.equal(next.state.selected.length, 30);
        next.state.clearSelection();
        assert.deepEqual(next.state.selected, []);
        assert.equal(session.getItem(key), null);
    });
}

test('bulk forwarding preserves off-page selections and isolates users and filter scopes', () => {
    const session = storage();
    const key = 'user-1:line-filter-1';
    const first = initialize(createBulkMemoSelection, { destinations: '{"1":"am_cmc_to_scrutiny"}', selectionKey: key }, session);
    first.state.togglePage(true);
    first.save();
    const next = initialize(createBulkMemoSelection, { destinations: '{"2":"am_cmc_to_scrutiny"}', selectionKey: key }, session);
    assert.deepEqual(next.state.selected, ['1']);
    assert.deepEqual(next.state.offPageSelected, ['1']);
    for (const selectionKey of ['user-2:line-filter-1', 'user-1:line-filter-2']) {
        const other = initialize(createBulkMemoSelection, { destinations: '{"2":"am_cmc_to_scrutiny"}', selectionKey }, session);
        assert.deepEqual(other.state.selected, []);
    }
});

test('current-page ineligible SDMs are removed and validation restores the submitted selection', () => {
    const session = storage();
    session.setItem('queue', '["1","2","3"]');
    const { state } = initialize(createCmcMemoSelection, { actions: '{"1":["verify"],"2":[]}',
        initialAction: 'verify', selectionKey: 'queue', selected: '["1","4"]', selectionRestored: 'true' }, session);
    assert.deepEqual(state.selected, ['1', '4']);
    const empty = initialize(createCmcMemoSelection, { actions: '{"1":["verify"]}',
        initialAction: 'verify', selectionKey: 'queue', selected: '[]', selectionRestored: 'true' }, session);
    assert.deepEqual(empty.state.selected, []);
    assert.equal(session.getItem('queue'), null);
    session.setItem('queue', '["1","2","3"]');
    const stored = initialize(createCmcMemoSelection, { actions: '{"1":["verify"],"2":[]}', initialAction: 'verify', selectionKey: 'queue' }, session);
    assert.deepEqual(stored.state.selected, ['1', '3']);
    assert.deepEqual(JSON.parse(session.getItem('queue')), ['1', '3']);
});

test('clearing saved selections for submission preserves the posted IDs and tolerates unavailable storage', () => {
    const session = storage();
    const current = initialize(createCmcMemoSelection, { actions: '{"1":["verify"]}', initialAction: 'verify', selectionKey: 'queue' }, session);
    current.state.togglePage(true);
    current.save();
    current.state.clearStoredSelection();
    assert.deepEqual(current.state.selected, ['1']);
    assert.equal(session.getItem('queue'), null);

    const unavailable = { getItem() { throw new Error('Storage unavailable'); }, setItem() { throw new Error('Storage unavailable'); }, removeItem() { throw new Error('Storage unavailable'); } };
    const fallback = initialize(createCmcMemoSelection, { actions: '{"1":["verify"]}', initialAction: 'verify', selectionKey: 'queue' }, unavailable);
    fallback.state.togglePage(true);
    assert.doesNotThrow(() => fallback.save());
    assert.doesNotThrow(() => fallback.state.clearStoredSelection());
});
