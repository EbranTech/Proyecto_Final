import { test } from 'node:test';
import assert from 'node:assert/strict';
import { apiError, categories, localDateTimeValue, nextStatus, reportStatuses, timestamp, validateFiles } from '../../resources/js/reports/helpers.js';

test('allows 5 MB exactly and rejects oversized or unsupported files', () => {
    assert.equal(validateFiles([{ name: 'evidencia.PDF', size: 5 * 1024 * 1024 }]), null);
    assert.match(validateFiles([{ name: 'x.jpg', size: 5 * 1024 * 1024 + 1 }]), /5 MB/);
    assert.match(validateFiles([{ name: 'x.svg', size: 10 }]), /JPG/);
    assert.match(validateFiles(Array.from({ length: 6 }, () => ({ name: 'x.png', size: 1 }))), /5 archivos/);
    assert.equal(validateFiles([]), null);
});
test('UI follows the required workflow and preserves terminal states', () => {
    assert.equal(nextStatus.pending, 'in_progress');
    assert.equal(nextStatus.in_progress, 'resolved');
    assert.equal(nextStatus.resolved, 'closed');
    assert.equal(nextStatus.closed, undefined);
    assert.equal(nextStatus.rejected, undefined);
    assert.equal(Object.keys(reportStatuses).length, 5);
    assert.equal(Object.keys(categories).length, 6);
});
test('local date input and UTC conversion preserve the selected instant', () => {
    const local = new Date(2026, 10, 18, 8, 30, 0);
    assert.equal(localDateTimeValue(local), '2026-11-18T08:30');
    assert.equal(new Date(timestamp('2026-11-18T08:30:00-06:00')).toISOString(), '2026-11-18T14:30:00.000Z');
    assert.throws(() => timestamp('invalid'), /fecha válida/);
});
test('expected API failures become useful messages', () => {
    for (const status of [401, 419]) assert.match(apiError(status), /sesión/);
    assert.match(apiError(403), /permiso/);
    assert.match(apiError(404), /disponible/);
    assert.match(apiError(409), /Actualizar reporte/);
    assert.match(apiError(413), /límite/);
    assert.match(apiError(422, { errors: { category: ['Obligatorio'], evidences: ['Máximo 5 MB'] } }), /Obligatorio Máximo 5 MB/);
    assert.match(apiError(503), /evidencia/);
    assert.match(apiError(500), /conexión/);
});