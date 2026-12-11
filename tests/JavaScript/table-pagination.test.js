import assert from 'node:assert/strict';
import test from 'node:test';
import { PAGE_SIZES, createInvalidFieldHandler, createTablePagination, installTablePagination, pageSize, tableRowGroups } from '../../resources/js/table-pagination.js';

test('table page sizes default to ten and reject unsupported sizes', () => {
    for (const value of [undefined, '', 0, -1, 5, 11, 35, 50, 100, 1000000, 'bad', '25x']) assert.equal(pageSize(value), 10);
    for (const value of [10, 15, 20, 25, 30]) assert.equal(pageSize(String(value)), value);
    assert.deepEqual(PAGE_SIZES, [10, 15, 20, 25, 30]);
});

test('every allowed size resets the page and paginates through the remaining rows', () => {
    for (const [size, pages, lastStart] of [[10, 7, 60], [15, 5, 60], [20, 4, 60], [25, 3, 50], [30, 3, 60]]) {
        const table = createTablePagination(61);
        table.goTo(2);
        table.resize(size);
        assert.equal(table.page, 1);
        assert.deepEqual(table.range, { start: 0, end: size });
        assert.equal(table.pages, pages);
        table.goTo(pages);
        assert.deepEqual(table.range, { start: lastStart, end: 61 });
    }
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

test('excluded users keep fixed local pagination and navigation without either page-size selector', () => {
    function element(tagName) {
        return {
            tagName, children: [], dataset: {}, classList: new Set(), listeners: {},
            append(...children) { this.children.push(...children); },
            setAttribute() {},
            addEventListener(name, listener) { this.listeners[name] = listener; },
            querySelector(tag) { return this.children.find((child) => child.tagName === tag); },
            cloneNode() {
                const copy = element(this.tagName);
                copy.children = this.children.map((child) => typeof child === 'string' ? child : child.cloneNode());
                return copy;
            },
        };
    }
    const rows = Array.from({ length: 11 }, () => {
        const attributes = new Set();
        return row(undefined, {
            hasAttribute: (name) => attributes.has(name),
            toggleAttribute: (name, enabled) => enabled ? attributes.add(name) : attributes.delete(name),
        });
    });
    let group;
    const main = { tagName: 'MAIN' };
    const table = {
        ...element('table'), parentElement: main, tBodies: [{ rows }], hasAttribute: () => false,
        closest: (selector) => selector === '[data-table-page-size-disabled]' ? main : null,
        before: (wrapper) => { group = wrapper; },
    };
    const document = { createElement: element, querySelectorAll: () => [table], querySelector: () => main };
    const previousObserver = globalThis.MutationObserver;
    globalThis.MutationObserver = class { observe() {} disconnect() {} };
    try {
        const cleanup = installTablePagination(document);
        const controls = group.children[1];
        assert.equal(table.tablePageSizeControl, undefined);
        assert.deepEqual(controls.children.map((child) => child.tagName), ['span', 'button', 'button']);
        assert.equal(rows.filter((item) => !item.hidden).length, 10);

        controls.children[2].listeners.click();

        assert.equal(rows.filter((item) => !item.hidden).length, 1);
        assert.equal(rows[10].hidden, false);
        assert.equal(controls.children[0].textContent, 'Showing 11–11 of 11');
        table.listeners['table-sorted']();
        assert.equal(rows.filter((item) => !item.hidden).length, 10);
        assert.equal(rows[0].hidden, false);
        assert.equal(controls.children[0].textContent, 'Showing 1–10 of 11');
        cleanup();
    } finally {
        globalThis.MutationObserver = previousObserver;
    }
});

test('tables in excluded sections keep every row visible and receive no pagination controls', () => {
    const section = {};
    const rows = Array.from({ length: 11 }, () => row());
    const table = {
        tBodies: [{ rows }], hasAttribute: () => false,
        closest: (selector) => selector.includes('[data-table-pagination-ignore]') ? section : null,
    };
    const document = {
        querySelectorAll: () => [table], querySelector: () => ({}),
        createElement: () => assert.fail('Excluded tables must not receive pagination controls'),
    };
    const previousObserver = globalThis.MutationObserver;
    globalThis.MutationObserver = class { observe() {} disconnect() {} };
    try {
        const cleanup = installTablePagination(document);
        assert.equal(rows.filter((item) => !item.hidden).length, 11);
        assert.equal(table.tablePageSizeControl, undefined);
        cleanup();
    } finally {
        globalThis.MutationObserver = previousObserver;
    }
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
