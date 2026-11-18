<?php

namespace App\Services;

use App\Models\Person;
use Carbon\CarbonImmutable;

class ResponsibleAvailability
{
    public function covers(Person $person, int $sectorId, CarbonImmutable $starts, CarbonImmutable $ends): bool
    {
        $timezone = (string) config('shifts.timezone');
        $firstDay = $starts->setTimezone($timezone)->toDateString();
        // ends_at es exclusivo: terminar a medianoche no consume el día siguiente.
        $lastDay = $ends->subMicrosecond()->setTimezone($timezone)->toDateString();
        $periods = $person->sectorAssignments()->where('sector_id', $sectorId)
            ->whereDate('starts_on', '<=', $lastDay)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $firstDay))
            ->orderBy('starts_on')->orderBy('id')->lockForUpdate()->get();
        $cursor = $firstDay;
        foreach ($periods as $period) {
            if ($period->starts_on->toDateString() > $cursor) {
                return false;
            }
            if ($period->ends_on === null || $period->ends_on->toDateString() >= $lastDay) {
                return true;
            }
            if ($period->ends_on->toDateString() >= $cursor) {
                $cursor = CarbonImmutable::parse($period->ends_on->toDateString(), 'UTC')->addDay()->toDateString();
            }
        }

        return false;
    }
}
