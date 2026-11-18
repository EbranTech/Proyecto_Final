<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListResourcesRequest;
use App\Http\Requests\StoreResourceRequest;
use App\Http\Requests\UpdateResourceRequest;
use App\Http\Resources\ResourceResource;
use App\Models\Resource;
use App\Services\ResourceService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ResourceController extends Controller
{
    public function __construct(private ResourceService $service) {}

    public function index(ListResourcesRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = Resource::query()->with('sectors');
        $search = $filters['search'] ?? null;
        if (is_string($search) && $search !== '') {
            $query->where('name', 'like', '%'.$search.'%');
        }
        foreach (['status', 'resource_type'] as $field) {
            $value = $filters[$field] ?? null;
            if (is_string($value) && $value !== '') {
                $query->where($field, $value);
            }
        }

        return ResourceResource::collection(
            $query->orderBy('name')->orderBy('id')
                ->paginate((int) ($filters['per_page'] ?? 15))->withQueryString()
        );
    }

    public function store(StoreResourceRequest $request): JsonResponse
    {
        $resource = $this->service->create($request->safe()->except(['sector_ids']), $request->sectorIds() ?? []);

        return (new ResourceResource($resource))
            ->additional(['message' => 'Recurso creado.'])->response()->setStatusCode(201);
    }

    public function show(Resource $resource): ResourceResource
    {
        return new ResourceResource($resource->load('sectors'));
    }

    public function update(UpdateResourceRequest $request, Resource $resource): ResourceResource
    {
        $updated = $this->service->update($resource, $request->safe()->except(['sector_ids']), $request->sectorIds());

        return (new ResourceResource($updated))->additional(['message' => 'Recurso actualizado.']);
    }

    public function destroy(Resource $resource): JsonResponse
    {
        try {
            if (! $this->service->delete($resource)) {
                return response()->json(['message' => 'No se puede eliminar un recurso con turnos asignados.'], 409);
            }
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            return response()->json(['message' => 'No se puede eliminar el recurso porque tiene registros relacionados.'], 409);
        }

        return response()->json(['message' => 'Recurso eliminado.']);
    }
}
