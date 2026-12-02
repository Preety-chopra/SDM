import test from 'node:test';
import assert from 'node:assert/strict';
import { createLoginStationSelect } from '../../resources/js/login-station-select.js';

function stationSelect(value = '') {
    const picker = createLoginStationSelect();
    picker.$refs = {
        select: {
            value,
            options: [
                { value: '', text: 'Select station' },
                { value: '11', text: 'L-1 Kashmere Gate' },
                { value: '21', text: 'L-2 Kashmere Gate' },
                { value: '22', text: 'L-2 Central Secretariat' },
            ],
        },
    };
    picker.init();

    return picker;
}

test('station suggestions narrow by a case-insensitive partial station name', () => {
    const picker = stationSelect();

    picker.search('  SECRET  ');

    assert.deepEqual(picker.filteredStations, [{ id: '22', label: 'L-2 Central Secretariat' }]);
    assert.equal(picker.open, true);
});

test('same-name stations retain their line labels and distinct IDs', () => {
    const picker = stationSelect();

    picker.search('kashmere');

    assert.deepEqual(picker.filteredStations.map((station) => station.id), ['11', '21']);
    picker.select(picker.filteredStations[1]);
    assert.equal(picker.selectedId, '21');
    assert.equal(picker.query, 'L-2 Kashmere Gate');
    assert.equal(picker.open, false);
});

test('editing a selected station clears the submitted station ID', () => {
    const picker = stationSelect('11');

    picker.search('Central');

    assert.equal(picker.selectedId, '');
    assert.equal(picker.query, 'Central');
});

test('clearing the search restores all station suggestions in their original order', () => {
    const picker = stationSelect('11');

    picker.search('');

    assert.equal(picker.selectedId, '');
    assert.deepEqual(picker.filteredStations.map((station) => station.id), ['11', '21', '22']);
});

test('a previously submitted station restores its name and ID', () => {
    const picker = stationSelect('22');

    assert.equal(picker.query, 'L-2 Central Secretariat');
    assert.equal(picker.selectedId, '22');
    assert.equal(picker.open, false);
});

test('arrow keys and Enter select the highlighted matching station', () => {
    const picker = stationSelect();
    picker.search('kashmere');

    picker.move(1);
    picker.move(1);
    let prevented = false;
    picker.choose({ preventDefault() { prevented = true; } });

    assert.equal(picker.selectedId, '21');
    assert.equal(picker.open, false);
    assert.equal(prevented, true);
});

test('an unmatched search has no selectable suggestion or submitted station ID', () => {
    const picker = stationSelect('11');

    picker.search('unknown');
    picker.move(1);
    picker.choose({ preventDefault() {} });

    assert.deepEqual(picker.filteredStations, []);
    assert.equal(picker.activeIndex, -1);
    assert.equal(picker.selectedId, '');
});

test('closing suggestions lets Enter submit the login form', () => {
    const picker = stationSelect('11');
    picker.open = true;

    picker.close();
    let prevented = false;
    picker.choose({ preventDefault() { prevented = true; } });

    assert.equal(picker.open, false);
    assert.equal(picker.activeIndex, -1);
    assert.equal(picker.selectedId, '11');
    assert.equal(prevented, false);
});
