<?php

namespace App\Http\Resources;

use App\Models\ReportFollowup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ReportFollowup */
class ReportFollowupResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'previous_status' => $this->previous_status, 'new_status' => $this->new_status,
            'comment' => $this->comment, 'created_at' => $this->created_at->toIso8601String(),
            'actor' => $this->whenLoaded('actor', fn (): array => ['id' => $this->actor->id,
                'full_name' => trim($this->actor->first_name.' '.$this->actor->last_name)]),
            'evidences' => ReportEvidenceResource::collection($this->whenLoaded('evidences')),
        ];
    }
}
