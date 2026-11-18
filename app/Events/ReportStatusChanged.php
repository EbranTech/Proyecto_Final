<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class ReportStatusChanged implements ShouldDispatchAfterCommit
{
    /** @param list<int> $notificationIds */
    public function __construct(
        public readonly int $reportId,
        public readonly int $followupId,
        public readonly array $notificationIds,
    ) {}
}
