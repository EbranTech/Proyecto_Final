<x-layouts::app :title="__('Reportes y seguimiento')">
    <div id="reports-root" lang="es" wire:ignore
         data-api-url="{{ url('/api') }}"
         data-can-create="{{ $canCreate ? '1' : '0' }}"
         data-timezone="{{ $timezone }}"
         data-login-url="{{ route('login') }}"
         data-csrf-token="{{ csrf_token() }}">
        <p role="status">Cargando reportes…</p>
        <noscript>Activa JavaScript para registrar y consultar tus reportes.</noscript>
    </div>
    @vite('resources/js/reports.jsx')
</x-layouts::app>