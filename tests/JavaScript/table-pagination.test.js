import assert from 'node:assert/strict';
import test from 'node:test';
import { createInvalidFieldHandler, createTablePagination, pageSize, tableRowGroups } from '../../resources/js/table-pagination.js';

test('table page sizes default to ten and reject unsupported sizes', () => {
    for (const value of [undefined, '', 0, -1, 1000000, 'bad', '25x']) assert.equal(pageSize(value), 10);
    for (const value of [10, 25, 50, 100]) assert.equal(pageSize(String(value)), value);
});

test('local tables show ten rows and allow navigation and page size changes', () => {
    const table = createTablePagination(26);
    assert.deepEqual(table.range, { start: 0, end: 10 });
    table.goTo(2);
    assert.deepEqual(table.range, { start: 10, end: 20 });
    table.resize(25);
    assert.deepEqual(table.range, { start: 0, end: 25 });
    table.goTo(2);
    assert.deepEqual(table.range, { start: 25, end: 26 });
    table.update(3);
    assert.deepEqual(table.range, { start: 0, end: 3 });
});

test('empty tables and out of range navigation stay on a valid page', () => {
    const table = createTablePagination(0);
    table.goTo(99);
    assert.equal(table.page, 1);
    assert.deepEqual(table.range, { start: 0, end: 0 });
});

function row(cells = [{ colSpan: 1, rowSpan: 1 }], options = {}) {
    return {
        cells, style: {}, hidden: false,
        matches: () => false,
        hasAttribute: () => false,
        ...options,
    };
}

test('merged rows stay on one page and full-width messages do not count as records', () => {
    const first = row([{ colSpan: 1, rowSpan: 2 }, { colSpan: 1, rowSpan: 1 }]);
    const continuation = row();
    const last = row();
    const empty = row([{ colSpan: 3, rowSpan: 1 }]);

    assert.deepEqual(tableRowGroups({ tBodies: [{ rows: [first, continuation, last, empty] }] }), [[first, continuation], [last]]);
});

test('pagination retains its own hidden rows and excludes rows hidden by a filter', () => {
    const paginated = row(undefined, { hidden: true, hasAttribute: (name) => name === 'data-pagination-hidden' });
    const filtered = row(undefined, { style: { display: 'none' } });
    const hidden = row(undefined, { hidden: true });
    const visible = row();

    assert.deepEqual(tableRowGroups({ tBodies: [{ rows: [paginated, filtered, hidden, visible] }] }), [[paginated], [visible]]);
});

test('separate tables keep independent page sizes and positions', () => {
    const first = createTablePagination(26);
    const second = createTablePagination(26);
    first.resize(25);
    first.goTo(2);

    assert.deepEqual(second.range, { start: 0, end: 10 });
    assert.deepEqual(first.range, { start: 25, end: 26 });
});

test('validation reveals the first invalid page and allows a later validation attempt', async () => {
    const rows = Array.from({ length: 26 }, (_, index) => row(undefined, { contains: (target) => target === index }));
    const table = { tBodies: [{ rows }] };
    const state = createTablePagination(26);
    let rendered = 0;
    const invalid = createInvalidFieldHandler(table, state, () => { rendered++; });

    invalid({ target: 10 });
    // Browsers run microtasks between invalid events during the same validation.
    await Promise.resolve();
    invalid({ target: 20 });
    assert.equal(state.page, 2);
    assert.equal(rendered, 1);

    await new Promise((resolve) => setTimeout(resolve, 0));
    invalid({ target: 20 });
    assert.equal(state.page, 3);
    assert.equal(rendered, 2);
});
