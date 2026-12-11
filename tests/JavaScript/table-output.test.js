import test from 'node:test';
import assert from 'node:assert/strict';
import * as tableOutput from '../../resources/js/table-output.js';
import { expandTableRows, projectTable, createTableOutput, tableCellText, readTableOutput, tableOutputHost } from '../../resources/js/table-output.js';

const cell = (value, colSpan = 1, rowSpan = 1) => ({ dataset: { exportValue: value }, colSpan, rowSpan, hasAttribute: () => false });
const row = (...cells) => ({ cells, hasAttribute: () => false });

function pageSizeToolbar() {
    const controls = [];
    return { controls, querySelector: () => ({ append: (control) => controls.push(control) }) };
}

test('server tables put a working page-size form in the output toolbar', () => {
    const toolbar = pageSizeToolbar();
    const form = { method: 'GET', selectedSize: 20 };
    const template = { content: { firstElementChild: { cloneNode: () => ({ ...form }) } } };
    const table = { closest: () => null, hasAttribute: () => true };

    tableOutput.attachTablePageSize(toolbar, table, template);

    assert.deepEqual(toolbar.controls, [form]);
    assert.notEqual(toolbar.controls[0], form);
});

test('local tables put their own page-size control in the output toolbar', () => {
    const toolbar = pageSizeToolbar();
    const control = { selectedSize: 10 };
    const table = { closest: () => null, hasAttribute: () => false, tablePageSizeControl: control };

    tableOutput.attachTablePageSize(toolbar, table);

    assert.equal(toolbar.controls[0], control);
});

test('tables can hide the top page-size selector while retaining their pagination control', () => {
    const toolbar = pageSizeToolbar();
    const control = { selectedSize: 10 };
    const table = {
        closest: (selector) => selector.includes('[data-table-page-size-top-disabled]') ? {} : null,
        hasAttribute: () => false,
        tablePageSizeControl: control,
    };

    tableOutput.attachTablePageSize(toolbar, table);

    assert.deepEqual(toolbar.controls, []);
    assert.equal(table.tablePageSizeControl, control);
});

test('tables excluded from pagination do not get a toolbar page-size control', () => {
    const toolbar = pageSizeToolbar();
    const table = { closest: () => ({}), hasAttribute: () => true };

    tableOutput.attachTablePageSize(toolbar, table);

    assert.deepEqual(toolbar.controls, []);
});

test('users excluded from page-size selection do not get a toolbar selector', () => {
    const toolbar = pageSizeToolbar();
    const table = {
        closest: (selector) => selector.includes('[data-table-page-size-disabled]') ? {} : null,
        hasAttribute: () => true,
    };
    const template = { content: { firstElementChild: { cloneNode: () => ({ method: 'GET' }) } } };

    tableOutput.attachTablePageSize(toolbar, table, template);

    assert.deepEqual(toolbar.controls, []);
});

function element(tagName, children = [], extra = {}) {
    return {
        nodeType: 1, tagName, childNodes: children, dataset: {},
        getAttribute: () => null, matches: () => false, ...extra,
    };
}
const text = (textContent) => ({ nodeType: 3, textContent });

function container(classes, children = [], tagName = 'DIV') {
    const node = {
        tagName, children, classList: new Set(classes.split(' ')),
        querySelectorAll: () => children.flatMap((child) => child.tagName === 'TABLE' ? [child] : child.querySelectorAll('table')),
        matches(selector) { return selector.split(',').some((value) => this.classList.has(value.trim().slice(1))); },
        closest(selector) { return this.matches(selector) ? this : this.parentElement?.closest(selector) ?? null; },
    };
    children.forEach((child) => { child.parentElement = node; });
    return node;
}

test('table controls are placed outside the complete scrollable table component', () => {
    const table = container('', [], 'TABLE');
    const viewport = container('overflow-x-auto', [table]);
    const card = container('border rounded-2xl', [container('sticky'), viewport]);
    container('grid', [card]);

    assert.equal(tableOutputHost(table), card);
});

test('table controls are placed above the outer card rather than inside its scroll viewport', () => {
    const table = container('', [], 'TABLE');
    const card = container('overflow-hidden border', [container('overflow-x-auto', [table])]);
    container('grid', [card]);

    assert.equal(tableOutputHost(table), card);
});

