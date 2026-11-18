<?php

namespace Tests\Feature;

use App\Events\ShiftChanged;
use App\Models\Person;
use App\Models\Resource as DistributionResource;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ShiftNotificationEventTest extends TestCase
{
    use DatabaseMigrations;

    /** @return array{user: User, data: array<string, mixed>, resource: DistributionResource} */
    private function fixture(): array
    {
        Gate::define('manage-shifts', fn (User $user, ?Sector $sector = null): bool => true);
        $person = Person::create(['first_name' => 'Persona', 'last_name' => 'Evento', 'document_number' => 'EVENT-001', 'status' => 'active']);
        $user = User::factory()->create();
        $user->setRelation('person', $person);
        $sector = Sector::create(['name' => 'Sector Eventos', 'status' => 'active']);
        $person->sectorAssignments()->create(['sector_id' => $sector->id, 'starts_on' => '2026-01-01']);
        $resource = DistributionResource::create(['name' => 'Bomba Eventos', 'resource_type' => 'pump', 'status' => 'available']);
        $resource->sectors()->attach($sector);
        $data = ['sector_id' => $sector->id, 'responsible_id' => $person->id, 'starts_at' => '2026-11-18 14:00:00', 'ends_at' => '2026-11-18 15:00:00'];

        return compact('user', 'data', 'resource');
    }

    public function test_delivery_hook_runs_after_commit_with_persisted_notification_ids(): void
    {
        $fixture = $this->fixture();
        $level = null;
        $notifications = [];
        Event::listen(ShiftChanged::class, function (ShiftChanged $event) use (&$level, &$notifications): void {
            $level = DB::transactionLevel();
            $notifications = $event->notificationIds;
        });
        $shift = app(ShiftService::class)->create($fixture['data'], [$fixture['resource']->id], $fixture['user']);
        $this->assertSame(0, $level);
        $this->assertCount(1, $notifications);
        $this->assertDatabaseHas('notifications', ['id' => $notifications[0], 'shift_id' => $shift->id, 'status' => 'pending']);
    }

    public function test_outer_rollback_discards_the_event_and_all_schedule_records(): void
    {
        $fixture = $this->fixture();
        $dispatches = 0;
        Event::listen(ShiftChanged::class, function () use (&$dispatches): void {
            $dispatches++;
        });
        DB::beginTransaction();
        try {
            app(ShiftService::class)->create($fixture['data'], [$fixture['resource']->id], $fixture['user']);
            $this->assertSame(0, $dispatches);
            $this->assertSame(1, Shift::query()->count());
            DB::rollBack();
            $this->assertSame(0, $dispatches);
            $this->assertDatabaseCount('shifts', 0);
            $this->assertDatabaseCount('shift_resources', 0);
            $this->assertDatabaseCount('notifications', 0);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }
}
