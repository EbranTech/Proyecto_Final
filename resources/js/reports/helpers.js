export const reportStatuses = {
    pending: 'Pendiente', in_progress: 'En proceso', resolved: 'Resuelto', closed: 'Cerrado', rejected: 'Rechazado',
};
export const nextStatus = { pending: 'in_progress', in_progress: 'resolved', resolved: 'closed' };
export const categories = {
    interruption: 'Interrupción', low_supply: 'Poco suministro', no_supply: 'Sin agua',
    schedule_problem: 'Problema de horario', infrastructure: 'Falla de infraestructura', other: 'Otro problema',
};
export function validateFiles(files) {
    if (files.length > 5) return 'Puedes adjuntar hasta 5 archivos por envío.';
    for (const file of files) {
        if (file.size > 5 * 1024 * 1024) return 'Cada archivo debe pesar como máximo 5 MB.';
        if (!/\.(jpe?g|png|webp|pdf)$/i.test(file.name)) return 'Adjunta archivos JPG, PNG, WebP o PDF.';
    }
    return null;
}
export function localDateTimeValue(date = new Date()) {
    const part = (number) => String(number).padStart(2, '0');
    return date.getFullYear() + '-' + part(date.getMonth() + 1) + '-' + part(date.getDate()) + 'T' + part(date.getHours()) + ':' + part(date.getMinutes());
}
export function timestamp(value) {
    const date = new Date(value);
    if (!value || Number.isNaN(date.valueOf())) throw new Error('Selecciona una fecha válida.');
    return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
}
export function apiError(status, payload = {}) {
    if (status === 401 || status === 419) return 'Tu sesión terminó. Vuelve a iniciar sesión y conserva el texto de tu reporte.';
    if (status === 403) return 'Tu cuenta no tiene permiso para esta acción o falta vincularla con una persona activa.';
    if (status === 404) return 'El reporte o archivo no está disponible para tu cuenta.';
    if (status === 409) return 'Otro cambio actualizó este reporte. Pulsa Actualizar reporte antes de continuar.';
    if (status === 413) return 'El envío supera el límite del servidor. Envía menos archivos o contacta al administrador.';
    if (status === 422) return Object.values(payload.errors || {}).flat().join(' ') || 'Revisa los campos y los archivos.';
    if (status === 503) return 'No se pudo guardar o recuperar la evidencia. Inténtalo de nuevo más tarde.';
    return 'No se pudo completar la solicitud. Revisa tu conexión e inténtalo de nuevo.';
}