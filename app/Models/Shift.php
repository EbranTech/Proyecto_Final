<?php

namespace App\Models;

use App\Models\Resource as DistributionResource;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $sector_id
 * @property int $responsible_id
 * @property int $created_by
 * @property string|null $title
 * @property string|null $notes
 * @property string $status
 * @property CarbonInterface $starts_at
 * @property CarbonInterface $ends_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property Sector $sector
 * @property Person $responsible
 * @property Collection<int, DistributionResource> $resources
 */
class Shift extends Model
{
    public const ACTIVE_STATUSES = ['planned', 'in_progress'];

    public const RESERVING_STATUSES = ['planned', 'in_progress', 'completed'];

    /** @var list<string> */
    protected $fillable = [
        'sector_id', 'responsible_id', 'title', 'starts_at', 'ends_at',
        'status', 'notes', 'created_by',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /** @return BelongsTo<Sector, $this> */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    /** @return BelongsToMany<DistributionResource, $this> */
    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(DistributionResource::class, 'shift_resources')
            ->withPivot('id');
    }

    /** @return BelongsTo<Person, $this> */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'responsible_id');
    }

    /** @return BelongsTo<Person, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'created_by');
    }

    /** @return HasMany<CommunityNotification, $this> */
    public function notifications(): HasMany
    {
        return $this->hasMany(CommunityNotification::class);
    }
}
