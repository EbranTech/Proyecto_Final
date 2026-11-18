<?php

namespace App\Services;

use App\Models\Person;
use App\Models\Report;
use App\Models\Sector;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ReportAccess
{
    public function __construct(private ShiftActorResolver $actors) {}

    public function actor(Authenticatable $user): Person
    {
        return $this->actors->resolve($user);
    }

    /** @return Builder<Report> */
    public function visible(Authenticatable $user): Builder
    {
        $actor = $this->actor($user);
        $sectors = Sector::query()->get()->filter(fn (Sector $sector): bool => Gate::forUser($user)->allows('manage-reports', $sector))->modelKeys();

        return Report::query()->where(function (Builder $query) use ($actor, $sectors): void {
            $query->where('reporter_id', $actor->id)->orWhereIn('sector_id', $sectors);
        });
    }

    public function authorizeView(Report $report, Authenticatable $user): void
    {
        $actor = $this->actor($user);
        abort_unless($report->reporter_id === $actor->id || Gate::forUser($user)->allows('manage-reports', $report->sector), 404);
    }
}
