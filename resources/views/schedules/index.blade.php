<x-layouts::app :title="__('Horarios de distribución')">
    <div id="schedule-root" lang="es"
         data-today="{{ $today }}"
         data-timezone="{{ $timezone }}"
         data-shifts-url="{{ route('shifts.index') }}"
         data-sectors-url="{{ route('schedule-sectors.index') }}"
         data-login-url="{{ route('login') }}"
         wire:ignore>
        <p role="status" class="p-6">Cargando horarios de distribución…</p>
        <noscript>Activa JavaScript para consultar los horarios.</noscript>
    </div>
    @vite('resources/js/schedules.jsx')
</x-layouts::app>