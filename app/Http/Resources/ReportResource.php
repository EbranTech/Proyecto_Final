<?php

namespace App\Http\Resources;

use App\Models\Report;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/** @mixin Report */
class ReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'report_number' => $this->report_number, 'sector_id' => $this->sector_id,
            'category' => $this->category, 'status' => $this->status, 'priority' => $this->priority,
            'title' => $this->title, 'description' => $this->description, 'location_description' => $this->location_description,
            'related_shift_id' => $this->related_shift_id, 'reported_at' => $this->reported_at->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(), 'closed_at' => $this->closed_at?->toIso8601String(),
            'sector' => $this->whenLoaded('sector', fn (): array => ['id' => $this->sector->id, 'name' => $this->sector->name]),
            'reporter' => $this->whenLoaded('reporter', fn (): array => ['id' => $this->reporter->id,
                'full_name' => trim($this->reporter->first_name.' '.$this->reporter->last_name)]),
            'can_manage' => Gate::allows('manage-reports', $this->sector),
            'followups' => ReportFollowupResource::collection($this->whenLoaded('followups')),
            'evidences' => ReportEvidenceResource::collection($this->whenLoaded('evidences')),
        ];
    }
}
