import { test } from 'node:test';
import assert from 'node:assert/strict';
import { validDate, addDays, readFilters, requestUrl, displayTimeRange, errorMessage, statuses } from '../../resources/js/schedules/helpers.js';

test('rejects impossible or malformed dates and accepts leap days', () => {
    for (const date of ['2026-02-30', '2026-2-01', '', null, '0001-01-01']) assert.equal(validDate(date), false);
    assert.equal(validDate('2028-02-29'), true);
    assert.equal(validDate('2026-02-29'), false);
});
test('calendar navigation crosses months and years independently of local timezone', () => {
    assert.equal(addDays('2026-12-31', 1), '2027-01-01');
    assert.equal(addDays('2028-03-01', -1), '2028-02-29');
    assert.equal(addDays('1000-01-01', -1), '1000-01-01');
    assert.equal(addDays('9999-12-31', 1), '9999-12-31');
});
test('URL filters can be shared and malformed values fall back safely', () => {
    assert.deepEqual(readFilters('?date=2026-11-18&sector_id=4&page=2', '2026-11-19'), { date: '2026-11-18', sector: '4', page: 2 });
    assert.deepEqual(readFilters('?date=x&sector_id=-1&page=Infinity', '2026-11-19'), { date: '2026-11-19', sector: '', page: 1 });
    const url = new URL(requestUrl('https://example.test/api/shifts', { date: '2026-11-18', sector: '4', page: 2 }));
    assert.equal(url.searchParams.get('sector_id'), '4');
    assert.equal(url.searchParams.get('date'), '2026-11-18');
    assert.equal(url.searchParams.get('page'), '2');
    assert.equal(url.searchParams.get('per_page'), '6');
});
test('UTC timestamps are displayed in Guatemala including overnight dates', () => {
    assert.equal(displayTimeRange({ starts_at: '2026-11-18T14:00:00Z', ends_at: '2026-11-18T15:00:00Z' }, 'America/Guatemala'), '08:00 – 09:00');
    const range = displayTimeRange({ starts_at: '2026-11-19T05:30:00Z', ends_at: '2026-11-19T06:30:00Z' }, 'America/Guatemala');
    assert.match(range, /18.*23:30.*19.*00:30/);
});
test('all API statuses and expected errors have readable labels', () => {
    assert.deepEqual(Object.values(statuses).map((status) => status.label), ['Programado', 'En curso', 'Finalizado', 'Cancelado']);
    assert.match(errorMessage(401), /sesión/);
    assert.match(errorMessage(403), /acceso/);
    assert.match(errorMessage(422), /fecha/);
    assert.match(errorMessage(500), /conexión/);
});