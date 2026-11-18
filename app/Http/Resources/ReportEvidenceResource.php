<?php

namespace App\Http\Resources;

use App\Models\ReportEvidence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ReportEvidence */
class ReportEvidenceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'followup_id' => $this->followup_id, 'file_name' => $this->file_name,
            'mime_type' => $this->mime_type, 'file_size_bytes' => $this->file_size_bytes,
            'download_url' => route('report-evidences.download', $this->id)];
    }
}
