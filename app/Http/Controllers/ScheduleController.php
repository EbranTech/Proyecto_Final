<?php

namespace App\Http\Controllers;

use App\Models\Sector;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

class ScheduleController extends Controller
{
    public function index(): View
    {
        $timezone = (string) config('shifts.timezone');

        return view('schedules.index', [
            'timezone' => $timezone,
            'today' => CarbonImmutable::now($timezone)->toDateString(),
        ]);
    }

    public function sectors(): JsonResponse
    {
        // Include inactive sectors so historical schedules remain searchable.
        return response()->json([
            'data' => Sector::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'status']),
        ]);
    }
}
