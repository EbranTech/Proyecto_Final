<?php

namespace Tests\Feature;

use App\Models\Resource;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use App\Services\ResourceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ResourceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('manage-resources', fn (User $user): bool => $user->email === 'coordinator@example.test');
    }

    private function signIn(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'coordinator@example.test']));
    }

    private function resource(string $name = 'Bomba Norte', string $type = 'pump', string $status = 'available'): Resource
    {
        return Resource::create(['name' => $name, 'resource_type' => $type, 'status' => $status]);
    }

    private function sector(string $name = 'Sector Centro'): Sector
    {
        return Sector::create(['name' => $name, 'status' => 'active']);
    }

    private function assignShift(Resource $resource, string $status): Shift
    {
        $sector = $this->sector('Sector '.$resource->id);
        $resource->sectors()->attach($sector);
        $person = DB::table('people')->insertGetId([
            'first_name' => 'Persona', 'last_name' => 'Prueba',
            'document_number' => 'HU04-'.$resource->id,
        ]);
        $shift = $sector->shifts()->create([
            'responsible_id' => $person, 'created_by' => $person,
            'starts_at' => '2026-11-17 08:00:00', 'ends_at' => '2026-11-17 09:00:00',
            'status' => $status,
        ]);
        $shift->resources()->attach($resource);

        return $shift;
    }

    public function test_guests_cannot_list_or_create_resources(): void
    {
        $this->getJson('/api/resources')->assertUnauthorized();
        $this->postJson('/api/resources', ['name' => 'Bomba', 'resource_type' => 'pump', 'status' => 'available'])->assertUnauthorized();
        $this->assertDatabaseCount('resources', 0);
    }

    public function test_users_without_permission_cannot_read_or_modify_resources(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'neighbor@example.test']));
        $resource = $this->resource();
        $this->getJson('/api/resources')->assertForbidden();
        $this->getJson('/api/resources/'.$resource->id)->assertForbidden();
        $this->postJson('/api/resources', ['name' => 'Otra', 'resource_type' => 'pump', 'status' => 'available'])->assertForbidden();
        $this->patchJson('/api/resources/'.$resource->id, ['name' => 'Cambiado'])->assertForbidden();
        $this->deleteJson('/api/resources/'.$resource->id)->assertForbidden();
        $this->assertDatabaseHas('resources', ['id' => $resource->id, 'name' => 'Bomba Norte']);
    }

    public function test_unverified_users_cannot_manage_resources(): void
    {
        $this->actingAs(User::factory()->unverified()->create(['email' => 'coordinator@example.test']));
        $this->getJson('/api/resources')->assertForbidden();
    }

    public function test_creates_a_resource_and_associates_multiple_sectors(): void
    {
        $this->signIn();
        $first = $this->sector();
        $second = $this->sector('Sector Norte');
        $this->postJson('/api/resources', [
            'name' => 'Tanque comunitario', 'resource_type' => 'tank', 'description' => 'Tanque principal',
            'capacity' => '1500.50', 'capacity_unit' => 'L', 'status' => 'available',
            'location_description' => 'Junto a la escuela', 'sector_ids' => [$first->id, $second->id],
        ])->assertCreated()->assertJsonPath('message', 'Recurso creado.')
            ->assertJsonPath('data.capacity', '1500.50')->assertJsonCount(2, 'data.sectors')
            ->assertJsonCount(2, 'data.sector_ids')
            ->assertJsonStructure(['data' => ['id', 'name', 'resource_type', 'description', 'capacity', 'capacity_unit', 'status', 'location_description', 'sector_ids', 'sectors', 'created_at', 'updated_at']]);
        $this->assertDatabaseHas('resources', ['name' => 'Tanque comunitario', 'resource_type' => 'tank']);
        $this->assertDatabaseCount('resource_sector', 2);
        $this->assertNotNull(DB::table('resource_sector')->value('assigned_at'));
    }

    public function test_can_create_an_unassigned_resource_with_nullable_fields(): void
    {
        $this->signIn();
        $this->postJson('/api/resources', ['name' => 'Bomba', 'resource_type' => 'pump', 'status' => 'maintenance'])
            ->assertCreated()->assertJsonPath('data.capacity', null)->assertJsonPath('data.description', null)
            ->assertJsonPath('data.sector_ids', [])->assertJsonCount(0, 'data.sectors');
    }

    public function test_resource_names_can_repeat_as_allowed_by_the_schema(): void
    {
        $this->signIn();
        $this->resource();
        $this->postJson('/api/resources', ['name' => 'Bomba Norte', 'resource_type' => 'pump', 'status' => 'available'])->assertCreated();
        $this->assertDatabaseCount('resources', 2);
    }

    public function test_rejects_required_fields_invalid_states_and_excessive_lengths(): void
    {
        $this->signIn();
        $this->postJson('/api/resources', ['name' => ' ', 'resource_type' => '', 'status' => 'broken'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'resource_type', 'status']);
        $this->postJson('/api/resources', [
            'name' => str_repeat('x', 121), 'resource_type' => str_repeat('x', 81), 'status' => 'available',
            'capacity_unit' => str_repeat('x', 31), 'location_description' => str_repeat('x', 256),
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'resource_type', 'capacity_unit', 'location_description']);
        $this->assertDatabaseCount('resources', 0);
    }

    public function test_rejects_negative_non_numeric_overflow_and_overprecise_capacities(): void
    {
        $this->signIn();
        foreach (['-0.01', 'not-a-number', '10000000000.00', '1.234'] as $capacity) {
            $this->postJson('/api/resources', ['name' => 'Bomba', 'resource_type' => 'pump', 'status' => 'available', 'capacity' => $capacity])
                ->assertUnprocessable()->assertJsonValidationErrors('capacity');
        }
        $this->assertDatabaseCount('resources', 0);
    }

    public function test_accepts_capacity_zero_and_the_decimal_column_upper_limit(): void
    {
        $this->signIn();
        foreach (['0.00', '9999999999.99'] as $capacity) {
            $this->postJson('/api/resources', ['name' => 'Tanque', 'resource_type' => 'tank', 'status' => 'available', 'capacity' => $capacity])
                ->assertCreated()->assertJsonPath('data.capacity', $capacity);
        }
    }

    public function test_rejects_missing_duplicate_or_non_integer_sector_ids(): void
    {
        $this->signIn();
        $sector = $this->sector();
        foreach ([[$sector->id, $sector->id], [999999], ['invalid'], [null]] as $ids) {
            $this->postJson('/api/resources', ['name' => 'Bomba', 'resource_type' => 'pump', 'status' => 'available', 'sector_ids' => $ids])
                ->assertUnprocessable()->assertJsonValidationErrors('sector_ids.0');
        }
        $this->assertDatabaseCount('resources', 0);
        $this->assertDatabaseCount('resource_sector', 0);
    }

    public function test_rejects_sector_ids_that_are_not_a_list(): void
    {
        $this->signIn();
        $this->postJson('/api/resources', ['name' => 'Bomba', 'resource_type' => 'pump', 'status' => 'available', 'sector_ids' => '1,2'])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids');
        $this->postJson('/api/resources', ['name' => 'Bomba', 'resource_type' => 'pump', 'status' => 'available', 'sector_ids' => ['first' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids');
    }

    public function test_lists_with_search_status_type_and_pagination(): void
    {
        $this->signIn();
        $this->resource('Bomba A');
        $selected = $this->resource('Bomba B');
        $selected->sectors()->attach($this->sector());
        $this->resource('Bomba C', 'pump', 'maintenance');
        $this->resource('Bomba D', 'tank');
        $this->resource('Otra');
        $this->getJson('/api/resources?search=Bomba&status=available&resource_type=pump&page=2&per_page=1')
            ->assertOk()->assertJsonPath('data.0.name', 'Bomba B')->assertJsonCount(1, 'data.0.sectors')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.current_page', 2)
            ->assertJsonStructure(['data', 'links', 'meta']);
    }

    public function test_validates_list_filters_and_limits(): void
    {
        $this->signIn();
        $this->getJson('/api/resources?status=broken&resource_type[]=pump&page=0&per_page=101')
            ->assertUnprocessable()->assertJsonValidationErrors(['status', 'resource_type', 'page', 'per_page']);
    }

    public function test_reads_a_resource_with_sectors_and_reports_missing_resources(): void
    {
        $this->signIn();
        $resource = $this->resource();
        $sector = $this->sector();
        $resource->sectors()->attach($sector);
        $this->getJson('/api/resources/'.$resource->id)->assertOk()
            ->assertJsonPath('data.sector_ids', [$sector->id])->assertJsonPath('data.sectors.0.name', 'Sector Centro');
        $this->getJson('/api/resources/999999')->assertNotFound();
    }

    public function test_partial_update_preserves_omitted_fields_and_sector_assignments(): void
    {
        $this->signIn();
        $resource = $this->resource();
        $sector = $this->sector();
        $resource->sectors()->attach($sector);
        $this->patchJson('/api/resources/'.$resource->id, ['status' => 'maintenance'])
            ->assertOk()->assertJsonPath('data.name', 'Bomba Norte')->assertJsonPath('data.resource_type', 'pump')
            ->assertJsonPath('data.status', 'maintenance')->assertJsonPath('data.sector_ids', [$sector->id]);
        $this->assertDatabaseHas('resource_sector', ['resource_id' => $resource->id, 'sector_id' => $sector->id]);
    }

    public function test_update_replaces_sectors_without_duplicate_pivots(): void
    {
        $this->signIn();
        $resource = $this->resource();
        $first = $this->sector();
        $second = $this->sector('Sector Norte');
        $resource->sectors()->attach($first);
        $this->patchJson('/api/resources/'.$resource->id, ['sector_ids' => [$second->id]])
            ->assertOk()->assertJsonPath('data.sector_ids', [$second->id]);
        $this->patchJson('/api/resources/'.$resource->id, ['sector_ids' => [$second->id]])->assertOk();
        $this->assertDatabaseMissing('resource_sector', ['resource_id' => $resource->id, 'sector_id' => $first->id]);
        $this->assertDatabaseCount('resource_sector', 1);
    }

    public function test_empty_sector_list_clears_assignments_and_nullable_fields_can_be_cleared(): void
    {
        $this->signIn();
        $resource = $this->resource();
        $resource->update(['capacity' => 10, 'description' => 'Descripcion']);
        $resource->sectors()->attach($this->sector());
        $this->patchJson('/api/resources/'.$resource->id, ['sector_ids' => [], 'capacity' => null, 'description' => null])
            ->assertOk()->assertJsonPath('data.sector_ids', [])->assertJsonPath('data.capacity', null)->assertJsonPath('data.description', null);
        $this->assertDatabaseCount('resource_sector', 0);
    }

    public function test_invalid_update_does_not_change_the_resource_or_assignments(): void
    {
        $this->signIn();
        $resource = $this->resource();
        $resource->sectors()->attach($this->sector());
        $this->patchJson('/api/resources/'.$resource->id, ['name' => 'Cambiado', 'sector_ids' => [999999]])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids.0');
        $this->patchJson('/api/resources/'.$resource->id, ['name' => null, 'resource_type' => '', 'status' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'resource_type', 'status']);
        $this->assertDatabaseHas('resources', ['id' => $resource->id, 'name' => 'Bomba Norte']);
        $this->assertDatabaseCount('resource_sector', 1);
    }

    public function test_deletes_an_unassigned_resource(): void
    {
        $this->signIn();
        $resource = $this->resource();
        $this->deleteJson('/api/resources/'.$resource->id)->assertOk()->assertJsonPath('message', 'Recurso eliminado.');
        $this->assertDatabaseMissing('resources', ['id' => $resource->id]);
        $this->deleteJson('/api/resources/'.$resource->id)->assertNotFound();
    }

    public function test_deletion_removes_sector_links_without_deleting_the_sectors(): void
    {
        $this->signIn();
        $resource = $this->resource();
        $resource->sectors()->attach([$this->sector()->id, $this->sector('Sector Norte')->id]);
        $this->deleteJson('/api/resources/'.$resource->id)->assertOk();
        $this->assertDatabaseMissing('resources', ['id' => $resource->id]);
        $this->assertDatabaseCount('resource_sector', 0);
        $this->assertDatabaseCount('sectors', 2);
    }

    public function test_blocks_deletion_for_any_assigned_shift_including_historical_or_cancelled(): void
    {
        $this->signIn();
        foreach (['planned', 'in_progress', 'completed', 'cancelled'] as $status) {
            $resource = $this->resource('Recurso '.$status);
            $this->assignShift($resource, $status);
            $this->deleteJson('/api/resources/'.$resource->id)->assertConflict()
                ->assertJsonPath('message', 'No se puede eliminar un recurso con turnos asignados.');
            $this->assertDatabaseHas('resources', ['id' => $resource->id]);
            $this->assertDatabaseHas('shift_resources', ['resource_id' => $resource->id]);
            $this->assertDatabaseHas('resource_sector', ['resource_id' => $resource->id]);
        }
    }

    public function test_creation_rolls_back_if_a_sector_assignment_fails_at_database_level(): void
    {
        try {
            app(ResourceService::class)->create(['name' => 'Temporal', 'resource_type' => 'pump', 'status' => 'available'], [999999]);
            $this->fail('La clave foránea debía rechazar el sector inexistente.');
        } catch (QueryException) {
            $this->assertDatabaseCount('resources', 0);
            $this->assertDatabaseCount('resource_sector', 0);
        }
    }

    public function test_update_rolls_back_resource_changes_and_detach_on_assignment_failure(): void
    {
        $resource = $this->resource();
        $sector = $this->sector();
        $resource->sectors()->attach($sector);
        try {
            app(ResourceService::class)->update($resource, ['name' => 'No debe guardarse'], [999999]);
            $this->fail('La clave foránea debía rechazar el sector inexistente.');
        } catch (QueryException) {
            $this->assertDatabaseHas('resources', ['id' => $resource->id, 'name' => 'Bomba Norte']);
            $this->assertDatabaseHas('resource_sector', ['resource_id' => $resource->id, 'sector_id' => $sector->id]);
        }
    }

    public function test_resource_sector_and_shift_relationships_work_in_both_directions(): void
    {
        $resource = $this->resource();
        $shift = $this->assignShift($resource, 'planned');
        $sector = $resource->sectors()->firstOrFail();
        $this->assertSame($resource->id, $sector->resources()->firstOrFail()->id);
        $this->assertSame($shift->id, $resource->shifts()->firstOrFail()->id);
        $this->assertSame($resource->id, $shift->resources()->firstOrFail()->id);
    }
}