test('a shared card with multiple tables keeps controls paired with each table', () => {
    const first = container('', [], 'TABLE');
    const second = container('', [], 'TABLE');
    const firstViewport = container('overflow-x-auto', [first]);
    const secondViewport = container('overflow-x-auto', [second]);
    container('border overflow-hidden', [firstViewport, secondViewport]);

    assert.equal(tableOutputHost(first), firstViewport);
    assert.equal(tableOutputHost(second), secondViewport);
});

test('heading filters contribute their label without their choices, forms, or icons', () => {
    const filter = element('DIV', [text('All stations Private filter choice')], {
        dataset: { columnFilter: 'Station' }, matches: (selector) => selector === '[data-column-filter]',
    });
    const heading = element('TH', [filter, element('FORM', [text('Search Clear')]), element('SVG', [text('Icon')])]);

    assert.equal(tableCellText(heading, true), 'Station');
});

test('cell text preserves current form values and line breaks without secrets or controls', () => {
    const body = element('TD', [
        element('INPUT', [], { type: 'text', value: '00123' }), element('BR'),
        element('SELECT', [], { selectedOptions: [{ textContent: 'Central' }] }), element('BR'),
        element('TEXTAREA', [], { value: 'Entered remarks' }),
        element('INPUT', [], { type: 'password', value: 'secret' }),
        element('INPUT', [], { type: 'hidden', value: 'token' }),
        element('BUTTON', [text('Edit')]), element('SPAN', [text('Hidden')], { hidden: true }),
    ]);

    assert.equal(tableCellText(body), '00123\nCentral\nEntered remarks');
});

test('table outputs omit action and selection columns, hidden rows and empty-state messages', () => {
    const hidden = { ...row(cell(''), cell('hidden'), cell('Private'), cell('Edit')), hidden: true };
    const table = {
        tHead: { rows: [row(cell(''), cell('ID'), cell('Name'), cell('Actions'))] },
        tBodies: [{ rows: [row(cell(''), cell('00123'), cell('Test'), cell('Edit')), hidden, row(cell('No rows', 4))] }],
    };

    const snapshot = readTableOutput(table);

    assert.deepEqual(snapshot.columns, [{ index: 1, label: 'ID' }, { index: 2, label: 'Name' }]);
    assert.deepEqual(projectTable(snapshot.headers, snapshot.rows, [1, 2]), {
        columns: ['ID', 'Name'], rows: [['00123', 'Test']],
    });
});

test('grouped headers and merged rows keep selected columns aligned', () => {
    const headers = expandTableRows([
        row(cell('Month', 1, 2), cell('Pending', 2), cell('Total', 1, 2)),
        row(cell('Station'), cell('CMC')),
    ]);
    const rows = expandTableRows([
        row(cell('Dec-26', 1, 2), cell('2'), cell('3'), cell('5')),
        row(cell('4'), cell('5'), cell('9')),
        row(cell('Grand total', 3), cell('14')),
    ]);

    assert.deepEqual(projectTable(headers, rows, [0, 2, 3]), {
        columns: ['Month', 'Pending / CMC', 'Total'],
        rows: [['Dec-26', '3', '5'], ['Dec-26', '5', '9'], ['Grand total', 'Grand total', '14']],
    });
});

test('only selected columns are output in table order and empty tables retain headings', () => {
    assert.deepEqual(projectTable([['ID', 'Name', 'Station']], [['00123', 'Test', 'A']], [2, 0]), {
        columns: ['ID', 'Station'], rows: [['00123', 'A']],
    });
    assert.deepEqual(projectTable([['ID']], [], [0]), { columns: ['ID'], rows: [] });
});

test('each table keeps independent choices and rejects output without selected columns', async () => {
    const first = createTableOutput();
    const second = createTableOutput();
    first.columns = [{ index: 0, label: 'ID' }, { index: 1, label: 'Name' }];
    second.columns = [{ index: 0, label: 'Station' }];
    first.selectAll();
    second.selectAll();
    first.selected = [];

    await first.output('excel');

    assert.match(first.error, /Select at least one column/);
    assert.deepEqual(second.selected, ['0']);
});
