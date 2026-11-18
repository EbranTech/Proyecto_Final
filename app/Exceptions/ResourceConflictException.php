<?php

namespace App\Exceptions;

use RuntimeException;

class ResourceConflictException extends RuntimeException
{
    /** @param array{resource_id: int, resource_name: string, shift_id: int, sector_id: int, sector_name: string, starts_at: string, ends_at: string} $conflict */
    public function __construct(
        public readonly int $attemptedBy,
        public readonly int $requestedSectorId,
        public readonly string $requestedSectorName,
        public readonly string $requestedStartsAt,
        public readonly string $requestedEndsAt,
        public readonly ?int $attemptedShiftId,
        public readonly array $conflict,
    ) {
        parent::__construct(sprintf(
            'El recurso "%s" ya está reservado en el sector "%s" de %s a %s.',
            $conflict['resource_name'], $conflict['sector_name'], $conflict['starts_at'], $conflict['ends_at'],
        ));
    }
}
