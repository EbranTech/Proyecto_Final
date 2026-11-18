<?php

use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportNotificationController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\ResponsibleController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\SectorController;
use App\Http\Controllers\ShiftController;
use Illuminate\Support\Facades\Route;

// Sesión del starter. Emanuel debe definir el permiso manage-sectors con sus roles.
// Sin esa definición las rutas permanecen denegadas por defecto (403).
Route::middleware(['web', 'auth', 'verified', 'can:manage-sectors'])->group(function () {
    Route::apiResource('sectors', SectorController::class);
});

// Emanuel debe enlazar manage-resources a sus roles y ámbito de acceso.
Route::middleware(['web', 'auth', 'verified', 'can:manage-resources'])->group(function () {
    Route::apiResource('resources', ResourceController::class);
});

// Emanuel debe enlazar manage-responsibles con el permiso de administración.
Route::middleware(['web', 'auth', 'verified', 'can:manage-responsibles'])->group(function () {
    Route::apiResource('responsibles', ResponsibleController::class);
});

// Lectura de horarios para HU-08; permisos a integrar con Emanuel.
Route::middleware(['web', 'auth', 'verified'])->group(function () {
    Route::apiResource('shifts', ShiftController::class)->only(['index', 'show'])
        ->middleware('can:view-shifts');
    Route::apiResource('shifts', ShiftController::class)->only(['store', 'update'])
        ->middleware('can:manage-shifts');
});

Route::get('schedule-sectors', [ScheduleController::class, 'sectors'])
    ->middleware(['web', 'auth', 'verified', 'can:view-shifts'])
    ->name('schedule-sectors.index');

// HU-09/HU-10: Emanuel debe integrar estas capacidades con sus roles.
Route::middleware(['web', 'auth', 'verified'])->group(function (): void {
    Route::middleware('can:view-reports')->group(function (): void {
        Route::get('report-sectors', [ReportController::class, 'sectors'])->name('report-sectors.index');
        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/{report}', [ReportController::class, 'show'])->name('reports.show');
        Route::get('report-evidences/{evidence}/download', [ReportController::class, 'download'])->name('report-evidences.download');
        Route::get('report-notifications', [ReportNotificationController::class, 'index'])->name('report-notifications.index');
        Route::post('report-notifications/{notification}/delivered', [ReportNotificationController::class, 'delivered'])
            ->whereNumber('notification')->name('report-notifications.delivered');
    });
    Route::post('reports', [ReportController::class, 'store'])->middleware('can:create-reports')->name('reports.store');
    Route::post('reports/{report}/followups', [ReportController::class, 'followup'])
        ->middleware('can:manage-reports')->name('report-followups.store');
});
