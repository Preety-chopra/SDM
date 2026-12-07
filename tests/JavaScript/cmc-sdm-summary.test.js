import test from 'node:test';
import assert from 'node:assert/strict';
import { createCmcSdmSummary } from '../../resources/js/cmc-sdm-summary.js';

test('month selection supports non-contiguous year-month pairs and suppresses duplicates', () => {
    const summary = createCmcSdmSummary({ months: ['2026-12'] });
    summary.monthToAdd = '2025-11';
    summary.addMonth();
    assert.deepEqual(summary.months, ['2025-11', '2026-12']);
    summary.addMonth();
    assert.deepEqual(summary.months, ['2025-11', '2026-12']);
    summary.monthToAdd = '';
    summary.addMonth();
    assert.deepEqual(summary.months, ['2025-11', '2026-12']);
});

test('at least one month remains selected and removal does not mutate initial configuration', () => {
    const config = { months: ['2025-11', '2026-12'] };
    const summary = createCmcSdmSummary(config);
    summary.removeMonth('2025-11');
    summary.removeMonth('2026-12');
    assert.deepEqual(summary.months, ['2026-12']);
    assert.deepEqual(config.months, ['2025-11', '2026-12']);
});

test('applying includes the picked month and waits for the hidden inputs before submitting', () => {
    const summary = createCmcSdmSummary({ months: ['2026-12'] });
    summary.monthToAdd = '2025-11';
    const ticks = [];
    const submitted = [];
    let prevented = false;
    summary.$nextTick = (callback) => ticks.push(callback);
    summary.applyFilters({
        preventDefault: () => { prevented = true; },
        currentTarget: { submit: () => submitted.push([...summary.months]) },
    });

    assert.equal(prevented, true);
    assert.deepEqual(summary.months, ['2025-11', '2026-12']);
    assert.deepEqual(submitted, []);
    ticks.shift()();
    assert.deepEqual(submitted, [['2025-11', '2026-12']]);
});

test('adding a month clears the picker so removing it does not add it back on apply', () => {
    const summary = createCmcSdmSummary({ months: ['2026-12'] });
    summary.monthToAdd = '2025-11';
    summary.addMonth();
    assert.equal(summary.monthToAdd, '');
    summary.removeMonth('2025-11');
    summary.$nextTick = (callback) => callback();
    let submitted;
    summary.applyFilters({ preventDefault() {}, currentTarget: { submit: () => { submitted = [...summary.months]; } } });
    assert.deepEqual(submitted, ['2026-12']);
});

test('automatic printing allows the report to paint before opening the print dialog', (t) => {
    const previousWindow = globalThis.window;
    const previousFrame = globalThis.requestAnimationFrame;
    const frames = [];
    let printed = 0;
    globalThis.window = { print: () => printed++ };
    globalThis.requestAnimationFrame = (callback) => frames.push(callback);
    t.after(() => { globalThis.window = previousWindow; globalThis.requestAnimationFrame = previousFrame; });
    const summary = createCmcSdmSummary({ months: ['2026-12'], print: true });
    summary.$refs = {};
    summary.$nextTick = (callback) => callback();

    summary.init();
    assert.equal(printed, 0);
    frames.shift()();
    assert.equal(printed, 0);
    frames.shift()();
    assert.equal(printed, 1);
});
