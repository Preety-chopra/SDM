import assert from 'node:assert/strict';
import test from 'node:test';
import { createAssignedSdmChart, stackedCountLabelsPlugin } from '../../resources/js/assigned-sdm-chart.js';

const config = {
    services: [{ label: 'CFA', service_type: 'customer_facilitation' }, { label: 'TVS', service_type: 'token_vending' }],
    lines: [
        { id: 1, label: 'L-1', counts: [3, 2], stations: [
            { id: 20, label: 'First', counts: [1, 2] }, { id: 10, label: 'Second', counts: [2, 0] },
        ] },
        { id: 2, label: 'L-2', counts: [0, 0], stations: [] },
    ],
};

test('clicking any line stack replaces the same chart with stations and back restores lines', () => {
    let instance;
    class FakeChart {
        constructor(canvas, options) {
            this.canvas = canvas;
            Object.assign(this, options);
            instance = this;
        }
        update() { this.updates = (this.updates || 0) + 1; }
        destroy() { this.destroyed = true; }
    }
    const component = createAssignedSdmChart(config, FakeChart);
    const canvas = {};
    component.$refs = { stacked: canvas };
    component.$nextTick = (callback) => callback();
    component.init();
    assert.deepEqual(instance.data.labels, ['L-1', 'L-2']);
    assert.deepEqual(instance.data.datasets.map((set) => set.data), [[3, 0], [2, 0]]);
    assert.equal(instance.options.scales.x.stacked, true);
    assert.equal(instance.options.scales.y.stacked, true);

    instance.options.onClick({}, [{ index: 0, datasetIndex: 1 }]);
    assert.equal(component.selectedLine.label, 'L-1');
    assert.deepEqual(instance.data.labels, ['First', 'Second']);
    assert.deepEqual(instance.data.datasets.map((set) => set.data), [[1, 2], [2, 0]]);
    assert.equal(instance.canvas, canvas);
    instance.options.onClick({}, [{ index: 1 }]);
    assert.equal(component.selectedLine.label, 'L-1');
    component.showLines();
    assert.deepEqual(instance.data.labels, ['L-1', 'L-2']);
    component.showLine(2);
    assert.equal(component.rows.length, 0);
    component.destroy();
    assert.equal(instance.destroyed, true);
});

test('stack labels show each positive value inline and a total above each bar including zero bars', () => {
    const drawn = [];
    const chart = {
        ctx: { save() {}, restore() {}, fillText: (...args) => drawn.push(args) },
        data: { labels: ['L-1', 'L-2'], datasets: [{ data: [3, 0] }, { data: [2, 0] }] },
        isDatasetVisible: () => true,
        getDatasetMeta: (index) => ({ data: [
            { x: 40, y: index === 0 ? 70 : 50, base: index === 0 ? 100 : 70 },
            { x: 80, y: 100, base: 100 },
        ] }),
        scales: { x: { getPixelForValue: (index) => index ? 80 : 40 }, y: { getPixelForValue: () => 100 } },
    };
    stackedCountLabelsPlugin.afterDatasetsDraw(chart);
    assert.deepEqual(drawn, [['3', 40, 85], ['2', 40, 60], ['5', 40, 40], ['0', 80, 90]]);
});
