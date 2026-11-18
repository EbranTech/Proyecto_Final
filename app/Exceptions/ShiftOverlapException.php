<?php

namespace App\Exceptions;

use App\Models\Shift;
use RuntimeException;

class ShiftOverlapException extends RuntimeException
{
    public function __construct(public readonly Shift $conflict)
    {
        parent::__construct('El sector ya tiene un turno en ese horario.');
    }
}
