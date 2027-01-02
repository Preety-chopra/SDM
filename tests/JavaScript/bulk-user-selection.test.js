import test from 'node:test';
import assert from 'node:assert/strict';
import { createBulkUserSelection } from '../../resources/js/bulk-user-selection.js';

test('select page toggles enabled users and preserves other page selections', () => {
    const selection = createBulkUserSelection();
    selection.pageIds = ['1', '2', '3'];
    selection.enabledIds = ['1', '3'];
    selection.selected = ['9'];

    selection.togglePage(true);
    assert.deepEqual(selection.selected, ['9', '1', '3']);
    assert.equal(selection.allPageSelected, true);
    assert.equal(selection.offPageIds().length, 1);

    selection.togglePage(false);
    assert.deepEqual(selection.selected, ['9']);
    assert.equal(selection.allPageSelected, false);
});

test('restoring selections across pages drops accounts that have been disabled', () => {
    const saved = new Map([['users:all', '["1","2","9"]']]);
    const selection = createBulkUserSelection();
    selection.$el = {
        dataset: {
            pageIds: '["1","2","3"]',
            enabledIds: '["1","3"]',
            selectionKey: 'users:all',
        },
        ownerDocument: { defaultView: { sessionStorage: {
            getItem: key => saved.get(key),
            setItem: (key, value) => saved.set(key, value),
            removeItem: key => saved.delete(key),
        } } },
    };
    selection.$watch = () => {};

    selection.init();

    assert.deepEqual(selection.selected, ['1', '9']);
    assert.deepEqual(selection.offPageIds(), ['9']);
    selection.clearSelection();
    assert.deepEqual(selection.selected, []);
    assert.equal(saved.has('users:all'), false);
});
