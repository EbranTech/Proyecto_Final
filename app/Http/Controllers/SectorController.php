<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListSectorsRequest;
use App\Http\Requests\StoreSectorRequest;
use App\Http\Requests\UpdateSectorRequest;
use App\Http\Resources\SectorResource;
use App\Models\Sector;
use App\Models\Shift;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class SectorController extends Controller
{
    public function index(ListSectorsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = Sector::query();
        $search = $filters['search'] ?? null;
        $status = $filters['status'] ?? null;

        if (is_string($search) && $search !== '') {
            $query->where('name', 'like', '%'.$search.'%');
        }
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        return SectorResource::collection(
            $query->orderBy('name')->orderBy('id')
                ->paginate((int) ($filters['per_page'] ?? 15))->withQueryString()
        );
    }

    public function store(StoreSectorRequest $request): JsonResponse
    {
        $sector = Sector::create($request->validated());

        return (new SectorResource($sector))
            ->additional(['message' => 'Sector creado.'])->response()->setStatusCode(201);
    }

    public function show(Sector $sector): SectorResource
    {
        return new SectorResource($sector);
    }

    public function update(UpdateSectorRequest $request, Sector $sector): SectorResource
    {
        $sector->update($request->validated());

        return (new SectorResource($sector->refresh()))
            ->additional(['message' => 'Sector actualizado.']);
    }

    public function destroy(Sector $sector): JsonResponse
    {
        try {
            return DB::transaction(function () use ($sector): JsonResponse {
                $locked = Sector::query()->lockForUpdate()->findOrFail($sector->id);
                if ($locked->shifts()->whereIn('status', Shift::ACTIVE_STATUSES)->exists()) {
                    return response()->json(['message' => 'No se puede eliminar un sector con turnos activos.'], 409);
                }

                $locked->delete();

                return response()->json(['message' => 'Sector eliminado.']);
            });
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            return response()->json(['message' => 'No se puede eliminar el sector porque tiene registros relacionados.'], 409);
        }
    }
}
