import assert from 'node:assert/strict';
import test from 'node:test';
import { createEmployeeHistorySearch } from '../../resources/js/employee-history-search.js';

test('suggestions use the typed number and selected agency without losing leading zeros', async () => {
    const search = createEmployeeHistorySearch('/employee-history/employee-numbers', async (url) => {
        assert.equal(url, '/employee-history/employee-numbers?term=009&contractor_id=24');
        return { ok: true, json: async () => ['009001', '009002'] };
    });
    search.employeeNumber = '009';
    search.contractorId = '24';

    await search.suggest();

    assert.deepEqual(search.suggestions, ['009001', '009002']);
});

test('clearing or changing a filter discards an older response', async () => {
    let finish;
    const search = createEmployeeHistorySearch('/suggestions', () => new Promise((resolve) => { finish = resolve; }));
    search.employeeNumber = '009';
    const pending = search.suggest();

    search.employeeNumber = '';
    search.clearSuggestions();
    finish({ ok: true, json: async () => ['009001'] });
    await pending;

    assert.deepEqual(search.suggestions, []);
});

test('suggestions recover from failed requests and skip blank queries', async () => {
    let requests = 0;
    const search = createEmployeeHistorySearch('/suggestions', async () => {
        requests++;
        throw new Error('offline');
    });
    await search.suggest();
    assert.equal(requests, 0);

    search.employeeNumber = '009';
    await search.suggest();
    assert.equal(requests, 1);
    assert.deepEqual(search.suggestions, []);
});

test('changing the agency replaces suggestions and ignores a slower previous response', async () => {
    const pending = [];
    const search = createEmployeeHistorySearch('/suggestions', (url) => new Promise((resolve) => { pending.push({ url, resolve }); }));
    search.employeeNumber = '009';
    search.contractorId = '24';
    const first = search.suggest();
    search.contractorId = '25';
    const second = search.suggest();

    assert.equal(pending[1].url, '/suggestions?term=009&contractor_id=25');
    pending[1].resolve({ ok: true, json: async () => ['009002'] });
    await second;
    pending[0].resolve({ ok: true, json: async () => ['009001'] });
    await first;

    assert.deepEqual(search.suggestions, ['009002']);
});
