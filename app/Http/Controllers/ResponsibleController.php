<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListResponsiblesRequest;
use App\Http\Requests\StoreResponsibleRequest;
use App\Http\Requests\UpdateResponsibleRequest;
use App\Http\Resources\ResponsibleResource;
use App\Models\Person;
use App\Services\ResponsibleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ResponsibleController extends Controller
{
    public function __construct(private ResponsibleService $service) {}

    public function index(ListResponsiblesRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = Person::query()->whereHas('sectorAssignments')->with('sectorAssignments.sector');
        $search = $filters['search'] ?? null;
        if (is_string($search) && $search !== '') {
            $this->applySearch($query, $search);
        }
        $status = $filters['status'] ?? null;
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        return ResponsibleResource::collection($query->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 15))->withQueryString());
    }

    /** @param Builder<Person> $query */
    private function applySearch(Builder $query, string $search): void
    {
        $tokens = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $query->where(function ($match) use ($search, $tokens): void {
            $match->where('document_number', 'like', '%'.$search.'%')
                ->orWhere(function ($names) use ($tokens): void {
                    foreach ($tokens as $token) {
                        $names->where(fn ($name) => $name->where('first_name', 'like', '%'.$token.'%')
                            ->orWhere('last_name', 'like', '%'.$token.'%'));
                    }
                });
        });
    }

    public function store(StoreResponsibleRequest $request): JsonResponse
    {
        $person = $this->service->create($request->safe()->except(['assignments']), $request->assignments() ?? []);

        return (new ResponsibleResource($person))
            ->additional(['message' => 'Responsable creado.'])->response()->setStatusCode(201);
    }

    public function show(Person $responsible): ResponsibleResource
    {
        return new ResponsibleResource($responsible->load('sectorAssignments.sector'));
    }

    public function update(UpdateResponsibleRequest $request, Person $responsible): ResponsibleResource
    {
        $updated = $this->service->update($responsible, $request->safe()->except(['assignments']), $request->assignments());

        return (new ResponsibleResource($updated))->additional(['message' => 'Responsable actualizado.']);
    }

    public function destroy(Person $responsible): JsonResponse
    {
        try {
            $this->service->delete($responsible);
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            return response()->json(['message' => 'No se puede eliminar el responsable porque tiene registros relacionados. Puedes desactivarlo.'], 409);
        }

        return response()->json(['message' => 'Responsable eliminado.']);
    }
}
