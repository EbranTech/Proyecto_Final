<?php

namespace App\Http\Resources;

use App\Models\SectorResponsible;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SectorResponsible */
class SectorResponsibleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sector_id' => $this->sector_id,
            'responsibility' => $this->responsibility,
            'starts_on' => $this->starts_on->format('Y-m-d'),
            'ends_on' => $this->ends_on?->format('Y-m-d'),
            'is_primary' => $this->is_primary,
            'sector' => new SectorResource($this->whenLoaded('sector')),
        ];
    }
}
