<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $report_number
 * @property int $sector_id
 * @property int $reporter_id
 * @property int|null $related_shift_id
 * @property string $category
 * @property string $priority
 * @property string $status
 * @property string|null $title
 * @property string $description
 * @property string|null $location_description
 * @property CarbonInterface $reported_at
 * @property CarbonInterface|null $resolved_at
 * @property CarbonInterface|null $closed_at
 * @property Sector $sector
 */
class Report extends Model
{
    public const STATUSES = ['pending', 'in_progress', 'resolved', 'closed', 'rejected'];

    public const CATEGORIES = ['interruption', 'low_supply', 'no_supply', 'schedule_problem', 'infrastructure', 'other'];

    public const NEXT = ['pending' => 'in_progress', 'in_progress' => 'resolved', 'resolved' => 'closed'];

    /** @var list<string> */
    protected $fillable = ['report_number', 'sector_id', 'reporter_id', 'related_shift_id', 'category', 'priority',
        'status', 'title', 'description', 'location_description', 'reported_at', 'resolved_at', 'closed_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reported_at' => 'datetime', 'resolved_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<Sector, $this> */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'reporter_id');
    }

    /** @return BelongsTo<Shift, $this> */
    public function relatedShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'related_shift_id');
    }

    /** @return HasMany<ReportFollowup, $this> */
    public function followups(): HasMany
    {
        return $this->hasMany(ReportFollowup::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<ReportEvidence, $this> */
    public function evidences(): HasMany
    {
        return $this->hasMany(ReportEvidence::class)->orderBy('id');
    }

    /** @return HasMany<CommunityNotification, $this> */
    public function notifications(): HasMany
    {
        return $this->hasMany(CommunityNotification::class);
    }
}
