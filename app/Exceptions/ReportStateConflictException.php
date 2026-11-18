<?php

namespace App\Exceptions;

use RuntimeException;

class ReportStateConflictException extends RuntimeException
{
    public function __construct(public readonly string $currentStatus)
    {
        parent::__construct('El reporte cambió desde que lo abriste. Actualiza antes de continuar.');
    }
}
