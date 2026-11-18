<?php

namespace App\Http\Resources;

use App\Models\Resource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Resource */
class ResourceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'resource_type' => $this->resource_type,
            'description' => $this->description,
            'capacity' => $this->capacity,
            'capacity_unit' => $this->capacity_unit,
            'status' => $this->status,
            'location_description' => $this->location_description,
            'sector_ids' => $this->whenLoaded('sectors', fn (): array => $this->sectors->modelKeys()),
            'sectors' => SectorResource::collection($this->whenLoaded('sectors')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
