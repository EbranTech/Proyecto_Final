<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $first_name
 * @property string $last_name
 * @property string $document_number
 * @property string|null $phone
 * @property string|null $email
 * @property string $status
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property Collection<int, SectorResponsible> $sectorAssignments
 */
class Person extends Model
{
    protected $table = 'people';

    /** @var list<string> */
    protected $fillable = ['first_name', 'last_name', 'document_number', 'phone', 'email', 'status'];

    /** @return HasMany<SectorResponsible, $this> */
    public function sectorAssignments(): HasMany
    {
        return $this->hasMany(SectorResponsible::class);
    }

    /** @return BelongsToMany<Sector, $this> */
    public function sectors(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class, 'sector_responsibles')
            ->withPivot(['id', 'responsibility', 'starts_on', 'ends_on', 'is_primary']);
    }

    /** @return HasMany<Shift, $this> */
    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class, 'responsible_id');
    }

    /** @return HasMany<Shift, $this> */
    public function createdShifts(): HasMany
    {
        return $this->hasMany(Shift::class, 'created_by');
    }

    /** @return HasMany<CommunityNotification, $this> */
    public function notifications(): HasMany
    {
        return $this->hasMany(CommunityNotification::class);
    }

    /** @return HasMany<ResourceConflictLog, $this> */
    public function resourceConflictLogs(): HasMany
    {
        return $this->hasMany(ResourceConflictLog::class, 'attempted_by');
    }

    /** @return HasMany<Report, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }
}
