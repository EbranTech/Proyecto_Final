<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $report_id
 * @property int $actor_id
 * @property string|null $previous_status
 * @property string $new_status
 * @property string|null $comment
 * @property CarbonInterface $created_at
 */
class ReportFollowup extends Model
{
    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['report_id', 'actor_id', 'previous_status', 'new_status', 'comment'];

    /** @return BelongsTo<Report, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'actor_id');
    }

    /** @return HasMany<ReportEvidence, $this> */
    public function evidences(): HasMany
    {
        return $this->hasMany(ReportEvidence::class, 'followup_id');
    }
}
