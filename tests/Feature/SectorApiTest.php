<?php

namespace Tests\Feature;

use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class SectorApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Permiso simulado solo en las pruebas, sin modificar la autenticación de Emanuel.
        Gate::define('manage-sectors', fn (User $user): bool => $user->email === 'coordinator@example.test');
    }

    private function signIn(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'coordinator@example.test']));
    }

    private function sector(string $name = 'Sector Centro', string $status = 'active'): Sector
    {
        return Sector::create(['name' => $name, 'status' => $status]);
    }

    private function shiftFor(Sector $sector, string $status): void
    {
        $person = DB::table('people')->insertGetId([
            'first_name' => 'Persona', 'last_name' => 'Prueba',
            'document_number' => 'TEST-'.$sector->id,
        ]);
        $sector->shifts()->create([
            'responsible_id' => $person, 'created_by' => $person,
            'starts_at' => '2026-11-17 08:00:00', 'ends_at' => '2026-11-17 09:00:00',
            'status' => $status,
        ]);
    }

    public function test_guests_cannot_list_or_create_sectors(): void
    {
        $this->getJson('/api/sectors')->assertUnauthorized();
        $this->postJson('/api/sectors', ['name' => 'Centro', 'status' => 'active'])->assertUnauthorized();
        $this->assertDatabaseCount('sectors', 0);
    }

    public function test_users_without_permission_cannot_read_or_change_sectors(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'neighbor@example.test']));
        $sector = $this->sector();
        $this->getJson('/api/sectors')->assertForbidden();
        $this->getJson('/api/sectors/'.$sector->id)->assertForbidden();
        $this->postJson('/api/sectors', ['name' => 'Nuevo', 'status' => 'active'])->assertForbidden();
        $this->patchJson('/api/sectors/'.$sector->id, ['name' => 'Cambiado'])->assertForbidden();
        $this->deleteJson('/api/sectors/'.$sector->id)->assertForbidden();
        $this->assertDatabaseHas('sectors', ['id' => $sector->id, 'name' => 'Sector Centro']);
    }

    public function test_unverified_users_cannot_manage_sectors(): void
    {
        $this->actingAs(User::factory()->unverified()->create(['email' => 'coordinator@example.test']));
        $this->getJson('/api/sectors')->assertForbidden();
    }

    public function test_creates_and_persists_a_sector_with_a_stable_response(): void
    {
        $this->signIn();
        $this->postJson('/api/sectors', [
            'name' => 'Sector Norte', 'description' => 'Zona norte',
            'location_description' => 'Cerca de la escuela', 'status' => 'active',
        ])->assertCreated()->assertJsonPath('data.name', 'Sector Norte')
            ->assertJsonPath('message', 'Sector creado.')
            ->assertJsonStructure(['data' => ['id', 'name', 'description', 'location_description', 'status', 'created_at', 'updated_at']]);
        $this->assertDatabaseHas('sectors', ['name' => 'Sector Norte', 'status' => 'active']);
    }

    public function test_rejects_duplicate_names_without_another_insert(): void
    {
        $this->signIn();
        $this->sector();
        $this->postJson('/api/sectors', ['name' => 'Sector Centro', 'status' => 'inactive'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('sectors', 1);
    }

    public function test_rejects_empty_name_invalid_status_and_excessive_lengths(): void
    {
        $this->signIn();
        $this->postJson('/api/sectors', ['name' => '   ', 'status' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'status']);
        $this->postJson('/api/sectors', ['name' => str_repeat('x', 121), 'status' => 'active', 'location_description' => str_repeat('x', 256)])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'location_description']);
        $this->assertDatabaseCount('sectors', 0);
    }

    public function test_lists_with_search_status_filter_and_pagination(): void
    {
        $this->signIn();
        $this->sector('Centro A');
        $this->sector('Centro B');
        $this->sector('Centro C', 'inactive');
        $this->sector('Norte');
        $this->getJson('/api/sectors?search=Centro&status=active&per_page=1&page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Centro B')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.current_page', 2)
            ->assertJsonStructure(['links', 'meta']);
    }

    public function test_rejects_invalid_filters_and_page_sizes(): void
    {
        $this->signIn();
        $this->getJson('/api/sectors?status=invalid&per_page=101&page=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['status', 'per_page', 'page']);
    }

    public function test_reads_one_sector_and_reports_a_missing_sector(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->getJson('/api/sectors/'.$sector->id)->assertOk()->assertJsonPath('data.id', $sector->id);
        $this->getJson('/api/sectors/999999')->assertNotFound();
    }

    public function test_patch_keeps_omitted_fields_and_accepts_own_name(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->patchJson('/api/sectors/'.$sector->id, ['name' => $sector->name, 'description' => 'Actualizado'])
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.description', 'Actualizado');
        $this->patchJson('/api/sectors/'.$sector->id, ['status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.name', 'Sector Centro')->assertJsonPath('data.status', 'inactive');
        $this->assertDatabaseHas('sectors', ['id' => $sector->id, 'description' => 'Actualizado', 'status' => 'inactive']);
    }

    public function test_patch_rejects_another_sectors_name_and_empty_values(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->sector('Sector Norte');
        $this->patchJson('/api/sectors/'.$sector->id, ['name' => 'Sector Norte'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patchJson('/api/sectors/'.$sector->id, ['name' => '', 'status' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'status']);
        $this->assertDatabaseHas('sectors', ['id' => $sector->id, 'name' => 'Sector Centro', 'status' => 'active']);
    }

    public function test_deletes_a_sector_without_related_records(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->deleteJson('/api/sectors/'.$sector->id)->assertOk()->assertJsonPath('message', 'Sector eliminado.');
        $this->assertDatabaseMissing('sectors', ['id' => $sector->id]);
        $this->deleteJson('/api/sectors/'.$sector->id)->assertNotFound();
    }

    public function test_blocks_deletion_when_a_sector_has_a_planned_shift(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->shiftFor($sector, 'planned');
        $this->deleteJson('/api/sectors/'.$sector->id)->assertConflict()
            ->assertJsonPath('message', 'No se puede eliminar un sector con turnos activos.');
        $this->assertDatabaseHas('sectors', ['id' => $sector->id]);
        $this->assertDatabaseCount('shifts', 1);
    }

    public function test_blocks_deletion_when_a_sector_has_an_in_progress_shift(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->shiftFor($sector, 'in_progress');
        $this->deleteJson('/api/sectors/'.$sector->id)->assertConflict();
        $this->assertDatabaseHas('sectors', ['id' => $sector->id]);
    }

    public function test_preserves_historical_shifts_protected_by_the_schema(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->shiftFor($sector, 'completed');
        $this->deleteJson('/api/sectors/'.$sector->id)->assertConflict()
            ->assertJsonPath('message', 'No se puede eliminar el sector porque tiene registros relacionados.');
        $this->assertDatabaseHas('sectors', ['id' => $sector->id]);
    }

    public function test_handles_other_foreign_key_restrictions_with_a_clear_conflict(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $resource = DB::table('resources')->insertGetId(['name' => 'Bomba', 'resource_type' => 'pump']);
        DB::table('resource_sector')->insert(['resource_id' => $resource, 'sector_id' => $sector->id]);
        $this->deleteJson('/api/sectors/'.$sector->id)->assertConflict();
        $this->assertDatabaseHas('sectors', ['id' => $sector->id]);
        $this->assertDatabaseCount('resource_sector', 1);
    }

    public function test_sector_and_shift_relationships_are_available(): void
    {
        $sector = $this->sector();
        $this->shiftFor($sector, 'planned');
        $this->assertSame($sector->id, Shift::query()->firstOrFail()->sector->id);
        $this->assertSame(1, $sector->shifts()->count());
    }
}
