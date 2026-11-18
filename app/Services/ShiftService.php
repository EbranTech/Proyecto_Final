<?php

namespace App\Services;

use App\Events\ShiftChanged;
use App\Exceptions\ResourceConflictException;
use App\Exceptions\ShiftOverlapException;
use App\Models\CommunityNotification;
use App\Models\Person;
use App\Models\Resource as DistributionResource;
use App\Models\Sector;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ShiftService
{
    public function __construct(private ShiftActorResolver $actors, private ResponsibleAvailability $availability, private ConflictoRecursoService $conflicts) {}

    /**
     * @param  array<string, mixed>  $attributes  Fechas ya normalizadas a UTC por ShiftRequest.
     * @param  list<int>  $resourceIds
     */
    public function create(array $attributes, array $resourceIds, Authenticatable $user): Shift
    {
        return $this->bookingTransaction(function () use ($attributes, $resourceIds, $user): Shift {
            $creator = $this->actors->resolve($user);
            $sectorId = (int) ($attributes['sector_id'] ?? 0);
            $sector = $this->lockSectors([$sectorId], $user)->find($sectorId);
            if (! $sector instanceof Sector) {
                throw ValidationException::withMessages(['sector_id' => 'El sector no existe.']);
            }
            $responsible = $this->lockResponsible((int) ($attributes['responsible_id'] ?? 0));
            $starts = $this->time($attributes, 'starts_at');
            $ends = $this->time($attributes, 'ends_at');
            $status = is_string($attributes['status'] ?? null) ? $attributes['status'] : 'planned';
            $this->validateRange($starts, $ends);
            $resources = $this->lockResources($resourceIds);
            $this->validateEligibility($sector, $responsible, $resources, $starts, $ends);
            if ($status !== 'cancelled') {
                $this->conflicts->assertAvailable($resources, $sector, $starts, $ends, $user);
                $this->validateOverlap($sectorId, $starts, $ends);
            }
            $shift = Shift::create([
                'sector_id' => $sectorId, 'responsible_id' => $responsible->id,
                'starts_at' => $starts->toDateTimeString(), 'ends_at' => $ends->toDateTimeString(),
                'status' => $status, 'title' => $attributes['title'] ?? null, 'notes' => $attributes['notes'] ?? null,
                'created_by' => $creator->id,
            ]);
            $shift->resources()->sync($resources->modelKeys());
            $notification = $this->notify($shift, $sector, $responsible->id, 'Se registró tu turno');
            event(new ShiftChanged($shift->id, [$notification->id], 'created'));

            return $shift->refresh()->load(['sector', 'responsible', 'resources']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>|null  $resourceIds
     */
    public function update(Shift $shift, array $attributes, ?array $resourceIds, Authenticatable $user): Shift
    {
        return $this->bookingTransaction(function () use ($shift, $attributes, $resourceIds, $user): Shift {
            $locked = Shift::query()->lockForUpdate()->findOrFail($shift->id);
            $sectorId = isset($attributes['sector_id']) ? (int) $attributes['sector_id'] : $locked->sector_id;
            $sector = $this->lockSectors([$locked->sector_id, $sectorId], $user)->find($sectorId);
            if (! $sector instanceof Sector) {
                throw ValidationException::withMessages(['sector_id' => 'El sector no existe.']);
            }
            $responsibleId = isset($attributes['responsible_id']) ? (int) $attributes['responsible_id'] : $locked->responsible_id;
            $responsible = $this->lockResponsible($responsibleId);
            $oldIds = $this->ids($locked->resources()->allRelatedIds()->all());
            $newIds = $resourceIds === null ? $oldIds : $this->ids($resourceIds);
            if ($newIds === []) {
                throw ValidationException::withMessages(['resource_ids' => 'Selecciona al menos un recurso.']);
            }
            // Bloquear también recursos que se liberarán, siempre en orden de ID.
            $allResources = $this->lockResources($this->ids(array_merge($oldIds, $newIds)));
            $resources = $allResources->filter(static fn (DistributionResource $resource): bool => in_array($resource->id, $newIds, true))->values();
            $starts = $this->time($attributes, 'starts_at', $locked->starts_at);
            $ends = $this->time($attributes, 'ends_at', $locked->ends_at);
            $this->validateRange($starts, $ends);
            $status = is_string($attributes['status'] ?? null) ? $attributes['status'] : $locked->status;
            $geometryChanged = $sectorId !== $locked->sector_id || $responsibleId !== $locked->responsible_id
                || ! $starts->equalTo($locked->starts_at) || ! $ends->equalTo($locked->ends_at) || $newIds !== $oldIds;
            $statusChanged = $status !== $locked->status;
            $needsEligibility = $geometryChanged || ($status !== 'cancelled'
                && ($locked->status === 'cancelled' || ($statusChanged && in_array($status, Shift::ACTIVE_STATUSES, true))));
            if ($needsEligibility) {
                $this->validateEligibility($sector, $responsible, $resources, $starts, $ends);
            }
            if ($status !== 'cancelled') {
                $this->conflicts->assertAvailable($resources, $sector, $starts, $ends, $user, $locked->id);
                $this->validateOverlap($sectorId, $starts, $ends, $locked->id);
            }
            $oldResponsibleId = $locked->responsible_id;
            $locked->fill([
                'sector_id' => $sectorId, 'responsible_id' => $responsibleId,
                'starts_at' => $starts->toDateTimeString(), 'ends_at' => $ends->toDateTimeString(), 'status' => $status,
                'title' => array_key_exists('title', $attributes) ? $attributes['title'] : $locked->title,
                'notes' => array_key_exists('notes', $attributes) ? $attributes['notes'] : $locked->notes,
            ])->save();
            $locked->resources()->sync($newIds);
            if ($geometryChanged || $statusChanged) {
                $ids = [$this->notify($locked, $sector, $responsibleId, 'Se actualizó tu turno')->id];
                if ($oldResponsibleId !== $responsibleId) {
                    $ids[] = $this->notify($locked, $sector, $oldResponsibleId, 'El turno fue reasignado a otra persona')->id;
                }
                event(new ShiftChanged($locked->id, $ids, 'updated'));
            }

            return $locked->refresh()->load(['sector', 'responsible', 'resources']);
        });
    }

    /** @param list<int> $ids
     * @return Collection<int, Sector>
     */
    private function lockSectors(array $ids, Authenticatable $user): Collection
    {
        $ids = $this->ids($ids);
        $sectors = Sector::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        if ($sectors->count() !== count($ids)) {
            throw ValidationException::withMessages(['sector_id' => 'El sector no existe.']);
        }
        foreach ($sectors as $sector) {
            Gate::forUser($user)->authorize('manage-shifts', $sector);
        }

        return $sectors;
    }

    private function lockResponsible(int $id): Person
    {
        $person = Person::query()->whereKey($id)->lockForUpdate()->first();
        if (! $person) {
            throw ValidationException::withMessages(['responsible_id' => 'La persona responsable no existe.']);
        }

        return $person;
    }

    /** @param list<int> $ids
     * @return Collection<int, DistributionResource>
     */
    private function lockResources(array $ids): Collection
    {
        $ids = $this->ids($ids);
        $resources = DistributionResource::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        if ($ids === [] || $resources->count() !== count($ids)) {
            throw ValidationException::withMessages(['resource_ids' => 'Selecciona al menos un recurso existente.']);
        }

        return $resources;
    }

    /** @param array<array-key, mixed> $ids
     * @return list<int>
     */
    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $ids)));
        sort($ids);

        return $ids;
    }

    /** @param array<string, mixed> $attributes */
    private function time(array $attributes, string $field, ?CarbonInterface $fallback = null): CarbonImmutable
    {
        $value = $attributes[$field] ?? null;
        if (is_string($value)) {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        }
        if ($fallback !== null) {
            return CarbonImmutable::instance($fallback)->utc();
        }

        throw ValidationException::withMessages([$field => 'Indica una fecha y hora válidas.']);
    }

    private function validateRange(CarbonImmutable $starts, CarbonImmutable $ends): void
    {
        if ($starts->year < 1000 || $starts->year > 9999 || $ends->year < 1000 || $ends->year > 9999) {
            throw ValidationException::withMessages(['starts_at' => 'El rango debe poder guardarse como DATETIME (años 1000 a 9999).']);
        }
        if ($ends->lessThanOrEqualTo($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'La hora de fin debe ser posterior al inicio.']);
        }
    }

    /** @param Collection<int, DistributionResource> $resources */
    private function validateEligibility(Sector $sector, Person $person, Collection $resources, CarbonImmutable $starts, CarbonImmutable $ends): void
    {
        if ($sector->status !== 'active') {
            throw ValidationException::withMessages(['sector_id' => 'El sector no está activo.']);
        }
        if ($person->status !== 'active' || ! $this->availability->covers($person, $sector->id, $starts, $ends)) {
            throw ValidationException::withMessages(['responsible_id' => 'El responsable debe estar activo y asignado al sector durante todo el turno.']);
        }
        foreach ($resources as $resource) {
            $assignment = DB::table('resource_sector')->where('resource_id', $resource->id)
                ->where('sector_id', $sector->id)->lockForUpdate()->first(['id']);
            if ($resource->status !== 'available' || $assignment === null) {
                throw ValidationException::withMessages(['resource_ids' => 'Todos los recursos deben estar disponibles y asociados al sector.']);
            }
        }
    }

    private function validateOverlap(int $sectorId, CarbonImmutable $starts, CarbonImmutable $ends, ?int $except = null): void
    {
        $query = Shift::query()->where('sector_id', $sectorId)->whereIn('status', Shift::RESERVING_STATUSES)
            ->where('starts_at', '<', $ends->toDateTimeString())->where('ends_at', '>', $starts->toDateTimeString());
        if ($except !== null) {
            $query->whereKeyNot($except);
        }
        $conflict = $query->orderBy('starts_at')->orderBy('id')->lockForUpdate()->first();
        if ($conflict) {
            throw new ShiftOverlapException($conflict);
        }
    }

    private function notify(Shift $shift, Sector $sector, int $personId, string $prefix): CommunityNotification
    {
        $timezone = (string) config('shifts.timezone');
        $start = $shift->starts_at->copy()->setTimezone($timezone)->format('d/m/Y H:i');
        $end = $shift->ends_at->copy()->setTimezone($timezone)->format('d/m/Y H:i');

        return CommunityNotification::create([
            'person_id' => $personId, 'shift_id' => $shift->id, 'channel' => 'in_app', 'status' => 'pending',
            'message' => $prefix.': '.$sector->name.', '.$start.' a '.$end.' ('.$timezone.'). Estado: '.$shift->status.'.',
        ]);
    }

    /** @param Closure(): Shift $callback */
    private function bookingTransaction(Closure $callback): Shift
    {
        try {
            return DB::transaction($callback, 3);
        } catch (ResourceConflictException $exception) {
            // La reserva ya hizo rollback. El registro no pertenece a esa transacción.
            $this->conflicts->record($exception);
            throw $exception;
        }
    }
}
