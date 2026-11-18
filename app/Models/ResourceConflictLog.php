<?php

namespace App\Models;

use App\Models\Resource as DistributionResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property int $id */
class ResourceConflictLog extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['attempted_by', 'resource_id', 'sector_id', 'requested_starts_at', 'requested_ends_at', 'conflict_description'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['requested_starts_at' => 'datetime', 'requested_ends_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Person, $this> */
    public function attemptedBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'attempted_by');
    }

    /** @return BelongsTo<DistributionResource, $this> */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(DistributionResource::class);
    }

    /** @return BelongsTo<Sector, $this> */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }
}
