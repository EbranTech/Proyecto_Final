<?php

namespace App\Services;

use App\Models\Resource;
use Illuminate\Support\Facades\DB;

class ResourceService
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>  $sectorIds
     */
    public function create(array $attributes, array $sectorIds): Resource
    {
        return DB::transaction(function () use ($attributes, $sectorIds): Resource {
            $resource = Resource::create($attributes);
            $resource->sectors()->sync($sectorIds);

            return $resource->refresh()->load('sectors');
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>|null  $sectorIds
     */
    public function update(Resource $resource, array $attributes, ?array $sectorIds): Resource
    {
        return DB::transaction(function () use ($resource, $attributes, $sectorIds): Resource {
            $locked = Resource::query()->lockForUpdate()->findOrFail($resource->id);
            $locked->update($attributes);
            if ($sectorIds !== null) {
                $locked->sectors()->sync($sectorIds);
            }

            return $locked->refresh()->load('sectors');
        });
    }

    public function delete(Resource $resource): bool
    {
        return DB::transaction(function () use ($resource): bool {
            $locked = Resource::query()->lockForUpdate()->findOrFail($resource->id);
            if ($locked->shifts()->exists()) {
                return false;
            }

            $locked->sectors()->detach();
            $locked->delete();

            return true;
        });
    }
}
