<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Resource as DistributionResource;
use App\Models\ResourceConflictLog;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\TestCase;

class ResourceConflictApiTest extends TestCase
{
    use RefreshDatabase;

    private ?int $deniedSector = null;

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('manage-shifts', fn (User $user, ?Sector $sector = null): bool => $user->email === 'coordinator@example.test'
            && ($sector === null || $sector->id !== $this->deniedSector));
        Gate::define('view-shifts', fn (User $user): bool => $user->email === 'coordinator@example.test');
    }

    private function signIn(bool $linked = true): User
    {
        $user = User::factory()->create(['email' => 'coordinator@example.test']);
        if ($linked) {
            $user->setRelation('person', Person::create(['first_name' => 'Actor', 'last_name' => 'Auditoria', 'document_number' => 'ACTOR', 'status' => 'active']));
        }
        $this->actingAs($user);

        return $user;
    }

    /** @return array{sector: Sector, person: Person, resource: DistributionResource} */
    private function context(string $suffix): array
    {
        $sector = Sector::create(['name' => 'Sector '.$suffix, 'status' => 'active']);
        $person = Person::create(['first_name' => 'Responsable', 'last_name' => $suffix, 'document_number' => 'RESP-'.$suffix, 'status' => 'active']);
        $person->sectorAssignments()->create(['sector_id' => $sector->id, 'starts_on' => '2026-01-01']);
        $resource = DistributionResource::create(['name' => 'Bomba '.$suffix, 'resource_type' => 'pump', 'status' => 'available']);
        $resource->sectors()->attach($sector);

        return compact('sector', 'person', 'resource');
    }

    /** @param array{sector: Sector, person: Person, resource: DistributionResource} $context
     * @return array<string, mixed>
     */
    private function payload(array $context, string $start = '08:00:00', string $end = '09:00:00'): array
    {
        return ['sector_id' => $context['sector']->id, 'responsible_id' => $context['person']->id, 'resource_ids' => [$context['resource']->id],
            'starts_at' => '2026-11-18T'.$start.'-06:00', 'ends_at' => '2026-11-18T'.$end.'-06:00'];
    }

    /** @param array{sector: Sector, person: Person, resource: DistributionResource} $context */
    private function existing(array $context, string $status = 'planned', string $start = '14:00:00', string $end = '15:00:00'): Shift
    {
        $shift = Shift::create(['sector_id' => $context['sector']->id, 'responsible_id' => $context['person']->id, 'created_by' => $context['person']->id,
            'starts_at' => '2026-11-18 '.$start, 'ends_at' => '2026-11-18 '.$end, 'status' => $status, 'title' => 'Original']);
        $shift->resources()->attach($context['resource']);

        return $shift;
    }

    /** @return array{0: array{sector: Sector, person: Person, resource: DistributionResource}, 1: array{sector: Sector, person: Person, resource: DistributionResource}} */
    private function shared(string $suffix = ''): array
    {
        $first = $this->context('A'.$suffix);
        $second = $this->context('B'.$suffix);
        $first['resource']->sectors()->attach($second['sector']);
        $second['resource'] = $first['resource'];

        return [$first, $second];
    }

    public function test_cross_sector_conflict_returns_resource_sector_and_times_and_records_authenticated_actor(): void
    {
        $user = $this->signIn();
        [$first, $second] = $this->shared();
        $existing = $this->existing($first);
        $this->postJson('/api/shifts', $this->payload($second))->assertConflict()
            ->assertJsonPath('type', 'resource_conflict')->assertJsonPath('conflict.resource_id', $first['resource']->id)
            ->assertJsonPath('conflict.resource_name', 'Bomba A')->assertJsonPath('conflict.sector_name', 'Sector A')
            ->assertJsonPath('conflict.shift_id', $existing->id)->assertJsonPath('conflict.starts_at', '2026-11-18T14:00:00+00:00');
        $actor = $user->getRelation('person');
        $this->assertDatabaseHas('resource_conflict_logs', ['attempted_by' => $actor->id, 'resource_id' => $first['resource']->id,
            'sector_id' => $second['sector']->id, 'requested_starts_at' => '2026-11-18 14:00:00', 'requested_ends_at' => '2026-11-18 15:00:00']);
        $snapshot = json_decode(ResourceConflictLog::query()->firstOrFail()->getAttribute('conflict_description'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('create', $snapshot['action']);
        $this->assertSame('Sector A', $snapshot['conflict']['sector_name']);
        $this->assertSame('Sector B', $snapshot['requested_sector_name']);
        $this->assertSame(1, $actor->resourceConflictLogs()->count());
        $this->assertSame(1, $second['sector']->resourceConflictLogs()->count());
        $this->assertSame(1, $first['resource']->conflictLogs()->count());
        $this->assertDatabaseCount('shifts', 1);
        $this->assertDatabaseCount('shift_resources', 1);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_all_overlap_shapes_are_rejected_and_each_attempt_is_logged(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first);
        foreach ([['08:15:00', '08:45:00'], ['07:30:00', '09:30:00'], ['07:30:00', '08:30:00'], ['08:30:00', '09:30:00'], ['08:00:00', '09:00:00']] as [$start, $end]) {
            $this->postJson('/api/shifts', $this->payload($second, $start, $end))->assertConflict()->assertJsonPath('type', 'resource_conflict');
        }
        $this->assertDatabaseCount('resource_conflict_logs', 5);
        $this->assertDatabaseCount('shifts', 1);
    }

    public function test_touching_resource_time_boundaries_are_allowed(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first);
        $this->postJson('/api/shifts', $this->payload($second, '07:00:00', '08:00:00'))->assertCreated();
        $this->postJson('/api/shifts', $this->payload($second, '09:00:00', '10:00:00'))->assertCreated();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
        $this->assertDatabaseCount('shifts', 3);
    }

    public function test_conflict_detection_compares_utc_instants_not_the_supplied_offsets(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first);
        $data = $this->payload($second);
        $data['starts_at'] = '2026-11-18T14:30:00Z';
        $data['ends_at'] = '2026-11-18T15:30:00Z';
        $this->postJson('/api/shifts', $data)->assertConflict();
        $this->assertDatabaseHas('resource_conflict_logs', ['requested_starts_at' => '2026-11-18 14:30:00']);
    }

    public function test_distinct_resources_can_be_used_at_the_same_time_in_distinct_sectors(): void
    {
        $this->signIn();
        $this->existing($this->context('A'));
        $this->postJson('/api/shifts', $this->payload($this->context('B')))->assertCreated();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
    }

    public function test_every_selected_resource_is_checked_even_when_the_first_one_is_free(): void
    {
        $this->signIn();
        $first = $this->context('A');
        $second = $this->context('B');
        $first['resource']->sectors()->attach($second['sector']);
        $this->existing($first);
        $data = $this->payload($second);
        $data['resource_ids'] = [$second['resource']->id, $first['resource']->id];
        $this->postJson('/api/shifts', $data)->assertConflict()->assertJsonPath('conflict.resource_id', $first['resource']->id);
        $this->assertDatabaseCount('shift_resources', 1);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_multiple_conflicts_report_a_deterministic_first_conflict_and_one_audit_per_attempt(): void
    {
        $this->signIn();
        $first = $this->context('A');
        $second = $this->context('B');
        $first['resource']->sectors()->attach($second['sector']);
        $second['resource']->sectors()->attach($first['sector']);
        $existing = $this->existing($first);
        $existing->resources()->attach($second['resource']);
        $data = $this->payload($second);
        $data['resource_ids'] = [$second['resource']->id, $first['resource']->id];
        $this->postJson('/api/shifts', $data)->assertConflict()->assertJsonPath('conflict.resource_id', $first['resource']->id);
        $this->assertDatabaseCount('resource_conflict_logs', 1);
    }

    public function test_planned_in_progress_and_completed_reservations_block_the_resource(): void
    {
        $this->signIn();
        foreach (['planned', 'in_progress', 'completed'] as $status) {
            [$first, $second] = $this->shared($status);
            $this->existing($first, $status);
            $this->postJson('/api/shifts', $this->payload($second))->assertConflict();
        }
        $this->assertDatabaseCount('resource_conflict_logs', 3);
    }

    public function test_cancelled_reservations_do_not_block_resources(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first, 'cancelled');
        $this->postJson('/api/shifts', $this->payload($second))->assertCreated();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
    }

    public function test_creating_a_cancelled_shift_does_not_reserve_an_occupied_resource(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first);
        $data = $this->payload($second);
        $data['status'] = 'cancelled';
        $this->postJson('/api/shifts', $data)->assertCreated();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
    }

    public function test_reschedule_conflict_preserves_old_times_resources_and_notifications(): void
    {
        $user = $this->signIn();
        [$first, $second] = $this->shared();
        $occupied = $this->existing($first);
        $target = $this->existing($second, 'planned', '16:00:00', '17:00:00');
        $this->patchJson('/api/shifts/'.$target->id, ['starts_at' => '2026-11-18T08:30:00-06:00', 'ends_at' => '2026-11-18T09:30:00-06:00'])
            ->assertConflict()->assertJsonPath('conflict.shift_id', $occupied->id);
        $this->assertDatabaseHas('shifts', ['id' => $target->id, 'starts_at' => '2026-11-18 16:00:00', 'ends_at' => '2026-11-18 17:00:00']);
        $this->assertDatabaseCount('shift_resources', 2);
        $this->assertDatabaseCount('notifications', 0);
        $log = ResourceConflictLog::query()->firstOrFail();
        $this->assertSame($user->getRelation('person')->id, $log->getAttribute('attempted_by'));
        $snapshot = json_decode($log->getAttribute('conflict_description'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('update', $snapshot['action']);
        $this->assertSame($target->id, $snapshot['attempted_shift_id']);
    }

    public function test_replacing_resources_rejects_an_occupied_resource_without_detaching_the_old_one(): void
    {
        $this->signIn();
        $first = $this->context('A');
        $second = $this->context('B');
        $first['resource']->sectors()->attach($second['sector']);
        $this->existing($first);
        $target = $this->existing($second);
        $this->patchJson('/api/shifts/'.$target->id, ['resource_ids' => [$first['resource']->id]])->assertConflict();
        $this->assertDatabaseHas('shift_resources', ['shift_id' => $target->id, 'resource_id' => $second['resource']->id]);
        $this->assertDatabaseMissing('shift_resources', ['shift_id' => $target->id, 'resource_id' => $first['resource']->id]);
    }

    public function test_moving_to_another_sector_logs_the_requested_destination_not_the_old_sector(): void
    {
        $this->signIn();
        $first = $this->context('A');
        $second = $this->context('B');
        $third = $this->context('C');
        $first['resource']->sectors()->attach($third['sector']);
        $this->existing($first);
        $target = $this->existing($second);
        $data = $this->payload($third);
        $data['resource_ids'] = [$first['resource']->id];
        $this->patchJson('/api/shifts/'.$target->id, $data)->assertConflict();
        $this->assertDatabaseHas('resource_conflict_logs', ['sector_id' => $third['sector']->id]);
        $this->assertDatabaseHas('shifts', ['id' => $target->id, 'sector_id' => $second['sector']->id]);
    }

    public function test_editing_a_shift_excludes_its_own_resource_reservations(): void
    {
        $this->signIn();
        $context = $this->context('A');
        $target = $this->existing($context);
        $this->patchJson('/api/shifts/'.$target->id, $this->payload($context))->assertOk();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_successful_resource_replacement_releases_the_previous_resource(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $target = $this->existing($first);
        $replacement = DistributionResource::create(['name' => 'Otra bomba', 'resource_type' => 'pump', 'status' => 'available']);
        $replacement->sectors()->attach($first['sector']);
        $this->patchJson('/api/shifts/'.$target->id, ['resource_ids' => [$replacement->id]])->assertOk();
        $this->postJson('/api/shifts', $this->payload($second))->assertCreated();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
    }

    public function test_cancellation_releases_a_resource_and_reactivation_rechecks_it(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $target = $this->existing($first);
        $this->patchJson('/api/shifts/'.$target->id, ['status' => 'cancelled'])->assertOk();
        $this->postJson('/api/shifts', $this->payload($second))->assertCreated();
        $this->patchJson('/api/shifts/'.$target->id, ['status' => 'planned'])->assertConflict();
        $this->assertDatabaseHas('shifts', ['id' => $target->id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('resource_conflict_logs', 1);
    }

    public function test_even_metadata_edits_detect_a_legacy_conflicting_reservation(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first);
        $target = $this->existing($second);
        $this->patchJson('/api/shifts/'.$target->id, ['title' => 'No debe guardarse'])->assertConflict();
        $this->assertDatabaseHas('shifts', ['id' => $target->id, 'title' => 'Original']);
        $this->assertDatabaseCount('resource_conflict_logs', 1);
    }

    public function test_unauthorized_or_invalid_requests_do_not_generate_resource_conflict_audits(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first);
        $this->deniedSector = $second['sector']->id;
        $this->postJson('/api/shifts', $this->payload($second))->assertForbidden();
        $this->deniedSector = null;
        $second['resource']->update(['status' => 'maintenance']);
        $this->postJson('/api/shifts', $this->payload($second))->assertUnprocessable();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
    }

    public function test_a_missing_actor_link_does_not_forge_the_original_creator_for_the_audit(): void
    {
        $this->signIn(false);
        [$first, $second] = $this->shared();
        $this->existing($first);
        $target = $this->existing($second);
        $this->patchJson('/api/shifts/'.$target->id, ['title' => 'No guardar'])->assertForbidden();
        $this->assertDatabaseCount('resource_conflict_logs', 0);
        $this->assertDatabaseHas('shifts', ['id' => $target->id, 'title' => 'Original']);
    }

    public function test_same_sector_resource_conflicts_are_logged_with_compatible_conflict_fields(): void
    {
        $this->signIn();
        $context = $this->context('A');
        $existing = $this->existing($context);
        $this->postJson('/api/shifts', $this->payload($context))->assertConflict()->assertJsonPath('type', 'resource_conflict')
            ->assertJsonPath('conflict.shift_id', $existing->id)->assertJsonPath('conflict.sector_id', $context['sector']->id);
        $this->assertDatabaseCount('resource_conflict_logs', 1);
    }

    public function test_sector_overlap_with_distinct_resources_keeps_the_hu06_rule(): void
    {
        $this->signIn();
        $context = $this->context('A');
        $existing = $this->existing($context);
        $other = DistributionResource::create(['name' => 'Distinta', 'resource_type' => 'pump', 'status' => 'available']);
        $other->sectors()->attach($context['sector']);
        $data = $this->payload($context);
        $data['resource_ids'] = [$other->id];
        $this->postJson('/api/shifts', $data)->assertConflict()->assertJsonPath('conflict.shift_id', $existing->id)
            ->assertJsonPath('message', 'El sector ya tiene un turno en ese horario.');
        $this->assertDatabaseCount('resource_conflict_logs', 0);
    }

    public function test_audit_database_failure_keeps_the_rejection_and_application_log(): void
    {
        $this->signIn();
        [$first, $second] = $this->shared();
        $this->existing($first);
        Log::spy();
        ResourceConflictLog::creating(static function (): void {
            throw new QueryException('sqlite', 'insert into resource_conflict_logs', [], new PDOException('Fallo de auditoria simulado'));
        });
        try {
            $this->postJson('/api/shifts', $this->payload($second))->assertConflict();
            Log::shouldHaveReceived('warning')->once();
            Log::shouldHaveReceived('error')->once();
            $this->assertDatabaseCount('shifts', 1);
            $this->assertDatabaseCount('resource_conflict_logs', 0);
            $this->assertDatabaseCount('notifications', 0);
        } finally {
            ResourceConflictLog::flushEventListeners();
        }
    }
}
