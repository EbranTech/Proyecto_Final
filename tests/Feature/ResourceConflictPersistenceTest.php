<?php

namespace Tests\Feature;

use App\Events\ShiftChanged;
use App\Exceptions\ResourceConflictException;
use App\Models\Person;
use App\Models\Resource as DistributionResource;
use App\Models\ResourceConflictLog;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use App\Services\ConflictoRecursoService;
use App\Services\ShiftService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Tests\TestCase;

class ResourceConflictPersistenceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_rejected_booking_rolls_back_but_its_audit_is_committed_outside_the_booking_transaction(): void
    {
        Gate::define('manage-shifts', fn (User $user, ?Sector $sector = null): bool => true);
        $person = Person::create(['first_name' => 'Actor', 'last_name' => 'Prueba', 'document_number' => 'PERSIST-1', 'status' => 'active']);
        $user = User::factory()->create();
        $user->setRelation('person', $person);
        $first = Sector::create(['name' => 'Sector A', 'status' => 'active']);
        $second = Sector::create(['name' => 'Sector B', 'status' => 'active']);
        $person->sectorAssignments()->createMany([
            ['sector_id' => $first->id, 'starts_on' => '2026-01-01'],
            ['sector_id' => $second->id, 'starts_on' => '2026-01-01'],
        ]);
        $resource = DistributionResource::create(['name' => 'Compartido', 'resource_type' => 'pump', 'status' => 'available']);
        $resource->sectors()->attach([$first->id, $second->id]);
        $original = Shift::create(['sector_id' => $first->id, 'responsible_id' => $person->id, 'created_by' => $person->id,
            'starts_at' => '2026-11-18 14:00:00', 'ends_at' => '2026-11-18 15:00:00', 'status' => 'planned']);
        $original->resources()->attach($resource);
        $dispatches = 0;
        Event::listen(ShiftChanged::class, function () use (&$dispatches): void {
            $dispatches++;
        });
        try {
            app(ShiftService::class)->create(['sector_id' => $second->id, 'responsible_id' => $person->id,
                'starts_at' => '2026-11-18 14:00:00', 'ends_at' => '2026-11-18 15:00:00'], [$resource->id], $user);
            $this->fail('Se debía rechazar la reserva conflictiva.');
        } catch (ResourceConflictException) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            $this->assertDatabaseCount('resource_conflict_logs', 1);
            $this->assertDatabaseCount('shifts', 1);
            $this->assertDatabaseCount('shift_resources', 1);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertSame($person->id, ResourceConflictLog::query()->firstOrFail()->attemptedBy->id);
            $this->assertSame(0, $dispatches);
        }
    }

    public function test_resource_validator_requires_an_active_transaction(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->expectException(LogicException::class);
        app(ConflictoRecursoService::class)->assertAvailable(new Collection, new Sector,
            CarbonImmutable::parse('2026-11-18 14:00:00', 'UTC'), CarbonImmutable::parse('2026-11-18 15:00:00', 'UTC'), new User);
    }
}
