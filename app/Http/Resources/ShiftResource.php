<?php

namespace App\Http\Resources;

use App\Models\Resource as DistributionResource;
use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/** @mixin Shift */
class ShiftResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $canManage = $this->relationLoaded('sector') && Gate::allows('manage-shifts', $this->sector);

        return [
            'id' => $this->id,
            'sector_id' => $this->sector_id,
            'responsible_id' => $this->responsible_id,
            'title' => $this->title,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'timezone' => config('shifts.timezone'),
            'status' => $this->status,
            'notes' => $this->when($canManage, $this->notes),
            'created_by' => $this->when($canManage, $this->created_by),
            'sector' => new SectorResource($this->whenLoaded('sector')),
            'responsible' => $this->whenLoaded('responsible', fn (): array => [
                'id' => $this->responsible->id,
                'full_name' => trim($this->responsible->first_name.' '.$this->responsible->last_name),
            ]),
            'resource_ids' => $this->whenLoaded('resources', fn (): array => $this->resources->modelKeys()),
            'resources' => $this->whenLoaded('resources', fn (): array => $this->resources->map(
                static fn (DistributionResource $resource): array => [
                    'id' => $resource->id, 'name' => $resource->name,
                    'resource_type' => $resource->resource_type, 'status' => $resource->status,
                ]
            )->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
