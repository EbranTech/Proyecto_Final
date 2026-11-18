import React, { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { addDays, displayDate, displayTimeRange, errorMessage, filterParams, readFilters, requestUrl, statuses } from './schedules/helpers.js';

const button = 'rounded-xl border border-zinc-300 px-4 py-2.5 text-sm font-medium transition hover:bg-zinc-100 disabled:cursor-not-allowed disabled:opacity-40 dark:border-zinc-600 dark:hover:bg-zinc-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-500';
const input = 'mt-2 w-full rounded-xl border border-zinc-300 bg-white px-3 py-3 text-sm dark:border-zinc-600 dark:bg-zinc-900';

function ScheduleApp({ config }) {
    const [filters, setFilters] = useState(() => readFilters(window.location.search, config.today));
    const [draft, setDraft] = useState(filters);
    const [sectors, setSectors] = useState([]);
    const [sectorState, setSectorState] = useState('loading');
    const [sectorRetry, setSectorRetry] = useState(0);
    const [sectorError, setSectorError] = useState(null);
    const [result, setResult] = useState(null);
    const [loading, setLoading] = useState(true);
    const [failure, setFailure] = useState(null);
    const [retry, setRetry] = useState(0);
    const resultsHeading = useRef(null);

    useEffect(() => {
        const restore = () => {
            const next = readFilters(window.location.search, config.today);
            setFilters(next);
            setDraft(next);
        };
        window.addEventListener('popstate', restore);
        return () => window.removeEventListener('popstate', restore);
    }, [config.today]);

    useEffect(() => {
        const controller = new AbortController();
        setSectorState('loading');
        fetch(config.sectorsUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: controller.signal })
            .then(async (response) => {
                if (!response.ok) throw Object.assign(new Error(), { status: response.status });
                return response.json();
            })
            .then((json) => {
                if (!Array.isArray(json.data)) throw new Error();
                setSectors(json.data);
                setSectorState('ready');
            })
            .catch((error) => {
                if (!controller.signal.aborted) {
                    setSectorError(errorMessage(error.status));
                    setSectorState('error');
                }
            });
        return () => controller.abort();
    }, [config.sectorsUrl, sectorRetry]);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setFailure(null);
        setResult(null);
        fetch(requestUrl(config.shiftsUrl, filters), {
            credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: controller.signal,
        }).then(async (response) => {
            if (!response.ok) throw Object.assign(new Error(), { status: response.status });
            return response.json();
        }).then((json) => {
            if (!Array.isArray(json.data) || !json.meta) throw new Error();
            if (!controller.signal.aborted) setResult(json);
        }).catch((error) => {
            if (!controller.signal.aborted) setFailure({ status: error.status, message: errorMessage(error.status) });
        }).finally(() => {
            if (!controller.signal.aborted) setLoading(false);
        });
        return () => controller.abort();
    }, [config.shiftsUrl, filters.date, filters.sector, filters.page, retry]);

    function apply(next, focus = false) {
        const query = filterParams(next).toString();
        window.history.pushState(null, '', window.location.pathname + '?' + query);
        setFilters(next);
        setDraft(next);
        if (focus) resultsHeading.current?.focus();
    }

    const selected = sectors.find((sector) => String(sector.id) === filters.sector);
    return <section className="mx-auto max-w-6xl space-y-7 pb-10 text-zinc-900 dark:text-zinc-100">
        <header className="rounded-3xl bg-sky-950 p-6 text-white sm:p-9">
            <p className="text-xs font-semibold uppercase tracking-widest text-sky-200">Coquechas · Distribución de agua</p>
            <h1 className="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">Consulta tus horarios</h1>
            <p className="mt-3 max-w-xl text-sm leading-6 text-sky-100">Encuentra los turnos de tu sector y conoce quién estará a cargo del servicio.</p>
            <p className="mt-5 text-xs text-sky-200">Zona horaria: {config.timezone}</p>
        </header>

        <form onSubmit={(event) => { event.preventDefault(); apply({ ...draft, page: 1 }); }}
            className="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <div className="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_auto]">
                <label className="text-sm font-medium" htmlFor="schedule-sector">Sector
                    <select id="schedule-sector" className={input} value={draft.sector} disabled={sectorState !== 'ready'}
                        onChange={(event) => setDraft({ ...draft, sector: event.target.value })}>
                        <option value="">{sectorState === 'loading' ? 'Cargando sectores…' : 'Todos los sectores'}</option>
                        {draft.sector && !sectors.some((sector) => String(sector.id) === draft.sector)
                            && <option value={draft.sector}>Sector #{draft.sector}</option>}
                        {sectors.map((sector) => <option key={sector.id} value={sector.id}>{sector.name}{sector.status === 'inactive' ? ' (inactivo)' : ''}</option>)}
                    </select>
                </label>
                <label className="text-sm font-medium" htmlFor="schedule-date">Fecha
                    <input id="schedule-date" className={input} type="date" required min="1000-01-01" max="9999-12-31"
                        value={draft.date} onChange={(event) => setDraft({ ...draft, date: event.target.value })} />
                </label>
                <button type="submit" className="rounded-xl bg-sky-700 px-6 py-3 text-sm font-semibold text-white hover:bg-sky-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-500">Consultar horarios</button>
            </div>
            {sectorState === 'error' && <div role="alert" className="mt-4 text-sm text-rose-700 dark:text-rose-300">
                {sectorError} <button type="button" className="underline" onClick={() => setSectorRetry((value) => value + 1)}>Reintentar sectores</button>
            </div>}
        </form>

        <div className="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h2 ref={resultsHeading} tabIndex="-1" className="text-lg font-semibold capitalize outline-none">{displayDate(filters.date)}</h2>
                <p className="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{selected?.name || (filters.sector ? 'Sector #' + filters.sector : 'Todos los sectores')}</p>
            </div>
            <div className="flex gap-2" aria-label="Cambiar día">
                <button className={button} onClick={() => apply({ ...filters, date: addDays(filters.date, -1), page: 1 })} disabled={filters.date === '1000-01-01'} aria-label="Día anterior">←</button>
                <button className={button} onClick={() => apply({ ...filters, date: config.today, page: 1 })}>Hoy</button>
                <button className={button} onClick={() => apply({ ...filters, date: addDays(filters.date, 1), page: 1 })} disabled={filters.date === '9999-12-31'} aria-label="Día siguiente">→</button>
            </div>
        </div>

        <div aria-busy={loading} aria-live="polite" aria-atomic="false">
            {loading && <div role="status" className="rounded-2xl border border-zinc-200 p-10 text-center dark:border-zinc-700">Cargando horarios…</div>}
            {!loading && failure && <div role="alert" className="rounded-2xl border border-rose-300 p-6">
                <p>{failure.message}</p>
                {failure.status === 401 ? <a className={button + ' mt-4 inline-block'} href={config.loginUrl}>Iniciar sesión</a>
                    : <button className={button + ' mt-4'} onClick={() => setRetry((value) => value + 1)}>Reintentar</button>}
            </div>}
            {!loading && result && <>
                <p role="status" className="mb-4 text-sm text-zinc-500 dark:text-zinc-400">{result.meta.total} {result.meta.total === 1 ? 'turno encontrado' : 'turnos encontrados'}</p>
                {result.data.length === 0 ? <div className="rounded-2xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-600">
                    <h3 className="text-lg font-semibold">No hay turnos para esta consulta</h3>
                    <p className="mt-2 text-sm text-zinc-500 dark:text-zinc-400">Prueba con otra fecha o selecciona otro sector.</p>
                </div> : <div className="grid gap-4 md:grid-cols-2">
                    {result.data.map((shift) => {
                        const status = statuses[shift.status] || { label: shift.status, color: 'bg-zinc-200 text-zinc-800' };
                        return <article key={shift.id} className="min-w-0 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <p className="text-sm font-medium text-sky-700 dark:text-sky-300">{shift.sector?.name}</p>
                                <span className={'rounded-full px-3 py-1 text-xs font-semibold ' + status.color}>{status.label}</span>
                            </div>
                            <h3 className="mt-4 break-words text-xl font-semibold">{displayTimeRange(shift, config.timezone)}</h3>
                            <p className="mt-1 break-words text-sm text-zinc-500 dark:text-zinc-400">{shift.title || 'Distribución de agua'}</p>
                            <dl className="mt-6 space-y-4 border-t border-zinc-100 pt-4 text-sm dark:border-zinc-800">
                                <div><dt className="text-zinc-500 dark:text-zinc-400">Responsable</dt><dd className="mt-1 break-words font-medium">{shift.responsible?.full_name || 'Sin responsable'}</dd></div>
                                <div><dt className="text-zinc-500 dark:text-zinc-400">Recursos</dt><dd className="mt-1 break-words">{shift.resources?.length ? shift.resources.map((resource) => resource.name).join(' · ') : 'Sin recursos asociados'}</dd></div>
                            </dl>
                        </article>;
                    })}
                </div>}
                {result.meta.last_page > 1 && <nav aria-label="Páginas de horarios" className="mt-6 flex flex-wrap items-center justify-center gap-3">
                    <button className={button} disabled={result.meta.current_page <= 1} onClick={() => apply({ ...filters, page: result.meta.current_page - 1 }, true)}>Anterior</button>
                    <span className="text-sm">Página {result.meta.current_page} de {result.meta.last_page}</span>
                    <button className={button} disabled={result.meta.current_page >= result.meta.last_page} onClick={() => apply({ ...filters, page: result.meta.current_page + 1 }, true)}>Siguiente</button>
                </nav>}
                {!result.data.length && filters.page > 1 && <button className={button + ' mt-4'} onClick={() => apply({ ...filters, page: 1 })}>Volver a la primera página</button>}
            </>}
        </div>
        <p className="text-xs leading-5 text-zinc-500 dark:text-zinc-400">Los horarios pueden actualizarse. Los turnos cancelados se muestran con su estado para que puedas identificarlos.</p>
    </section>;
}

let root;
function mount() {
    const element = document.getElementById('schedule-root');
    if (!element || root) return;
    root = createRoot(element);
    root.render(<ScheduleApp config={element.dataset} />);
}
document.addEventListener('livewire:navigating', () => { root?.unmount(); root = null; });
document.addEventListener('livewire:navigated', mount);
mount();