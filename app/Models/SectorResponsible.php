<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $person_id
 * @property int $sector_id
 * @property string|null $responsibility
 * @property CarbonInterface $starts_on
 * @property CarbonInterface|null $ends_on
 * @property bool $is_primary
 */
class SectorResponsible extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d';

    /** @var list<string> */
    protected $fillable = ['person_id', 'sector_id', 'responsibility', 'starts_on', 'ends_on', 'is_primary'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'is_primary' => 'boolean'];
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Sector, $this> */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }
}
