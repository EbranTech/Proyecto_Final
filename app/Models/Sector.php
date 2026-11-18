<?php

namespace App\Models;

use App\Models\Resource as DistributionResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property string|null $location_description
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Sector extends Model
{
    /** @var list<string> */
    protected $fillable = ['name', 'description', 'location_description', 'status'];

    /** @return HasMany<Shift, $this> */
    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    /** @return BelongsToMany<DistributionResource, $this> */
    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(DistributionResource::class, 'resource_sector')
            ->withPivot(['id', 'assigned_at']);
    }

    /** @return HasMany<SectorResponsible, $this> */
    public function responsibleAssignments(): HasMany
    {
        return $this->hasMany(SectorResponsible::class);
    }

    /** @return BelongsToMany<Person, $this> */
    public function responsibles(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'sector_responsibles')
            ->withPivot(['id', 'responsibility', 'starts_on', 'ends_on', 'is_primary']);
    }

    /** @return HasMany<ResourceConflictLog, $this> */
    public function resourceConflictLogs(): HasMany
    {
        return $this->hasMany(ResourceConflictLog::class, 'sector_id');
    }

    /** @return HasMany<Report, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }
}
