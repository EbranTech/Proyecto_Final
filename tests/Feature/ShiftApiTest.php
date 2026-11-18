<?php

namespace Tests\Feature;

use App\Models\CommunityNotification;
use App\Models\Person;
use App\Models\Resource as DistributionResource;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Tests\TestCase;

class ShiftApiTest extends TestCase
{
    use RefreshDatabase;

    private ?int $deniedSectorId = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shifts.timezone' => 'America/Guatemala']);
        Gate::define('view-shifts', fn (User $user): bool => in_array($user->email, ['coordinator@example.test', 'neighbor@example.test'], true));
        Gate::define('manage-shifts', fn (User $user, ?Sector $sector = null): bool => $user->email === 'coordinator@example.test'
            && ($sector === null || $sector->id !== $this->deniedSectorId));
    }

    private function signIn(bool $linked = true): User
    {
        $user = User::factory()->create(['email' => 'coordinator@example.test']);
        if ($linked) {
            $user->setRelation('person', Person::create(['first_name' => 'Actor', 'last_name' => 'Prueba', 'document_number' => 'ACTOR-001', 'status' => 'active']));
        }
        $this->actingAs($user);

        return $user;
    }

    /** @return array{sector: Sector, person: Person, resource: DistributionResource} */
    private function context(string $suffix = 'A'): array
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
    private function payload(array $context, string $starts = '2026-11-18T08:00:00-06:00', string $ends = '2026-11-18T09:00:00-06:00'): array
    {
        return ['sector_id' => $context['sector']->id, 'responsible_id' => $context['person']->id,
            'resource_ids' => [$context['resource']->id], 'starts_at' => $starts, 'ends_at' => $ends, 'title' => 'Turno de prueba'];
    }

    /** @param array{sector: Sector, person: Person, resource: DistributionResource} $context */
    private function existing(array $context, string $status = 'planned', string $starts = '2026-11-18 14:00:00', string $ends = '2026-11-18 15:00:00'): Shift
    {
        $shift = Shift::create(['sector_id' => $context['sector']->id, 'responsible_id' => $context['person']->id,
            'created_by' => $context['person']->id, 'starts_at' => $starts, 'ends_at' => $ends, 'status' => $status, 'notes' => 'Nota interna']);
        $shift->resources()->attach($context['resource']);

        return $shift;
    }

    public function test_guests_cannot_read_or_create_shifts(): void
    {
        $this->getJson('/api/shifts')->assertUnauthorized();
        $this->postJson('/api/shifts', [])->assertUnauthorized();
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_users_without_permissions_cannot_read_or_modify_shifts(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'other@example.test']));
        $context = $this->context();
        $shift = $this->existing($context);
        $this->getJson('/api/shifts')->assertForbidden();
        $this->getJson('/api/shifts/'.$shift->id)->assertForbidden();
        $this->postJson('/api/shifts', $this->payload($context))->assertForbidden();
        $this->patchJson('/api/shifts/'.$shift->id, ['status' => 'cancelled'])->assertForbidden();
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'status' => 'planned']);
    }

    public function test_unverified_users_cannot_read_shifts(): void
    {
        $this->actingAs(User::factory()->unverified()->create(['email' => 'coordinator@example.test']));
        $this->getJson('/api/shifts')->assertForbidden();
    }

    public function test_creates_shift_resources_and_a_pending_notification_with_server_assigned_creator(): void
    {
        $user = $this->signIn();
        $context = $this->context();
        $actor = $user->getRelation('person');
        $response = $this->postJson('/api/shifts', $this->payload($context))->assertCreated()
            ->assertJsonPath('message', 'Turno creado.')->assertJsonPath('data.status', 'planned')
            ->assertJsonPath('data.created_by', $actor->id)->assertJsonPath('data.starts_at', '2026-11-18T14:00:00+00:00')
            ->assertJsonPath('data.ends_at', '2026-11-18T15:00:00+00:00')->assertJsonCount(1, 'data.resources')
            ->assertJsonPath('data.responsible.full_name', 'Responsable A');
        $this->assertDatabaseHas('shifts', ['id' => $response->json('data.id'), 'created_by' => $actor->id, 'starts_at' => '2026-11-18 14:00:00']);
        $this->assertDatabaseCount('shift_resources', 1);
        $this->assertDatabaseHas('notifications', ['person_id' => $context['person']->id, 'shift_id' => $response->json('data.id'), 'channel' => 'in_app', 'status' => 'pending', 'sent_at' => null]);
        $this->assertSame(1, $context['person']->notifications()->count());
    }

    public function test_unlinked_user_is_rejected_even_when_a_person_has_the_same_email(): void
    {
        $this->signIn(false);
        $context = $this->context();
        $context['person']->update(['email' => 'coordinator@example.test']);
        $this->postJson('/api/shifts', $this->payload($context))->assertForbidden();
        $this->assertDatabaseCount('shifts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_creator_cannot_be_spoofed_on_create_or_update(): void
    {
        $this->signIn();
        $context = $this->context();
        $data = $this->payload($context);
        $data['created_by'] = $context['person']->id;
        $this->postJson('/api/shifts', $data)->assertUnprocessable()->assertJsonValidationErrors('created_by');
        $shift = $this->existing($context);
        $this->patchJson('/api/shifts/'.$shift->id, ['created_by' => 999999])->assertUnprocessable()->assertJsonValidationErrors('created_by');
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'created_by' => $context['person']->id]);
    }

    public function test_inactive_creator_cannot_schedule(): void
    {
        $user = $this->signIn();
        $user->getRelation('person')->update(['status' => 'inactive']);
        $this->postJson('/api/shifts', $this->payload($this->context()))->assertForbidden();
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_sector_specific_permission_is_required_to_create(): void
    {
        $this->signIn();
        $context = $this->context();
        $this->deniedSectorId = $context['sector']->id;
        $this->postJson('/api/shifts', $this->payload($context))->assertForbidden();
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_moving_a_shift_requires_permission_for_source_and_destination(): void
    {
        $this->signIn();
        $source = $this->context('A');
        $target = $this->context('B');
        $shift = $this->existing($source);
        foreach ([$source['sector']->id, $target['sector']->id] as $denied) {
            $this->deniedSectorId = $denied;
            $this->patchJson('/api/shifts/'.$shift->id, $this->payload($target))->assertForbidden();
            $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'sector_id' => $source['sector']->id]);
        }
    }

    public function test_validates_required_foreign_keys_resource_list_and_status(): void
    {
        $this->signIn();
        $this->postJson('/api/shifts', [])->assertUnprocessable()->assertJsonValidationErrors(['sector_id', 'responsible_id', 'resource_ids', 'starts_at', 'ends_at']);
        $data = $this->payload($this->context());
        $data['sector_id'] = 999999;
        $data['responsible_id'] = 999999;
        $data['resource_ids'] = [999999];
        $data['status'] = 'unknown';
        $this->postJson('/api/shifts', $data)->assertUnprocessable()->assertJsonValidationErrors(['sector_id', 'responsible_id', 'resource_ids.0', 'status']);
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_rejects_duplicate_empty_or_non_list_resource_ids(): void
    {
        $this->signIn();
        $context = $this->context();
        foreach ([[], [$context['resource']->id, $context['resource']->id], ['first' => $context['resource']->id]] as $ids) {
            $data = $this->payload($context);
            $data['resource_ids'] = $ids;
            $this->postJson('/api/shifts', $data)->assertUnprocessable();
        }
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_dates_require_explicit_timezone_valid_calendar_date_and_second_precision(): void
    {
        $this->signIn();
        $context = $this->context();
        foreach (['2026-11-18 08:00:00', '2026-02-30T08:00:00-06:00', '2026-11-18T08:00:00.123-06:00'] as $bad) {
            $this->postJson('/api/shifts', $this->payload($context, $bad))->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        }
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_accepts_utc_z_and_zero_milliseconds_from_a_browser(): void
    {
        $this->signIn();
        $this->postJson('/api/shifts', $this->payload($this->context(), '2026-11-18T14:00:00.000Z', '2026-11-18T15:00:00Z'))
            ->assertCreated()->assertJsonPath('data.starts_at', '2026-11-18T14:00:00+00:00');
    }

    public function test_end_must_be_after_start_in_actual_time_even_with_different_offsets(): void
    {
        $this->signIn();
        $context = $this->context();
        foreach (['2026-11-18T08:00:00-06:00', '2026-11-18T07:59:59-06:00', '2026-11-18T13:59:59Z'] as $end) {
            $this->postJson('/api/shifts', $this->payload($context, '2026-11-18T08:00:00-06:00', $end))
                ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        }
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_blocks_all_overlap_shapes_in_the_same_sector(): void
    {
        $this->signIn();
        $context = $this->context();
        $existing = $this->existing($context);
        foreach ([['08:15:00', '08:45:00'], ['07:30:00', '09:30:00'], ['07:30:00', '08:30:00'], ['08:30:00', '09:30:00'], ['08:00:00', '09:00:00']] as [$start, $end]) {
            $this->postJson('/api/shifts', $this->payload($context, '2026-11-18T'.$start.'-06:00', '2026-11-18T'.$end.'-06:00'))
                ->assertConflict()->assertJsonPath('conflict.shift_id', $existing->id)->assertJsonStructure(['message', 'conflict' => ['sector_id', 'starts_at', 'ends_at']]);
        }
        $this->assertDatabaseCount('shifts', 1);
        $this->assertDatabaseCount('shift_resources', 1);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_touching_boundaries_are_allowed_before_and_after_an_existing_shift(): void
    {
        $this->signIn();
        $context = $this->context();
        $this->existing($context);
        $this->postJson('/api/shifts', $this->payload($context, '2026-11-18T07:00:00-06:00', '2026-11-18T08:00:00-06:00'))->assertCreated();
        $this->postJson('/api/shifts', $this->payload($context, '2026-11-18T09:00:00-06:00', '2026-11-18T10:00:00-06:00'))->assertCreated();
        $this->assertDatabaseCount('shifts', 3);
    }

    public function test_planned_in_progress_and_completed_shifts_reserve_their_sector_interval(): void
    {
        $this->signIn();
        foreach (['planned', 'in_progress', 'completed'] as $status) {
            $context = $this->context($status);
            $this->existing($context, $status);
            $this->postJson('/api/shifts', $this->payload($context))->assertConflict();
        }
    }

    public function test_cancelled_shift_does_not_reserve_the_interval(): void
    {
        $this->signIn();
        $context = $this->context();
        $this->existing($context, 'cancelled');
        $this->postJson('/api/shifts', $this->payload($context))->assertCreated();
        $this->assertDatabaseCount('shifts', 2);
    }

    public function test_different_sectors_with_different_resources_can_share_a_time_slot(): void
    {
        $this->signIn();
        $this->existing($this->context('A'));
        $this->postJson('/api/shifts', $this->payload($this->context('B')))->assertCreated();
    }

    public function test_requires_an_active_sector_and_responsible(): void
    {
        $this->signIn();
        $context = $this->context();
        $context['sector']->update(['status' => 'inactive']);
        $this->postJson('/api/shifts', $this->payload($context))->assertUnprocessable()->assertJsonValidationErrors('sector_id');
        $context['sector']->update(['status' => 'active']);
        $context['person']->update(['status' => 'inactive']);
        $this->postJson('/api/shifts', $this->payload($context))->assertUnprocessable()->assertJsonValidationErrors('responsible_id');
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_responsible_must_have_an_assignment_covering_the_shift(): void
    {
        $this->signIn();
        $context = $this->context();
        $period = $context['person']->sectorAssignments()->firstOrFail();
        $period->update(['ends_on' => '2026-11-17']);
        $this->postJson('/api/shifts', $this->payload($context))->assertUnprocessable()->assertJsonValidationErrors('responsible_id');
        $period->update(['starts_on' => '2026-11-19', 'ends_on' => null]);
        $this->postJson('/api/shifts', $this->payload($context))->assertUnprocessable()->assertJsonValidationErrors('responsible_id');
        $period->delete();
        $this->postJson('/api/shifts', $this->payload($context))->assertUnprocessable()->assertJsonValidationErrors('responsible_id');
    }

    public function test_adjacent_assignment_periods_cover_a_shift_crossing_local_midnight(): void
    {
        $this->signIn();
        $context = $this->context();
        $context['person']->sectorAssignments()->firstOrFail()->update(['ends_on' => '2026-11-18']);
        $context['person']->sectorAssignments()->create(['sector_id' => $context['sector']->id, 'starts_on' => '2026-11-19']);
        $this->postJson('/api/shifts', $this->payload($context, '2026-11-18T23:00:00-06:00', '2026-11-19T01:00:00-06:00'))->assertCreated();
    }

    public function test_an_assignment_gap_cannot_be_hidden_by_a_later_period(): void
    {
        $this->signIn();
        $context = $this->context();
        $context['person']->sectorAssignments()->firstOrFail()->update(['ends_on' => '2026-11-18']);
        $context['person']->sectorAssignments()->create(['sector_id' => $context['sector']->id, 'starts_on' => '2026-11-20']);
        $this->postJson('/api/shifts', $this->payload($context, '2026-11-18T23:00:00-06:00', '2026-11-19T01:00:00-06:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('responsible_id');
    }

    public function test_an_end_exactly_at_midnight_does_not_require_the_next_assignment_day(): void
    {
        $this->signIn();
        $context = $this->context();
        $context['person']->sectorAssignments()->firstOrFail()->update(['ends_on' => '2026-11-18']);
        $this->postJson('/api/shifts', $this->payload($context, '2026-11-18T23:00:00-06:00', '2026-11-19T00:00:00-06:00'))->assertCreated();
    }

    public function test_resources_must_be_available_and_associated_to_the_sector(): void
    {
        $this->signIn();
        $context = $this->context();
        $context['resource']->sectors()->detach();
        $this->postJson('/api/shifts', $this->payload($context))->assertUnprocessable()->assertJsonValidationErrors('resource_ids');
        $context['resource']->sectors()->attach($context['sector']);
        foreach (['maintenance', 'inactive'] as $status) {
            $context['resource']->update(['status' => $status]);
            $this->postJson('/api/shifts', $this->payload($context))->assertUnprocessable()->assertJsonValidationErrors('resource_ids');
        }
        $this->assertDatabaseCount('shifts', 0);
    }

    public function test_creation_can_use_multiple_resources(): void
    {
        $this->signIn();
        $context = $this->context();
        $other = DistributionResource::create(['name' => 'Camión', 'resource_type' => 'truck', 'status' => 'available']);
        $other->sectors()->attach($context['sector']);
        $payload = $this->payload($context);
        $payload['resource_ids'][] = $other->id;
        $this->postJson('/api/shifts', $payload)->assertCreated()->assertJsonCount(2, 'data.resources');
        $this->assertDatabaseCount('shift_resources', 2);
    }

    public function test_viewers_can_read_schedules_but_not_modify_them_or_see_private_person_fields(): void
    {
        $context = $this->context();
        $context['person']->update(['email' => 'private@example.test', 'phone' => '5555']);
        $shift = $this->existing($context);
        $this->actingAs(User::factory()->create(['email' => 'neighbor@example.test']));
        $this->getJson('/api/shifts/'.$shift->id)->assertOk()->assertJsonPath('data.responsible.full_name', 'Responsable A')
            ->assertJsonMissingPath('data.responsible.document_number')->assertJsonMissingPath('data.responsible.email')
            ->assertJsonMissingPath('data.responsible.phone')->assertJsonMissingPath('data.notes')->assertJsonMissingPath('data.created_by');
        $this->postJson('/api/shifts', $this->payload($context))->assertForbidden();
        $this->patchJson('/api/shifts/'.$shift->id, ['status' => 'cancelled'])->assertForbidden();
    }

    public function test_private_fields_respect_sector_scoped_management_permission(): void
    {
        $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context);
        $this->deniedSectorId = $context['sector']->id;
        $this->getJson('/api/shifts/'.$shift->id)->assertOk()->assertJsonMissingPath('data.notes')->assertJsonMissingPath('data.created_by');
    }

    public function test_date_and_range_filters_use_local_days_and_include_cross_midnight_shifts(): void
    {
        $this->signIn();
        $context = $this->context('A');
        $shift = $this->existing($context, 'planned', '2026-11-19 05:30:00', '2026-11-19 06:30:00');
        $this->existing($this->context('B'));
        foreach (['2026-11-18', '2026-11-19'] as $day) {
            $this->getJson('/api/shifts?sector_id='.$context['sector']->id.'&date='.$day)->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shift->id);
        }
        $this->getJson('/api/shifts?sector_id='.$context['sector']->id.'&date=2026-11-20')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/shifts?sector_id='.$context['sector']->id.'&from=2026-11-18&to=2026-11-19&status=planned')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_listing_is_paginated_and_missing_shifts_return_404(): void
    {
        $this->signIn();
        $context = $this->context();
        $this->existing($context);
        $second = $this->existing($context, 'in_progress', '2026-11-18 15:00:00', '2026-11-18 16:00:00');
        $this->existing($context, 'completed', '2026-11-18 16:00:00', '2026-11-18 17:00:00');
        $this->getJson('/api/shifts?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('meta.total', 3)->assertJsonStructure(['links', 'meta']);
        $this->getJson('/api/shifts/999999')->assertNotFound();
        $this->patchJson('/api/shifts/999999', ['status' => 'cancelled'])->assertNotFound();
    }

    public function test_invalid_filters_and_mixed_date_modes_are_rejected(): void
    {
        $this->signIn();
        $this->getJson('/api/shifts?sector_id=999999&status=unknown&date=not-a-date&page=0&per_page=101')
            ->assertUnprocessable()->assertJsonValidationErrors(['sector_id', 'status', 'date', 'page', 'per_page']);
        $this->getJson('/api/shifts?from=2026-11-18')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/shifts?from=2026-11-19&to=2026-11-18')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/shifts?date=2026-11-18&from=2026-11-18&to=2026-11-19')->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_partial_metadata_updates_preserve_creator_resources_and_do_not_queue_duplicate_notices(): void
    {
        $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context);
        $this->patchJson('/api/shifts/'.$shift->id, ['title' => 'Nuevo titulo', 'notes' => null])->assertOk()
            ->assertJsonPath('data.created_by', $shift->created_by)->assertJsonPath('data.resource_ids', [$context['resource']->id]);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('shift_resources', 1);
    }

    public function test_update_ignores_itself_when_the_interval_does_not_change(): void
    {
        $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context);
        $this->patchJson('/api/shifts/'.$shift->id, $this->payload($context))->assertOk();
        $this->assertDatabaseCount('shifts', 1);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_partial_time_changes_validate_against_the_stored_other_endpoint(): void
    {
        $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context);
        $this->patchJson('/api/shifts/'.$shift->id, ['ends_at' => '2026-11-18T08:00:00-06:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->patchJson('/api/shifts/'.$shift->id, ['starts_at' => '2026-11-18T09:00:00-06:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'ends_at' => '2026-11-18 15:00:00']);
    }

    public function test_update_overlap_preserves_the_shift_and_its_resources(): void
    {
        $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context);
        $other = $this->existing($context, 'planned', '2026-11-18 15:00:00', '2026-11-18 16:00:00');
        $this->patchJson('/api/shifts/'.$shift->id, ['ends_at' => '2026-11-18T09:30:00-06:00'])
            ->assertConflict()->assertJsonPath('conflict.shift_id', $other->id);
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'ends_at' => '2026-11-18 15:00:00']);
        $this->assertDatabaseCount('shift_resources', 2);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_cancellation_and_completion_are_possible_after_operational_entities_become_inactive(): void
    {
        $this->signIn();
        foreach (['cancelled', 'completed'] as $status) {
            $context = $this->context($status);
            $shift = $this->existing($context);
            $context['sector']->update(['status' => 'inactive']);
            $context['person']->update(['status' => 'inactive']);
            $context['resource']->update(['status' => 'maintenance']);
            $this->patchJson('/api/shifts/'.$shift->id, ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
        }
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_reactivating_a_cancelled_shift_rechecks_overlap(): void
    {
        $this->signIn();
        $context = $this->context();
        $cancelled = $this->existing($context, 'cancelled');
        $this->existing($context);
        $this->patchJson('/api/shifts/'.$cancelled->id, ['status' => 'planned'])->assertConflict();
        $this->assertDatabaseHas('shifts', ['id' => $cancelled->id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_reassignment_notifies_new_and_previous_responsibles(): void
    {
        $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context);
        $new = Person::create(['first_name' => 'Otra', 'last_name' => 'Persona', 'document_number' => 'OTRA', 'status' => 'active']);
        $new->sectorAssignments()->create(['sector_id' => $context['sector']->id, 'starts_on' => '2026-01-01']);
        $this->patchJson('/api/shifts/'.$shift->id, ['responsible_id' => $new->id])->assertOk()->assertJsonPath('data.responsible_id', $new->id);
        $this->assertDatabaseHas('notifications', ['person_id' => $new->id, 'shift_id' => $shift->id, 'status' => 'pending']);
        $this->assertDatabaseHas('notifications', ['person_id' => $context['person']->id, 'shift_id' => $shift->id, 'status' => 'pending']);
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_failed_notification_record_creation_rolls_back_shift_and_resource_links(): void
    {
        $user = $this->signIn();
        $context = $this->context();
        $data = $this->payload($context);
        unset($data['resource_ids']);
        $data['starts_at'] = '2026-11-18 14:00:00';
        $data['ends_at'] = '2026-11-18 15:00:00';
        CommunityNotification::creating(static function (): void {
            throw new RuntimeException('Fallo de prueba');
        });
        try {
            app(ShiftService::class)->create($data, [$context['resource']->id], $user);
            $this->fail('La notificación debía fallar.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Fallo de prueba', $exception->getMessage());
            $this->assertDatabaseCount('shifts', 0);
            $this->assertDatabaseCount('shift_resources', 0);
            $this->assertDatabaseCount('notifications', 0);
        } finally {
            CommunityNotification::flushEventListeners();
        }
    }

    public function test_failed_notification_during_reschedule_restores_times_and_previous_resources(): void
    {
        $user = $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context);
        $new = DistributionResource::create(['name' => 'Otra bomba', 'resource_type' => 'pump', 'status' => 'available']);
        $new->sectors()->attach($context['sector']);
        CommunityNotification::creating(static function (): void {
            throw new RuntimeException('Fallo de prueba');
        });
        try {
            app(ShiftService::class)->update($shift, ['ends_at' => '2026-11-18 16:00:00'], [$new->id], $user);
            $this->fail('La notificación debía fallar.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Fallo de prueba', $exception->getMessage());
            $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'ends_at' => '2026-11-18 15:00:00']);
            $this->assertDatabaseHas('shift_resources', ['shift_id' => $shift->id, 'resource_id' => $context['resource']->id]);
            $this->assertDatabaseMissing('shift_resources', ['shift_id' => $shift->id, 'resource_id' => $new->id]);
        } finally {
            CommunityNotification::flushEventListeners();
        }
    }

    public function test_cancelled_creation_still_requires_eligible_responsible_and_resources(): void
    {
        $this->signIn();
        $context = $this->context();
        $data = $this->payload($context);
        $data['status'] = 'cancelled';
        $context['person']->sectorAssignments()->delete();
        $this->postJson('/api/shifts', $data)->assertUnprocessable()->assertJsonValidationErrors('responsible_id');
        $context['person']->sectorAssignments()->create(['sector_id' => $context['sector']->id, 'starts_on' => '2026-01-01']);
        $context['resource']->sectors()->detach();
        $this->postJson('/api/shifts', $data)->assertUnprocessable()->assertJsonValidationErrors('resource_ids');
        $this->assertDatabaseCount('shifts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_cancelled_shift_cannot_be_reassigned_to_unrelated_entities(): void
    {
        $this->signIn();
        $context = $this->context();
        $shift = $this->existing($context, 'cancelled');
        $person = Person::create(['first_name' => 'Vecino', 'last_name' => 'Sin sector', 'document_number' => 'NO-ASIGNADO', 'status' => 'active']);
        $resource = DistributionResource::create(['name' => 'Sin sector', 'resource_type' => 'pump', 'status' => 'available']);
        $this->patchJson('/api/shifts/'.$shift->id, ['responsible_id' => $person->id])->assertUnprocessable()->assertJsonValidationErrors('responsible_id');
        $this->patchJson('/api/shifts/'.$shift->id, ['resource_ids' => [$resource->id]])->assertUnprocessable()->assertJsonValidationErrors('resource_ids');
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'responsible_id' => $context['person']->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('shift_resources', ['shift_id' => $shift->id, 'resource_id' => $context['resource']->id]);
    }

    public function test_valid_cancelled_creation_does_not_reserve_an_already_booked_slot(): void
    {
        $this->signIn();
        $context = $this->context();
        $this->existing($context);
        $data = $this->payload($context);
        $data['status'] = 'cancelled';
        $this->postJson('/api/shifts', $data)->assertCreated()->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseCount('shifts', 2);
    }
}
