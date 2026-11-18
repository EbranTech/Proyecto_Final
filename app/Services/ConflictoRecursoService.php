<?php

namespace App\Services;

use App\Exceptions\ResourceConflictException;
use App\Models\Resource as DistributionResource;
use App\Models\ResourceConflictLog;
use App\Models\Sector;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

class ConflictoRecursoService
{
    public function __construct(private ShiftActorResolver $actors) {}

    /** @param Collection<int, DistributionResource> $resources Recursos ya bloqueados por ShiftService. */
    public function assertAvailable(Collection $resources, Sector $sector, CarbonImmutable $starts, CarbonImmutable $ends, Authenticatable $user, ?int $except = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('La validación de recursos debe ejecutarse dentro de la transacción del turno.');
        }
        // JOIN + lectura bloqueante: ve reservas recién confirmadas aunque la transacción
        // iniciara antes de esperar el recurso bajo REPEATABLE READ de MariaDB.
        $query = Shift::query()->join('shift_resources as allocation', 'allocation.shift_id', '=', 'shifts.id')
            ->join('sectors as booked_sector', 'booked_sector.id', '=', 'shifts.sector_id')
            ->whereIn('allocation.resource_id', $resources->modelKeys())
            ->whereIn('shifts.status', Shift::RESERVING_STATUSES)
            ->where('shifts.starts_at', '<', $ends->toDateTimeString())
            ->where('shifts.ends_at', '>', $starts->toDateTimeString())
            ->select('shifts.*')->addSelect(['allocation.resource_id as conflict_resource_id', 'booked_sector.name as conflict_sector_name']);
        if ($except !== null) {
            $query->where('shifts.id', '<>', $except);
        }
        $existing = $query->orderBy('allocation.resource_id')->orderBy('shifts.starts_at')->orderBy('shifts.id')
            ->lockForUpdate()->first();
        if (! $existing) {
            return;
        }
        $resourceId = (int) $existing->getAttribute('conflict_resource_id');
        $resource = $resources->firstWhere('id', $resourceId);
        if (! $resource instanceof DistributionResource) {
            throw new LogicException('El conflicto debe corresponder a uno de los recursos bloqueados.');
        }
        $actor = $this->actors->resolve($user);
        throw new ResourceConflictException(
            $actor->id, $sector->id, $sector->name,
            $starts->toDateTimeString(), $ends->toDateTimeString(), $except,
            ['resource_id' => $resourceId, 'resource_name' => $resource->name,
                'shift_id' => $existing->id, 'sector_id' => $existing->sector_id,
                'sector_name' => (string) $existing->getAttribute('conflict_sector_name'),
                'starts_at' => $existing->starts_at->toIso8601String(), 'ends_at' => $existing->ends_at->toIso8601String()],
        );
    }

    public function record(ResourceConflictException $exception): void
    {
        $context = [
            'action' => $exception->attemptedShiftId === null ? 'create' : 'update',
            'attempted_by' => $exception->attemptedBy, 'attempted_shift_id' => $exception->attemptedShiftId,
            'requested_sector_id' => $exception->requestedSectorId, 'requested_sector_name' => $exception->requestedSectorName,
            'requested_starts_at' => $exception->requestedStartsAt, 'requested_ends_at' => $exception->requestedEndsAt,
            'conflict' => $exception->conflict,
        ];
        // También queda una traza de aplicación si la tabla de auditoría no puede escribirse.
        Log::warning('Intento de asignación de recurso en conflicto.', $context);
        try {
            DB::transaction(function () use ($exception, $context): void {
                ResourceConflictLog::create([
                    'attempted_by' => $exception->attemptedBy,
                    'resource_id' => $exception->conflict['resource_id'], 'sector_id' => $exception->requestedSectorId,
                    'requested_starts_at' => $exception->requestedStartsAt, 'requested_ends_at' => $exception->requestedEndsAt,
                    'conflict_description' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
            }, 3);
        } catch (QueryException $auditFailure) {
            Log::error('No se pudo guardar resource_conflict_logs; se conserva el intento en el log de aplicación.',
                ['attempt' => $context, 'exception' => $auditFailure]);
        }
    }
}
