<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $resource_type
 * @property string|null $description
 * @property string|null $capacity
 * @property string|null $capacity_unit
 * @property string $status
 * @property string|null $location_description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Collection<int, Sector> $sectors
 */
class Resource extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'name', 'resource_type', 'description', 'capacity',
        'capacity_unit', 'status', 'location_description',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['capacity' => 'decimal:2'];
    }

    /** @return BelongsToMany<Sector, $this> */
    public function sectors(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class, 'resource_sector')
            ->withPivot(['id', 'assigned_at']);
    }

    /** @return BelongsToMany<Shift, $this> */
    public function shifts(): BelongsToMany
    {
        return $this->belongsToMany(Shift::class, 'shift_resources')
            ->withPivot('id');
    }

    /** @return HasMany<ResourceConflictLog, $this> */
    public function conflictLogs(): HasMany
    {
        return $this->hasMany(ResourceConflictLog::class, 'resource_id');
    }
}
