import test from 'node:test';
import assert from 'node:assert/strict';
import { dateSortValue, sortDateRows, installTableDateSorting } from '../../resources/js/table-date-sorting.js';

test('display dates sort chronologically across months and years, with times', () => {
    const rows = ['01-12-2026 09:00', '31 Jan 2026', '02-Nov-25', '01-12-2026 08:00'];
    assert.deepEqual(sortDateRows(rows, (row) => row, 'asc'), [rows[2], rows[1], rows[3], rows[0]]);
    assert.deepEqual(sortDateRows(rows, (row) => row, 'desc'), [rows[0], rows[3], rows[1], rows[2]]);
    assert.equal(dateSortValue('31-02-2026'), null);
});

test('missing dates stay last in either direction and equal dates preserve row order', () => {
    const rows = [{ id: 1, date: '—' }, { id: 2, date: '01-12-2026' }, { id: 3, date: '01-12-2026' }, { id: 4, date: 'Draft' }];
    for (const direction of ['asc', 'desc']) {
        assert.deepEqual(sortDateRows(rows, (row) => row.date, direction).map((row) => row.id), [2, 3, 1, 4]);
    }
});

function element() {
    return {
        children: [], attributes: {}, listeners: {}, value: '',
        append(...children) { this.children.push(...children); },
        setAttribute(name, value) { this.attributes[name] = value; },
        addEventListener(name, handler) { this.listeners[name] = handler; },
    };
}

function fixture(sources) {
    const select = element();
    const asc = element();
    const desc = element();
    const controls = { querySelector: (selector) => selector === 'select' ? select : selector.includes('"asc"') ? asc : desc };
    const slot = element();
    const table = {
        querySelectorAll: () => sources, tableOutputToolbar: { querySelector: () => slot },
        dispatchEvent: () => {},
    };
    const navigations = [];
    const document = {
        createElement: () => element(), querySelectorAll: () => [table],
        querySelector: (selector) => selector === 'main' ? {} : { content: { firstElementChild: { cloneNode: () => controls } } },
        defaultView: { location: { assign: (url) => navigations.push(url) }, MutationObserver: class { observe() {} disconnect() {} } },
    };
    return { document, table, select, asc, desc, slot, controls, navigations };
}

function source(column, label, extra = {}) {
    const heading = { ...element(), cellIndex: 0 };
    return {
        dataset: { dateSort: column, sortLabel: label, sortDirection: 'none', ...extra },
        closest: () => heading, hasAttribute: (name) => name === 'data-sort-local' && !extra.sortAscUrl,
    };
}

test('toolbar dropdown offers only date columns and both arrows preserve server sort URLs', () => {
    const incident = source('incident_date', 'Incident date', { sortAscUrl: '/memos?sort=incident_date&direction=asc&per_page=25', sortDescUrl: '/memos?sort=incident_date&direction=desc&per_page=25' });
    const submitted = source('submitted_at', 'Submitted on', { sortDirection: 'descending', sortAscUrl: '/memos?sort=submitted_at&direction=asc', sortDescUrl: '/memos?sort=submitted_at&direction=desc' });
    const page = fixture([incident, submitted]);
    const cleanup = installTableDateSorting(page.document);
    assert.equal(page.slot.children[0], page.controls);
    assert.deepEqual(page.select.children.map((option) => [option.value, option.textContent]), [['incident_date', 'Incident date'], ['submitted_at', 'Submitted on']]);
    assert.equal(page.select.value, 'submitted_at');
    assert.equal(page.desc.attributes['aria-pressed'], 'true');
    page.asc.listeners.click();
    page.desc.listeners.click();
    page.select.value = 'incident_date';
    page.select.listeners.change();
    assert.deepEqual(page.navigations, [submitted.dataset.sortAscUrl, submitted.dataset.sortDescUrl, incident.dataset.sortDescUrl]);
    cleanup();
});

test('local toolbar arrows reorder all pages, preserve merged rows, and announce the direction', () => {
    const date = source('check_date', 'Date');
    const heading = date.closest();
    const body = { rows: [], append(...rows) { this.rows = this.rows.filter((row) => !rows.includes(row)).concat(rows); } };
    const row = (date, rowspan = 1) => ({
        parentElement: body, cells: [{ textContent: date, dataset: {}, colSpan: 1, rowSpan: rowspan }, { colSpan: 1, rowSpan: 1 }],
        style: {}, hidden: false, matches: () => false, hasAttribute: () => false,
    });
    const newest = row('01-12-2026', 2);
    const continuation = row('continuation');
    const oldest = row('31-01-2025');
    oldest.hidden = true;
    oldest.hasAttribute = (name) => name === 'data-pagination-hidden';
    body.rows = [newest, continuation, oldest];
    const page = fixture([date]);
    page.table.tBodies = [body];
    let sortedEvents = 0;
    page.table.dispatchEvent = () => sortedEvents++;
    installTableDateSorting(page.document);
    assert.equal(page.asc.disabled, true);
    page.select.value = 'check_date';
    page.select.listeners.change();
    assert.deepEqual(body.rows, [oldest, newest, continuation]);
    assert.equal(heading.attributes['aria-sort'], 'ascending');
    assert.equal(page.asc.attributes['aria-pressed'], 'true');
    page.asc.listeners.click();
    assert.deepEqual(body.rows, [oldest, newest, continuation]);
    page.desc.listeners.click();
    assert.deepEqual(body.rows, [newest, continuation, oldest]);
    assert.equal(heading.attributes['aria-sort'], 'descending');
    assert.equal(sortedEvents, 3);
});

test('tables without date columns do not receive sort controls', () => {
    const page = fixture([]);
    installTableDateSorting(page.document);
    assert.deepEqual(page.slot.children, []);
});

test('Alpine tables receive the selected direction in their original table scope', () => {
    const date = source('incident_date', 'Incident date');
    date.hasAttribute = (name) => ['data-sort-local', 'data-sort-rows'].includes(name);
    const events = [];
    date.dispatchEvent = (event) => events.push([event.type, event.detail.direction]);
    const page = fixture([date]);
    const other = fixture([source('submitted_at', 'Received')]);
    installTableDateSorting(page.document);
    installTableDateSorting(other.document);
    page.select.value = 'incident_date';
    page.select.listeners.change();
    page.desc.listeners.click();
    assert.deepEqual(events, [['table-sort-date', 'asc'], ['table-sort-date', 'desc']]);
    assert.equal(page.desc.attributes['aria-pressed'], 'true');
    assert.equal(other.select.value, '');
    assert.equal(other.asc.disabled, true);
});
