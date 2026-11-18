<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class ShiftChanged implements ShouldDispatchAfterCommit
{
    /** @param list<int> $notificationIds */
    public function __construct(
        public readonly int $shiftId,
        public readonly array $notificationIds,
        public readonly string $change,
    ) {}
}
