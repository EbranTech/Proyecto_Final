<?php

namespace App\Http\Controllers;

use App\Exceptions\ResourceConflictException;
use App\Exceptions\ShiftOverlapException;
use App\Http\Requests\ListShiftsRequest;
use App\Http\Requests\ShiftRequest;
use App\Http\Requests\StoreShiftRequest;
use App\Http\Requests\UpdateShiftRequest;
use App\Http\Resources\ShiftResource;
use App\Models\Shift;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ShiftController extends Controller
{
    public function __construct(private ShiftService $service) {}

    public function index(ListShiftsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = Shift::query()->with(['sector', 'responsible', 'resources']);
        foreach (['sector_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $date = $filters['date'] ?? null;
        $from = is_string($date) ? $date : ($filters['from'] ?? null);
        $to = is_string($date) ? $date : ($filters['to'] ?? null);
        if (is_string($from) && is_string($to)) {
            $timezone = (string) config('shifts.timezone');
            $first = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
            $until = CarbonImmutable::parse($to, $timezone)->startOfDay()->addDay()->utc();
            $query->where('starts_at', '<', $until->toDateTimeString())->where('ends_at', '>', $first->toDateTimeString());
        }

        return ShiftResource::collection($query->orderBy('starts_at')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 15))->withQueryString());
    }

    public function store(StoreShiftRequest $request): JsonResponse
    {
        try {
            $shift = $this->service->create($request->shiftData(), $request->resourceIds() ?? [], $this->user($request));
        } catch (ResourceConflictException $exception) {
            return $this->resourceConflict($exception);
        } catch (ShiftOverlapException $exception) {
            return $this->conflict($exception);
        }

        return (new ShiftResource($shift))->additional(['message' => 'Turno creado.'])->response()->setStatusCode(201);
    }

    public function show(Shift $shift): ShiftResource
    {
        return new ShiftResource($shift->load(['sector', 'responsible', 'resources']));
    }

    public function update(UpdateShiftRequest $request, Shift $shift): ShiftResource|JsonResponse
    {
        try {
            $updated = $this->service->update($shift, $request->shiftData(), $request->resourceIds(), $this->user($request));
        } catch (ResourceConflictException $exception) {
            return $this->resourceConflict($exception);
        } catch (ShiftOverlapException $exception) {
            return $this->conflict($exception);
        }

        return (new ShiftResource($updated))->additional(['message' => 'Turno actualizado.']);
    }

    private function user(ShiftRequest $request): Authenticatable
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            abort(401);
        }

        return $user;
    }

    private function conflict(ShiftOverlapException $exception): JsonResponse
    {
        $shift = $exception->conflict;

        return response()->json([
            'message' => $exception->getMessage(),
            'conflict' => ['shift_id' => $shift->id, 'sector_id' => $shift->sector_id,
                'starts_at' => $shift->starts_at->toIso8601String(), 'ends_at' => $shift->ends_at->toIso8601String()],
        ], 409);
    }

    private function resourceConflict(ResourceConflictException $exception): JsonResponse
    {
        return response()->json([
            'type' => 'resource_conflict', 'message' => $exception->getMessage(),
            'conflict' => $exception->conflict,
        ], 409);
    }
}
