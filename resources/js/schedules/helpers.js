export const statuses = {
    planned: { label: 'Programado', color: 'bg-sky-100 text-sky-900' },
    in_progress: { label: 'En curso', color: 'bg-emerald-100 text-emerald-900' },
    completed: { label: 'Finalizado', color: 'bg-zinc-200 text-zinc-800' },
    cancelled: { label: 'Cancelado', color: 'bg-rose-100 text-rose-900' },
};

export function validDate(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '') || value < '1000-01-01' || value > '9999-12-31') return false;
    const date = new Date(value + 'T12:00:00Z');
    return !Number.isNaN(date.valueOf()) && date.toISOString().slice(0, 10) === value;
}

export function addDays(value, amount) {
    const date = new Date(value + 'T12:00:00Z');
    date.setUTCDate(date.getUTCDate() + amount);
    const result = date.toISOString().slice(0, 10);
    return validDate(result) ? result : value;
}

export function readFilters(search, today) {
    const params = new URLSearchParams(search);
    const positive = (value) => /^[1-9]\d*$/.test(value || '') && Number.isSafeInteger(Number(value));
    return {
        date: validDate(params.get('date')) ? params.get('date') : today,
        sector: positive(params.get('sector_id')) ? params.get('sector_id') : '',
        page: positive(params.get('page')) ? Number(params.get('page')) : 1,
    };
}

export function filterParams(filters) {
    const params = new URLSearchParams({ date: filters.date });
    if (filters.sector) params.set('sector_id', filters.sector);
    if (filters.page > 1) params.set('page', String(filters.page));
    return params;
}

export function requestUrl(base, filters) {
    return base + '?' + new URLSearchParams({ ...Object.fromEntries(filterParams(filters)), per_page: '6' });
}

export function displayDate(value) {
    return new Intl.DateTimeFormat('es-GT', { dateStyle: 'full', timeZone: 'UTC' })
        .format(new Date(value + 'T12:00:00Z'));
}

export function displayTimeRange(shift, timezone) {
    const start = new Date(shift.starts_at);
    const end = new Date(shift.ends_at);
    const day = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' });
    const time = new Intl.DateTimeFormat('es-GT', { timeZone: timezone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    const date = new Intl.DateTimeFormat('es-GT', { timeZone: timezone, day: 'numeric', month: 'short' });
    if (day.format(start) !== day.format(end)) return date.format(start) + ', ' + time.format(start) + ' – ' + date.format(end) + ', ' + time.format(end);
    return time.format(start) + ' – ' + time.format(end);
}

export function errorMessage(status) {
    if (status === 401) return 'Tu sesión terminó. Inicia sesión para consultar los horarios.';
    if (status === 403) return 'Tu cuenta todavía no tiene acceso a los horarios. Contacta al administrador.';
    if (status === 422) return 'Revisa el sector y la fecha seleccionados.';
    return 'No se pudieron cargar los datos. Revisa tu conexión e inténtalo de nuevo.';
}