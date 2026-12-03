import test from 'node:test';
import assert from 'node:assert/strict';
import { createStationLineFilter } from '../../resources/js/station-line-filter.js';

function stationFilter(lineCode = '', stationId = '') {
    const line = { name: 'line_code', value: lineCode };
    const select = {
        value: stationId,
        options: [
            { value: '', dataset: {} },
            { value: '11', dataset: { lineCode: '1', sectionCode: '' } },
            { value: '21', dataset: { lineCode: '2', sectionCode: '2N' } },
            { value: '22', dataset: { lineCode: '2', sectionCode: '2S' } },
        ],
        replaceChildren(...options) { this.options = options; },
    };
    const form = { elements: { namedItem: () => line } };
    select.form = form;
    line.form = form;
    const filter = createStationLineFilter();
    filter.$el = select;
    filter.init();

    return { filter, line, select };
}

test('initial options only include stations from the selected parent line', () => {
    const { select } = stationFilter('2', '21');

    assert.deepEqual(select.options.map((option) => option.value), ['', '21', '22']);
    assert.equal(select.value, '21');
});

test('changing a line clears an incompatible station before form submission', () => {
    const { filter, line, select } = stationFilter('1', '11');

    line.value = '2N';
    filter.lineChanged({ target: line });

    assert.deepEqual(select.options.map((option) => option.value), ['', '21']);
    assert.equal(select.value, '');
});

test('changing to a matching section preserves the selected station', () => {
    const { filter, line, select } = stationFilter('2', '21');

    line.value = '2N';
    filter.lineChanged({ target: line });

    assert.equal(select.value, '21');
    assert.deepEqual(select.options.map((option) => option.value), ['', '21']);
});

test('clearing the line restores every station in its original order', () => {
    const { filter, line, select } = stationFilter('2N', '21');

    line.value = '';
    filter.lineChanged({ target: line });

    assert.deepEqual(select.options.map((option) => option.value), ['', '11', '21', '22']);
    assert.equal(select.value, '21');
});

test('lines without stations leave only the all-stations option', () => {
    const { select } = stationFilter('3', '11');

    assert.deepEqual(select.options.map((option) => option.value), ['']);
    assert.equal(select.value, '');
});

test('changes in other filters and other forms do not affect station options', () => {
    const { filter, select } = stationFilter('1', '11');

    filter.lineChanged({ target: { name: 'line_code', value: '2', form: {} } });
    filter.lineChanged({ target: { name: 'station_id', value: '21', form: select.form } });

    assert.deepEqual(select.options.map((option) => option.value), ['', '11']);
    assert.equal(select.value, '11');
});
