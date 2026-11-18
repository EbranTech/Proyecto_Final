<?php

namespace App\Providers;

use App\Models\Person;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ResponsibleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Registrar aquí mantiene el binding activo también con rutas cacheadas.
        // Una persona sin asignaciones no se administra como responsable.
        Route::bind('responsible', fn (string $value): Person => Person::query()
            ->whereHas('sectorAssignments')->findOrFail($value));
    }
}
