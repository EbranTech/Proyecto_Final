import React, { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { apiError, categories, localDateTimeValue, nextStatus, reportStatuses, timestamp, validateFiles } from './reports/helpers.js';

const button = 'rounded-xl border border-zinc-300 px-4 py-2 text-sm font-medium hover:bg-zinc-100 disabled:opacity-40 dark:border-zinc-600 dark:hover:bg-zinc-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-500';
const primary = 'rounded-xl bg-sky-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-sky-800 disabled:opacity-40';
const field = 'mt-1.5 w-full rounded-xl border border-zinc-300 bg-white px-3 py-2.5 text-sm dark:border-zinc-600 dark:bg-zinc-950';
const panel = 'min-w-0 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900';
const statusStyle = { pending: 'bg-amber-100 text-amber-900', in_progress: 'bg-sky-100 text-sky-900',
    resolved: 'bg-emerald-100 text-emerald-900', closed: 'bg-zinc-200 text-zinc-800', rejected: 'bg-rose-100 text-rose-900' };

function Badge({ status }) {
    return <span className={'inline-block rounded-full px-3 py-1 text-xs font-semibold ' + statusStyle[status]}>{reportStatuses[status]}</span>;
}
function FileField({ id }) {
    return <label className="block text-sm font-medium" htmlFor={id}>Evidencias opcionales
        <input className={field} id={id} type="file" name="evidences[]" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple aria-describedby={id + '-help'} />
        <span id={id + '-help'} className="mt-2 block text-xs font-normal text-zinc-500 dark:text-zinc-400">Hasta 5 archivos por envío. Máximo 5 MB cada uno. JPG, PNG, WebP o PDF. Las descargas requieren autorización.</span>
    </label>;
}
function EvidenceLinks({ files = [] }) {
    return files.length > 0 && <ul className="mt-3 space-y-2 text-sm">{files.map((file) =>
        <li key={file.id}><a className="break-all text-sky-700 underline dark:text-sky-300" href={file.download_url}>{file.file_name}</a>
            <span className="ml-2 text-xs text-zinc-500">({Math.ceil((file.file_size_bytes || 0) / 1024)} KB)</span></li>)}</ul>;
}
function ReportsApp({ config }) {
    const [version, setVersion] = useState(0);
    const [page, setPage] = useState(1);
    const [status, setStatus] = useState('');
    const [listing, setListing] = useState(null);
    const [listError, setListError] = useState(null);
    const [sectors, setSectors] = useState([]);
    const [sectorError, setSectorError] = useState(null);
    const initialId = new URLSearchParams(location.search).get('reporte');
    const [selectedId, setSelectedId] = useState(/^[1-9]\d*$/.test(initialId || '') ? initialId : null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);
    const [detailVersion, setDetailVersion] = useState(0);
    const [createOpen, setCreateOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const [saveError, setSaveError] = useState(null);
    const [success, setSuccess] = useState(null);
    const [following, setFollowing] = useState(false);
    const [followError, setFollowError] = useState(null);
    const [notifications, setNotifications] = useState([]);
    const [notificationError, setNotificationError] = useState(null);
    const acknowledged = useRef(new Set());

    async function api(path, options = {}) {
        const response = await fetch(config.apiUrl + path, { ...options, credentials: 'same-origin',
            headers: { Accept: 'application/json', ...(options.method ? { 'X-CSRF-TOKEN': config.csrfToken } : {}), ...options.headers } });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(apiError(response.status, payload));
        return payload;
    }
    const date = (value) => new Intl.DateTimeFormat('es-GT', { dateStyle: 'medium', timeStyle: 'short', timeZone: config.timezone }).format(new Date(value));
    function choose(id) {
        if (following) return;
        setSelectedId(String(id));
        setDetail(null);
        setFollowError(null);
        const url = new URL(location.href);
        url.searchParams.set('reporte', String(id));
        history.replaceState(history.state, '', url);
    }
    useEffect(() => {
        const abort = new AbortController();
        setListing(null); setListError(null);
        api('/reports?' + new URLSearchParams({ page, per_page: 6, ...(status ? { status } : {}) }), { signal: abort.signal })
            .then((json) => { if (!abort.signal.aborted) setListing(json); })
            .catch((error) => { if (!abort.signal.aborted) setListError(error.message); });
        return () => abort.abort();
    }, [version, page, status]);
    useEffect(() => {
        const abort = new AbortController();
        api('/report-sectors', { signal: abort.signal }).then((json) => {
            if (!abort.signal.aborted) { setSectors(json.data); setSectorError(null); }
        }).catch((error) => { if (!abort.signal.aborted) setSectorError(error.message); });
        api('/report-notifications', { signal: abort.signal }).then((json) => {
            if (!abort.signal.aborted) { setNotifications(json.data); setNotificationError(null); }
        }).catch((error) => { if (!abort.signal.aborted) setNotificationError(error.message); });
        return () => abort.abort();
    }, [version]);
    useEffect(() => {
        // Acknowledge delivery only after the notices have been rendered.
        notifications.filter((item) => item.status === 'pending' && !acknowledged.current.has(item.id)).forEach((item) => {
            acknowledged.current.add(item.id);
            api('/report-notifications/' + item.id + '/delivered', { method: 'POST' })
                .catch(() => { acknowledged.current.delete(item.id); });
        });
    }, [notifications]);
    useEffect(() => {
        if (!selectedId) return;
        const abort = new AbortController();
        setDetailLoading(true); setDetailError(null);
        api('/reports/' + selectedId, { signal: abort.signal }).then((json) => {
            if (!abort.signal.aborted) setDetail(json.data);
        }).catch((error) => { if (!abort.signal.aborted) { setDetail(null); setDetailError(error.message); } })
            .finally(() => { if (!abort.signal.aborted) setDetailLoading(false); });
        return () => abort.abort();
    }, [selectedId, detailVersion]);

    async function create(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        const error = validateFiles([...form.querySelector('input[type=file]').files]);
        if (error) { setSaveError(error); return; }
        // Empty file inputs must not become a bogus UploadedFile in Laravel.
        data.delete('evidences[]');
        for (const file of form.querySelector('input[type=file]').files) data.append('evidences[]', file);
        try { data.set('reported_at', timestamp(data.get('reported_at'))); }
        catch (error) { setSaveError(error.message); return; }
        setSaving(true); setSaveError(null); setSuccess(null);
        try {
            const json = await api('/reports', { method: 'POST', body: data });
            setSuccess('Reporte registrado. Tu número es ' + json.data.report_number + '.');
            setCreateOpen(false); choose(json.data.id); setVersion((value) => value + 1); setPage(1);
        } catch (error) { setSaveError(error.message); }
        finally { setSaving(false); }
    }
    async function follow(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const files = [...form.querySelector('input[type=file]').files];
        const error = validateFiles(files);
        if (error) { setFollowError(error); return; }
        const data = new FormData(form);
        data.delete('evidences[]');
        for (const file of files) data.append('evidences[]', file);
        data.set('expected_status', detail.status);
        setFollowing(true); setFollowError(null); setSuccess(null);
        try {
            const json = await api('/reports/' + detail.id + '/followups', { method: 'POST', body: data });
            setDetail(json.data); form.reset(); setVersion((value) => value + 1);
            setSuccess('Seguimiento guardado. Estado: ' + reportStatuses[json.data.status] + '.');
        } catch (error) { setFollowError(error.message); }
        finally { setFollowing(false); }
    }

    return <section className="mx-auto max-w-7xl space-y-6 pb-12 text-zinc-900 dark:text-zinc-100">
        <header className="rounded-3xl bg-sky-950 p-6 text-white sm:p-8">
            <p className="text-xs font-semibold uppercase tracking-widest text-sky-200">Coquechas · Atención a la comunidad</p>
            <h1 className="mt-3 text-3xl font-semibold tracking-tight">Reportes y seguimiento</h1>
            <p className="mt-3 max-w-2xl text-sm leading-6 text-sky-100">Reporta problemas de suministro y consulta cómo avanza su atención.</p>
        </header>
        <div className="flex flex-wrap items-center gap-3">
            {config.canCreate === '1' && <button className={primary} onClick={() => { setCreateOpen(!createOpen); setSaveError(null); }}>{createOpen ? 'Ocultar formulario' : 'Nuevo reporte'}</button>}
            <button className={button} onClick={() => { setVersion((value) => value + 1); setDetailVersion((value) => value + 1); }}>Actualizar datos</button>
            <p className="text-xs text-zinc-500 dark:text-zinc-400">Fechas de consulta en {config.timezone}</p>
        </div>
        {success && <p role="status" className="break-all rounded-xl bg-emerald-100 p-4 text-sm text-emerald-950">{success}</p>}
        {notifications.length > 0 && <details className={panel}>
            <summary className="cursor-pointer font-medium">Actualizaciones de tus reportes ({notifications.length})</summary>
            <ul className="mt-4 space-y-3">{notifications.map((item) => <li key={item.id} className="text-sm">
                <button className="text-left text-sky-700 underline dark:text-sky-300" onClick={() => choose(item.report_id)}>{item.message}</button>
            </li>)}</ul>
        </details>}
        {notificationError && <p role="alert" className="text-sm text-rose-700 dark:text-rose-300">No se pudieron consultar tus avisos. Pulsa Actualizar datos.</p>}

        {createOpen && <form id="new-report-form" className={panel + ' space-y-5'} onSubmit={create}>
            <h2 className="text-xl font-semibold">Registrar un problema</h2>
            <div className="grid gap-4 sm:grid-cols-2">
                <label className="text-sm font-medium">Sector<select name="sector_id" required className={field} defaultValue="">
                    <option value="" disabled>Selecciona un sector</option>
                    {sectors.map((sector) => <option value={sector.id} key={sector.id}>{sector.name}</option>)}
                </select></label>
                <label className="text-sm font-medium">Tipo de problema<select name="category" required className={field} defaultValue="">
                    <option value="" disabled>Selecciona un tipo</option>
                    {Object.entries(categories).map(([key, value]) => <option value={key} key={key}>{value}</option>)}
                </select></label>
                <label className="text-sm font-medium">Título opcional<input name="title" maxLength={180} className={field} /></label>
                <label className="text-sm font-medium">Fecha y hora del problema<input name="reported_at" type="datetime-local" required className={field} defaultValue={localDateTimeValue()} />
                    <span className="mt-1 block text-xs font-normal text-zinc-500">Usa la hora de tu dispositivo.</span>
                </label>
            </div>
            {sectorError && <p role="alert" className="text-sm text-rose-700 dark:text-rose-300">{sectorError} Pulsa Actualizar datos.</p>}
            <label className="block text-sm font-medium">Descripción<textarea name="description" required maxLength={10000} rows={4} className={field} placeholder="Describe qué ocurrió y cómo afecta el servicio." /></label>
            <label className="block text-sm font-medium">Referencia de ubicación opcional<input name="location_description" maxLength={255} className={field} /></label>
            <FileField id="report-files" />
            {saveError && <p role="alert" className="text-sm text-rose-700 dark:text-rose-300">{saveError}</p>}
            <button className={primary} type="submit" disabled={saving || sectors.length === 0}>{saving ? 'Guardando…' : 'Enviar reporte'}</button>
        </form>}

        <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)]">
            <section className={panel} aria-labelledby="report-list-title">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <h2 id="report-list-title" className="text-xl font-semibold">Reportes disponibles</h2>
                    <label className="text-sm">Estado<select className={field} value={status} onChange={(event) => { setStatus(event.target.value); setPage(1); }}>
                        <option value="">Todos</option>{Object.entries(reportStatuses).map(([key, value]) => <option key={key} value={key}>{value}</option>)}
                    </select></label>
                </div>
                <p className="mt-3 text-xs text-zinc-500 dark:text-zinc-400">Ves tus reportes y los sectores que tienes autorización para gestionar.</p>
                {!listing && !listError && <p role="status" className="py-8 text-sm">Cargando reportes…</p>}
                {listError && <p role="alert" className="py-6 text-sm text-rose-700 dark:text-rose-300">{listError}</p>}
                {listing && <>
                    <p role="status" className="mt-4 text-sm text-zinc-500">{listing.meta.total} {listing.meta.total === 1 ? 'reporte' : 'reportes'}</p>
                    {!listing.data.length && <p className="py-8 text-sm">No hay reportes para esta consulta.</p>}
                    <ul className="mt-4 space-y-3">{listing.data.map((report) => <li key={report.id}>
                        <button disabled={following} aria-pressed={String(report.id) === selectedId} onClick={() => choose(report.id)}
                            className={'w-full rounded-xl border p-4 text-left transition hover:border-sky-500 ' + (String(report.id) === selectedId ? 'border-sky-500 bg-sky-50 dark:bg-sky-950' : 'border-zinc-200 dark:border-zinc-700')}>
                            <span className="block break-all font-mono text-xs text-zinc-500 dark:text-zinc-400">{report.report_number}</span>
                            <span className="mt-2 block break-words font-medium">{report.title || categories[report.category]}</span>
                            <span className="mt-1 block text-sm text-zinc-500">{report.sector?.name} · {date(report.reported_at)}</span>
                            <span className="mt-3 block"><Badge status={report.status} /></span>
                        </button>
                    </li>)}</ul>
                    {listing.meta.last_page > 1 && <nav className="mt-5 flex flex-wrap items-center gap-3" aria-label="Páginas de reportes">
                        <button className={button} disabled={page <= 1} onClick={() => setPage(page - 1)}>Anterior</button>
                        <span className="text-sm">{page} / {listing.meta.last_page}</span>
                        <button className={button} disabled={page >= listing.meta.last_page} onClick={() => setPage(page + 1)}>Siguiente</button>
                    </nav>}
                    {!listing.data.length && page > 1 && <button className={button} onClick={() => setPage(1)}>Primera página</button>}
                </>}
            </section>

            <section className={panel} aria-labelledby="report-detail-title" aria-busy={detailLoading}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="report-detail-title" className="text-xl font-semibold">Detalle e historial</h2>
                    {selectedId && <button className={button} onClick={() => { setDetailVersion((value) => value + 1); setFollowError(null); }}>Actualizar reporte</button>}
                </div>
                {!selectedId && <p className="py-10 text-sm text-zinc-500 dark:text-zinc-400">Selecciona un reporte para consultar su historial.</p>}
                {detailLoading && <p role="status" className="py-8 text-sm">Cargando historial…</p>}
                {detailError && <p role="alert" className="py-6 text-sm text-rose-700 dark:text-rose-300">{detailError}</p>}
                {detail && !detailLoading && !detailError && <div className="mt-5 space-y-6">
                    <div>
                        <p className="break-all font-mono text-xs text-zinc-500">{detail.report_number}</p>
                        <h3 className="mt-2 break-words text-lg font-semibold">{detail.title || categories[detail.category]}</h3>
                        <p className="mt-1 text-sm text-zinc-500">{detail.sector?.name} · {categories[detail.category]}</p>
                        <div className="mt-3"><Badge status={detail.status} /></div>
                        <p className="mt-4 whitespace-pre-wrap break-words text-sm leading-6">{detail.description}</p>
                        {detail.location_description && <p className="mt-3 break-words text-sm">Ubicación: {detail.location_description}</p>}
                        <p className="mt-4 text-xs text-zinc-500">Reportado por {detail.reporter?.full_name} · {date(detail.reported_at)}</p>
                        {detail.resolved_at && <p className="mt-2 text-xs text-zinc-500">Resuelto: {date(detail.resolved_at)}</p>}
                        {detail.closed_at && <p className="mt-2 text-xs text-zinc-500">Cerrado: {date(detail.closed_at)}</p>}
                    </div>
                    <div>
                        <h3 className="font-semibold">Historial de atención</h3>
                        <ol className="mt-5 space-y-6 border-l-2 border-sky-200 pl-5 dark:border-sky-900">{detail.followups?.map((item) => <li key={item.id}>
                            <p className="text-sm font-semibold">{item.previous_status && item.previous_status !== item.new_status ? reportStatuses[item.previous_status] + ' → ' : ''}{reportStatuses[item.new_status]}</p>
                            <p className="mt-1 text-xs text-zinc-500">{date(item.created_at)} · {item.actor?.full_name}</p>
                            <p className="mt-2 whitespace-pre-wrap break-words text-sm leading-6">{item.comment}</p>
                            <EvidenceLinks files={item.evidences} />
                        </li>)}</ol>
                    </div>
                    {detail.can_manage && nextStatus[detail.status] && <form id="followup-form" key={detail.id + '-' + detail.status} onSubmit={follow} className="space-y-4 border-t border-zinc-200 pt-6 dark:border-zinc-700">
                        <h3 className="font-semibold">Agregar seguimiento</h3>
                        <label className="block text-sm font-medium">Nuevo estado<select className={field} name="status" defaultValue={nextStatus[detail.status]}>
                            <option value={detail.status}>{reportStatuses[detail.status]} · Solo comentario</option>
                            <option value={nextStatus[detail.status]}>{reportStatuses[nextStatus[detail.status]]}</option>
                        </select></label>
                        <label className="block text-sm font-medium">Comentario<textarea className={field} name="comment" rows={3} required maxLength={5000} /></label>
                        <FileField id="followup-files" />
                        {followError && <p role="alert" className="text-sm text-rose-700 dark:text-rose-300">{followError}</p>}
                        <button className={primary} type="submit" disabled={following}>{following ? 'Guardando…' : 'Guardar seguimiento'}</button>
                        <p className="text-xs text-zinc-500">El cambio de estado genera un aviso para el vecino dentro de Reportes.</p>
                    </form>}
                    {detail.can_manage && !nextStatus[detail.status] && <p className="rounded-xl bg-zinc-100 p-4 text-sm dark:bg-zinc-800">Este reporte está finalizado. Su historial se conserva para consulta.</p>}
                </div>}
            </section>
        </div>
    </section>;
}

let root;
function mount() {
    const element = document.getElementById('reports-root');
    if (!element || root) return;
    root = createRoot(element);
    root.render(<ReportsApp config={element.dataset} />);
}
document.addEventListener('livewire:navigating', () => { root?.unmount(); root = null; });
document.addEventListener('livewire:navigated', mount);
mount();