<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $report_id
 * @property int|null $followup_id
 * @property string $file_name
 * @property string $storage_key
 * @property string $storage_disk
 * @property string|null $mime_type
 * @property int|null $file_size_bytes
 */
class ReportEvidence extends Model
{
    protected $table = 'report_evidences';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['report_id', 'followup_id', 'uploaded_by', 'file_name', 'storage_key', 'storage_disk',
        'mime_type', 'file_size_bytes', 'uploaded_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime'];
    }

    /** @return BelongsTo<Report, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /** @return BelongsTo<ReportFollowup, $this> */
    public function followup(): BelongsTo
    {
        return $this->belongsTo(ReportFollowup::class, 'followup_id');
    }

    /** @return BelongsTo<Person, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'uploaded_by');
    }
}
