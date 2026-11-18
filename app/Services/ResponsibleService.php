<?php

namespace App\Services;

use App\Models\Person;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ResponsibleService
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{sector_id: int, starts_on: string, responsibility?: string|null, ends_on?: string|null, is_primary?: bool}>  $assignments
     */
    public function create(array $attributes, array $assignments): Person
    {
        return DB::transaction(function () use ($attributes, $assignments): Person {
            $person = Person::create($attributes);
            $person->sectorAssignments()->createMany($assignments);

            return $person->refresh()->load('sectorAssignments.sector');
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{sector_id: int, starts_on: string, responsibility?: string|null, ends_on?: string|null, is_primary?: bool}>|null  $assignments
     */
    public function update(Person $responsible, array $attributes, ?array $assignments): Person
    {
        return DB::transaction(function () use ($responsible, $attributes, $assignments): Person {
            $locked = Person::query()->whereHas('sectorAssignments')->lockForUpdate()->findOrFail($responsible->id);
            $locked->update($attributes);
            foreach ($assignments ?? [] as $assignment) {
                $locked->sectorAssignments()->updateOrCreate(
                    ['sector_id' => $assignment['sector_id'], 'starts_on' => $assignment['starts_on']],
                    Arr::except($assignment, ['sector_id', 'starts_on'])
                );
            }

            return $locked->refresh()->load('sectorAssignments.sector');
        });
    }

    public function delete(Person $responsible): void
    {
        DB::transaction(function () use ($responsible): void {
            $locked = Person::query()->whereHas('sectorAssignments')->lockForUpdate()->findOrFail($responsible->id);
            $locked->sectorAssignments()->delete();
            $locked->delete();
        });
    }
}
