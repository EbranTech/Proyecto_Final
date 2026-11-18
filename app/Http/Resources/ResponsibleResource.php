<?php

namespace App\Http\Resources;

use App\Models\Person;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Person */
class ResponsibleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => trim($this->first_name.' '.$this->last_name),
            'document_number' => $this->document_number,
            'phone' => $this->phone,
            'email' => $this->email,
            'status' => $this->status,
            'sector_ids' => $this->whenLoaded('sectorAssignments', fn (): array => $this->sectorAssignments
                ->pluck('sector_id')->unique()->values()->all()),
            'assignments' => SectorResponsibleResource::collection($this->whenLoaded('sectorAssignments')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
