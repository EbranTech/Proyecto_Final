<?php

use App\Http\Controllers\ReportController;
use App\Http\Controllers\ScheduleController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

Route::get('/horarios', [ScheduleController::class, 'index'])
    ->middleware(['auth', 'verified', 'can:view-shifts'])
    ->name('schedules.index');

Route::get('/reportes', [ReportController::class, 'page'])
    ->middleware(['auth', 'verified', 'can:view-reports'])->name('reports.page');

require __DIR__.'/settings.php';
