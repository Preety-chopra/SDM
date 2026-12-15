import test from 'node:test';
import assert from 'node:assert/strict';

import { buildChartMemosUrl, createDashboardCharts, createLineManagerDashboardCharts, formatCountLabel } from '../../resources/js/dashboard-charts.js';

test('station chart segment labels display counts without percentages', () => {
    assert.equal(formatCountLabel(7), '7');
    assert.equal(formatCountLabel('12'), '12');
    assert.equal(formatCountLabel(null), '0');
    assert.equal(formatCountLabel(7).includes('%'), false);
});

test('chart modal URL combines dashboard filters with the selected bar filters', () => {
    const url = buildChartMemosUrl(
        'https://sdm.test/dashboard/chart-sdms',
        {
            date_from: '2026-09-01',
            date_to: '2026-09-30',
            service_type: '',
            status: '',
        },
        {
            service_type: 'cfs',
            status: 'line_review',
        },
        'https://sdm.test',
    );

    assert.equal(url.searchParams.get('date_from'), '2026-09-01');
    assert.equal(url.searchParams.get('date_to'), '2026-09-30');
    assert.equal(url.searchParams.get('service_type'), 'cfs');
    assert.equal(url.searchParams.get('status'), 'line_review');
});

test('selected bar filters replace dashboard filters and empty values are omitted', () => {
    const url = buildChartMemosUrl(
        '/dashboard/chart-sdms',
        { service_type: 'ticketing', status: 'closed', aging: '' },
        { status: 'am_cmc_review', aging: '3_7' },
        'https://sdm.test',
    );

    assert.equal(url.origin, 'https://sdm.test');
    assert.equal(url.searchParams.get('service_type'), 'ticketing');
    assert.equal(url.searchParams.get('status'), 'am_cmc_review');
    assert.equal(url.searchParams.get('aging'), '3_7');
    assert.equal(url.searchParams.has('serial_number'), false);
});

test('assessment dropdowns load server choices, retain zero, clear selections, and reset for a new chart bar', async (t) => {
    const previousWindow = globalThis.window;
    const previousDocument = globalThis.document;
    globalThis.document = { activeElement: null };
    globalThis.window = { location: { origin: 'https://sdm.test' } };
    t.after(() => { globalThis.window = previousWindow; globalThis.document = previousDocument; });
    const requests = [];
    const options = { proposed_negative_points: [{ value: '0', label: '0' }] };
    t.mock.method(globalThis, 'fetch', async (url) => {
        requests.push(new URL(url));
        return { ok: true, json: async () => ({ memos: [], has_more: false, assessment_filter_options: options }) };
    });
    const modal = createDashboardCharts({ chartMemosUrl: '/dashboard/chart-sdms', filters: {} });
    modal.$nextTick = () => {};

    await modal.openChartModal('CFA', { service_type: 'cfs' });
    assert.deepEqual(modal.chartAssessmentOptions, options);
    modal.chartAssessmentFilters = { proposed_negative_points: '0', proposed_action: 'Recall' };
    await modal.loadChartMemos();
    assert.equal(requests[1].searchParams.get('proposed_negative_points'), '0');
    assert.equal(requests[1].searchParams.get('proposed_action'), 'Recall');
    modal.chartAssessmentFilters.proposed_negative_points = '';
    await modal.loadChartMemos();
    assert.equal(requests[2].searchParams.has('proposed_negative_points'), false);
    assert.equal(requests[2].searchParams.get('service_type'), 'cfs');
    await modal.openChartModal('TVS', { service_type: 'ticketing' });
    assert.equal(requests[3].searchParams.has('proposed_action'), false);
});

for (const kind of ['chart', 'line']) {
    test(`${kind} popup searches and clears a serial while keeping its selected list`, async (t) => {
        const previousWindow = globalThis.window;
        const previousDocument = globalThis.document;
        globalThis.document = { activeElement: null };
        globalThis.window = { location: { origin: 'https://sdm.test' } };
        t.after(() => { globalThis.window = previousWindow; });
        t.after(() => { globalThis.document = previousDocument; });
        const requests = [];
        t.mock.method(globalThis, 'fetch', async (url) => {
            requests.push(new URL(url));
            return { ok: true, json: async () => ({ memos: [{ id: requests.length }], has_more: false }) };
        });
        const config = {
            chartMemosUrl: '/dashboard/chart-sdms', lineMemosUrl: '/dashboard/line-sdms',
            filters: { date_from: '2026-09-01', date_to: '2026-09-30' },
        };
        const modal = kind === 'chart' ? createDashboardCharts(config) : createLineManagerDashboardCharts(config);
        modal.$nextTick = () => {};
        if (kind === 'chart') {
            await modal.openChartModal('CFA', { service_type: 'cfs', status: 'am_cmc_review' });
            modal.chartSerialNumber = 'SDM/CFA/00001';
            await modal.loadChartMemos();
            modal.chartSerialNumber = '';
            await modal.loadChartMemos();
        } else {
            await modal.openLineModal('2');
            assert.equal(modal.formatLineCode(modal.selectedLineCode), 'L-2');
            modal.lineSerialNumber = 'SDM/CFA/00001';
            await modal.loadLineMemos();
            modal.lineSerialNumber = '';
            await modal.loadLineMemos();
        }

        assert.equal(requests[1].searchParams.get('serial_number'), 'SDM/CFA/00001');
        assert.equal(requests[2].searchParams.has('serial_number'), false);
        for (const url of requests) {
            assert.equal(url.searchParams.get('date_from'), '2026-09-01');
            assert.equal(url.searchParams.get(kind === 'chart' ? 'service_type' : 'line_code'), kind === 'chart' ? 'cfs' : '2');
        }
    });
}
