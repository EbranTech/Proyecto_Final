<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Sector;
use App\Models\User;
use App\Services\ResponsibleService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ResponsibleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('manage-responsibles', fn (User $user): bool => $user->email === 'admin@example.test');
    }

    private function signIn(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'admin@example.test']));
    }

    private function sector(string $name = 'Sector Centro'): Sector
    {
        return Sector::create(['name' => $name, 'status' => 'active']);
    }

    private function person(string $document = 'DOC-001', string $first = 'Ana', string $last = 'Lopez', string $status = 'active'): Person
    {
        return Person::create(['first_name' => $first, 'last_name' => $last, 'document_number' => $document, 'status' => $status]);
    }

    private function responsible(string $document = 'RESP-001', string $first = 'Ana', string $last = 'Lopez', string $status = 'active'): Person
    {
        $person = $this->person($document, $first, $last, $status);
        $person->sectorAssignments()->create(['sector_id' => $this->sector('Sector '.$document)->id, 'starts_on' => '2026-11-17']);

        return $person;
    }

    /** @param list<array<string, mixed>> $assignments
     * @return array<string, mixed>
     */
    private function payload(array $assignments): array
    {
        return ['first_name' => 'Cesar', 'last_name' => 'Sandoval', 'document_number' => 'NUEVO-001', 'status' => 'active', 'assignments' => $assignments];
    }

    public function test_guests_cannot_list_or_create_responsibles(): void
    {
        $this->getJson('/api/responsibles')->assertUnauthorized();
        $this->postJson('/api/responsibles', $this->payload([]))->assertUnauthorized();
        $this->assertDatabaseCount('people', 0);
    }

    public function test_users_without_permission_cannot_read_or_modify_responsibles(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'neighbor@example.test']));
        $person = $this->responsible();
        $this->getJson('/api/responsibles')->assertForbidden();
        $this->getJson('/api/responsibles/'.$person->id)->assertForbidden();
        $this->postJson('/api/responsibles', $this->payload([]))->assertForbidden();
        $this->patchJson('/api/responsibles/'.$person->id, ['first_name' => 'Cambiado'])->assertForbidden();
        $this->deleteJson('/api/responsibles/'.$person->id)->assertForbidden();
        $this->assertDatabaseHas('people', ['id' => $person->id, 'first_name' => 'Ana']);
    }

    public function test_unverified_users_cannot_manage_responsibles(): void
    {
        $this->actingAs(User::factory()->unverified()->create(['email' => 'admin@example.test']));
        $this->getJson('/api/responsibles')->assertForbidden();
    }

    public function test_creates_a_person_with_multiple_sector_assignments_without_creating_an_account(): void
    {
        $this->signIn();
        $first = $this->sector();
        $second = $this->sector('Sector Norte');
        $data = $this->payload([
            ['sector_id' => $first->id, 'starts_on' => '2026-11-17', 'responsibility' => 'Coordinación', 'is_primary' => true],
            ['sector_id' => $second->id, 'starts_on' => '2026-11-18'],
        ]);
        $data['phone'] = '+502 5555 5555';
        $data['email'] = 'cesar@example.test';
        $this->postJson('/api/responsibles', $data)->assertCreated()
            ->assertJsonPath('message', 'Responsable creado.')->assertJsonPath('data.full_name', 'Cesar Sandoval')
            ->assertJsonPath('data.assignments.0.starts_on', '2026-11-17')->assertJsonPath('data.assignments.0.is_primary', true)
            ->assertJsonPath('data.assignments.1.is_primary', false)->assertJsonPath('data.assignments.1.ends_on', null)
            ->assertJsonPath('data.assignments.0.sector.id', $first->id)->assertJsonCount(2, 'data.assignments')
            ->assertJsonCount(2, 'data.sector_ids');
        $this->assertDatabaseHas('people', ['document_number' => 'NUEVO-001', 'email' => 'cesar@example.test']);
        $this->assertDatabaseCount('sector_responsibles', 2);
        $this->assertDatabaseCount('user_accounts', 0);
    }

    public function test_rejects_required_person_fields_and_an_empty_assignment_list(): void
    {
        $this->signIn();
        $this->postJson('/api/responsibles', ['first_name' => ' ', 'last_name' => '', 'document_number' => '', 'status' => 'invalid', 'assignments' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['first_name', 'last_name', 'document_number', 'status', 'assignments']);
        $this->assertDatabaseCount('people', 0);
    }

    public function test_validates_field_lengths_and_email_format(): void
    {
        $this->signIn();
        $data = $this->payload([['sector_id' => $this->sector()->id, 'starts_on' => '2026-11-17']]);
        $data['first_name'] = str_repeat('a', 101);
        $data['last_name'] = str_repeat('b', 101);
        $data['document_number'] = str_repeat('1', 41);
        $data['phone'] = str_repeat('1', 31);
        $data['email'] = 'not-an-email';
        $this->postJson('/api/responsibles', $data)->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name', 'last_name', 'document_number', 'phone', 'email']);
        $this->assertDatabaseCount('people', 0);
    }

    public function test_document_is_unique_across_all_people_even_without_assignments(): void
    {
        $this->signIn();
        $this->person('NUEVO-001');
        $this->postJson('/api/responsibles', $this->payload([['sector_id' => $this->sector()->id, 'starts_on' => '2026-11-17']]))
            ->assertUnprocessable()->assertJsonValidationErrors('document_number');
        $this->assertDatabaseCount('people', 1);
        $this->assertDatabaseCount('sector_responsibles', 0);
    }

    public function test_email_is_not_unique_when_the_document_is_different(): void
    {
        $this->signIn();
        $this->person('EXISTENTE')->update(['email' => 'shared@example.test']);
        $data = $this->payload([['sector_id' => $this->sector()->id, 'starts_on' => '2026-11-17']]);
        $data['email'] = 'shared@example.test';
        $this->postJson('/api/responsibles', $data)->assertCreated();
        $this->assertDatabaseCount('people', 2);
    }

    public function test_update_accepts_own_document_and_preserves_omitted_fields_and_assignments(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $person->update(['phone' => '5555']);
        $this->patchJson('/api/responsibles/'.$person->id, ['first_name' => 'Anita', 'document_number' => $person->document_number])
            ->assertOk()->assertJsonPath('data.first_name', 'Anita')->assertJsonPath('data.last_name', 'Lopez')
            ->assertJsonPath('data.phone', '5555')->assertJsonCount(1, 'data.assignments');
        $this->assertDatabaseCount('sector_responsibles', 1);
    }

    public function test_update_rejects_another_person_document(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $this->person('DOC-OCUPADO');
        $this->patchJson('/api/responsibles/'.$person->id, ['document_number' => 'DOC-OCUPADO'])
            ->assertUnprocessable()->assertJsonValidationErrors('document_number');
        $this->assertDatabaseHas('people', ['id' => $person->id, 'document_number' => 'RESP-001']);
    }

    public function test_update_cannot_empty_required_fields_but_can_clear_optional_contact_data(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $person->update(['email' => 'ana@example.test', 'phone' => '5555']);
        $this->patchJson('/api/responsibles/'.$person->id, ['first_name' => '', 'last_name' => null, 'document_number' => '', 'status' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['first_name', 'last_name', 'document_number', 'status']);
        $this->patchJson('/api/responsibles/'.$person->id, ['email' => null, 'phone' => null])
            ->assertOk()->assertJsonPath('data.email', null)->assertJsonPath('data.phone', null);
    }

    public function test_supplied_assignment_list_cannot_be_empty_or_null(): void
    {
        $this->signIn();
        $person = $this->responsible();
        foreach ([[], null] as $assignments) {
            $this->patchJson('/api/responsibles/'.$person->id, ['assignments' => $assignments])
                ->assertUnprocessable()->assertJsonValidationErrors('assignments');
        }
        $this->assertDatabaseCount('sector_responsibles', 1);
    }

    public function test_rejects_missing_sectors_invalid_dates_flags_and_assignment_lengths(): void
    {
        $this->signIn();
        $this->postJson('/api/responsibles', $this->payload([
            ['sector_id' => 999999, 'starts_on' => '2026-02-30', 'is_primary' => 'yes', 'responsibility' => str_repeat('x', 121)],
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'assignments.0.sector_id', 'assignments.0.starts_on', 'assignments.0.is_primary', 'assignments.0.responsibility',
        ]);
        $this->postJson('/api/responsibles', $this->payload([['sector_id' => $this->sector()->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('assignments.0.starts_on');
        $this->assertDatabaseCount('people', 0);
    }

    public function test_assignment_end_cannot_precede_start_and_equal_dates_are_accepted(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->postJson('/api/responsibles', $this->payload([['sector_id' => $sector->id, 'starts_on' => '2026-11-17', 'ends_on' => '2026-11-16']]))
            ->assertUnprocessable()->assertJsonValidationErrors('assignments.0.ends_on');
        $this->postJson('/api/responsibles', $this->payload([['sector_id' => $sector->id, 'starts_on' => '2026-11-17', 'ends_on' => '2026-11-17']]))
            ->assertCreated()->assertJsonPath('data.assignments.0.ends_on', '2026-11-17');
    }

    public function test_rejects_duplicate_sector_and_start_pairs_without_creating_a_person(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->postJson('/api/responsibles', $this->payload([
            ['sector_id' => $sector->id, 'starts_on' => '2026-11-17'],
            ['sector_id' => (string) $sector->id, 'starts_on' => '2026-11-17'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('assignments.1.sector_id');
        $this->assertDatabaseCount('people', 0);
    }

    public function test_allows_distinct_periods_for_the_same_sector(): void
    {
        $this->signIn();
        $sector = $this->sector();
        $this->postJson('/api/responsibles', $this->payload([
            ['sector_id' => $sector->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31'],
            ['sector_id' => $sector->id, 'starts_on' => '2026-11-17'],
        ]))->assertCreated()->assertJsonCount(2, 'data.assignments')->assertJsonPath('data.sector_ids', [$sector->id]);
    }

    public function test_searches_first_name_surname_full_name_and_document_without_leaking_other_people(): void
    {
        $this->signIn();
        $target = $this->responsible('RESP-ANA', 'Ana', 'Lopez');
        $this->responsible('RESP-BERTA', 'Berta', 'Diaz');
        $this->person('VECINO-ANA', 'Ana', 'Lopez');
        foreach (['Ana', 'Lopez', 'Ana Lopez', 'RESP-ANA'] as $search) {
            $this->getJson('/api/responsibles?search='.urlencode($search))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
        }
        $this->getJson('/api/responsibles?search=VECINO-ANA')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_filters_status_and_paginates_only_responsibles(): void
    {
        $this->signIn();
        $this->responsible('A', 'Ana', 'Lopez');
        $this->responsible('B', 'Berta', 'Lopez');
        $this->responsible('C', 'Carlos', 'Lopez', 'inactive');
        $this->person('VECINO', 'Daniel', 'Lopez');
        $this->getJson('/api/responsibles?search=Lopez&status=active&per_page=1&page=2')
            ->assertOk()->assertJsonPath('data.0.first_name', 'Berta')->assertJsonCount(1, 'data.0.assignments')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.current_page', 2)->assertJsonStructure(['links', 'meta']);
    }

    public function test_validates_filters_and_page_sizes(): void
    {
        $this->signIn();
        $this->getJson('/api/responsibles?status=invalid&page=0&per_page=101&search='.str_repeat('x', 202))
            ->assertUnprocessable()->assertJsonValidationErrors(['status', 'page', 'per_page', 'search']);
    }

    public function test_reads_one_responsible_and_returns_404_for_missing_ids(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $this->getJson('/api/responsibles/'.$person->id)->assertOk()->assertJsonPath('data.document_number', 'RESP-001')
            ->assertJsonStructure(['data' => ['id', 'full_name', 'sector_ids', 'assignments', 'created_at', 'updated_at']]);
        $this->getJson('/api/responsibles/999999')->assertNotFound();
        $this->patchJson('/api/responsibles/999999', ['first_name' => 'Cambio'])->assertNotFound();
        $this->deleteJson('/api/responsibles/999999')->assertNotFound();
    }

    public function test_people_without_assignments_cannot_be_edited_or_deleted_through_this_api(): void
    {
        $this->signIn();
        $person = $this->person();
        $this->getJson('/api/responsibles/'.$person->id)->assertNotFound();
        $this->patchJson('/api/responsibles/'.$person->id, ['first_name' => 'No debe cambiar'])->assertNotFound();
        $this->deleteJson('/api/responsibles/'.$person->id)->assertNotFound();
        $this->assertDatabaseHas('people', ['id' => $person->id, 'first_name' => 'Ana']);
    }

    public function test_can_deactivate_a_responsible_without_losing_assignments(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $this->patchJson('/api/responsibles/'.$person->id, ['status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonCount(1, 'data.assignments');
        $this->getJson('/api/responsibles?status=inactive')->assertOk()->assertJsonPath('data.0.id', $person->id);
    }

    public function test_updating_assignments_adds_sectors_without_removing_existing_periods(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $original = $person->sectorAssignments()->firstOrFail();
        $second = $this->sector('Sector adicional');
        $this->patchJson('/api/responsibles/'.$person->id, ['assignments' => [['sector_id' => $second->id, 'starts_on' => '2026-11-18']]])
            ->assertOk()->assertJsonCount(2, 'data.assignments');
        $this->assertDatabaseHas('sector_responsibles', ['id' => $original->id, 'person_id' => $person->id]);
        $this->assertDatabaseCount('sector_responsibles', 2);
    }

    public function test_updates_a_period_by_sector_and_start_date_preserving_omitted_metadata(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $period = $person->sectorAssignments()->firstOrFail();
        $period->update(['responsibility' => 'Coordinador', 'is_primary' => true]);
        $this->patchJson('/api/responsibles/'.$person->id, ['assignments' => [[
            'sector_id' => $period->sector_id, 'starts_on' => '2026-11-17', 'ends_on' => '2026-11-20',
        ]]])->assertOk()->assertJsonCount(1, 'data.assignments')->assertJsonPath('data.assignments.0.id', $period->id)
            ->assertJsonPath('data.assignments.0.ends_on', '2026-11-20')
            ->assertJsonPath('data.assignments.0.responsibility', 'Coordinador')->assertJsonPath('data.assignments.0.is_primary', true);
        $this->assertDatabaseCount('sector_responsibles', 1);
    }

    public function test_reopening_a_period_requires_an_explicit_null_end_date(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $period = $person->sectorAssignments()->firstOrFail();
        $period->update(['ends_on' => '2026-11-20']);
        $this->patchJson('/api/responsibles/'.$person->id, ['assignments' => [[
            'sector_id' => $period->sector_id, 'starts_on' => '2026-11-17', 'ends_on' => null, 'is_primary' => false,
        ]]])->assertOk()->assertJsonPath('data.assignments.0.ends_on', null)->assertJsonPath('data.assignments.0.is_primary', false);
    }

    public function test_upsert_never_changes_another_person_assignment_with_the_same_sector_and_date(): void
    {
        $this->signIn();
        $first = $this->responsible('PRIMERO');
        $second = $this->responsible('SEGUNDO');
        $period = $first->sectorAssignments()->firstOrFail();
        $period->update(['responsibility' => 'Original']);
        $this->patchJson('/api/responsibles/'.$second->id, ['assignments' => [[
            'sector_id' => $period->sector_id, 'starts_on' => '2026-11-17', 'responsibility' => 'Otra persona',
        ]]])->assertOk();
        $this->assertDatabaseHas('sector_responsibles', ['id' => $period->id, 'person_id' => $first->id, 'responsibility' => 'Original']);
        $this->assertDatabaseHas('sector_responsibles', ['person_id' => $second->id, 'sector_id' => $period->sector_id, 'responsibility' => 'Otra persona']);
    }

    public function test_invalid_update_keeps_person_and_periods_unchanged(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $this->patchJson('/api/responsibles/'.$person->id, ['first_name' => 'No guardar', 'assignments' => [['sector_id' => 999999, 'starts_on' => '2026-11-17']]])
            ->assertUnprocessable()->assertJsonValidationErrors('assignments.0.sector_id');
        $this->assertDatabaseHas('people', ['id' => $person->id, 'first_name' => 'Ana']);
        $this->assertDatabaseCount('sector_responsibles', 1);
    }

    public function test_assignment_input_cannot_override_person_or_assignment_ids(): void
    {
        $this->signIn();
        $this->postJson('/api/responsibles', $this->payload([[
            'sector_id' => $this->sector()->id, 'starts_on' => '2026-11-17', 'person_id' => 999999, 'id' => 5,
        ]]))->assertUnprocessable()->assertJsonValidationErrors('assignments.0');
        $this->assertDatabaseCount('people', 0);
    }

    public function test_deletes_an_unreferenced_responsible_and_assignments_without_deleting_sectors(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $this->deleteJson('/api/responsibles/'.$person->id)->assertOk()->assertJsonPath('message', 'Responsable eliminado.');
        $this->assertDatabaseMissing('people', ['id' => $person->id]);
        $this->assertDatabaseCount('sector_responsibles', 0);
        $this->assertDatabaseCount('sectors', 1);
        $this->deleteJson('/api/responsibles/'.$person->id)->assertNotFound();
    }

    public function test_deletion_of_a_person_with_shifts_rolls_back_assignment_removal(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $period = $person->sectorAssignments()->firstOrFail();
        $person->shifts()->create(['sector_id' => $period->sector_id, 'created_by' => $person->id, 'starts_at' => '2026-11-17 08:00:00', 'ends_at' => '2026-11-17 09:00:00']);
        $this->deleteJson('/api/responsibles/'.$person->id)->assertConflict();
        $this->assertDatabaseHas('people', ['id' => $person->id]);
        $this->assertDatabaseHas('sector_responsibles', ['id' => $period->id]);
        $this->assertDatabaseCount('shifts', 1);
    }

    public function test_deletion_of_a_person_with_a_user_account_keeps_the_person_and_assignments(): void
    {
        $this->signIn();
        $person = $this->responsible();
        $role = DB::table('roles')->insertGetId(['name' => 'admin']);
        DB::table('user_accounts')->insert(['person_id' => $person->id, 'role_id' => $role, 'username' => 'responsable.test', 'password_hash' => 'hash-solo-prueba']);
        $this->deleteJson('/api/responsibles/'.$person->id)->assertConflict();
        $this->assertDatabaseHas('people', ['id' => $person->id]);
        $this->assertDatabaseCount('sector_responsibles', 1);
        $this->assertDatabaseCount('user_accounts', 1);
    }

    public function test_creation_rolls_back_person_and_prior_assignments_if_one_sector_fails(): void
    {
        $sector = $this->sector();
        try {
            app(ResponsibleService::class)->create(['first_name' => 'Temporal', 'last_name' => 'Prueba', 'document_number' => 'ROLLBACK', 'status' => 'active'], [
                ['sector_id' => $sector->id, 'starts_on' => '2026-11-17'],
                ['sector_id' => 999999, 'starts_on' => '2026-11-17'],
            ]);
            $this->fail('La asociación inválida debía fallar.');
        } catch (QueryException) {
            $this->assertDatabaseCount('people', 0);
            $this->assertDatabaseCount('sector_responsibles', 0);
        }
    }

    public function test_failed_update_restores_person_and_modified_assignment_metadata(): void
    {
        $person = $this->responsible();
        $period = $person->sectorAssignments()->firstOrFail();
        try {
            app(ResponsibleService::class)->update($person, ['first_name' => 'No guardar'], [
                ['sector_id' => $period->sector_id, 'starts_on' => '2026-11-17', 'ends_on' => '2026-11-20'],
                ['sector_id' => 999999, 'starts_on' => '2026-11-17'],
            ]);
            $this->fail('La asociación inválida debía fallar.');
        } catch (QueryException) {
            $this->assertDatabaseHas('people', ['id' => $person->id, 'first_name' => 'Ana']);
            $this->assertDatabaseHas('sector_responsibles', ['id' => $period->id, 'ends_on' => null]);
            $this->assertDatabaseCount('sector_responsibles', 1);
        }
    }

    public function test_person_sector_assignment_and_shift_relationships_work(): void
    {
        $person = $this->responsible();
        $period = $person->sectorAssignments()->firstOrFail();
        $sector = $period->sector;
        $shift = $person->shifts()->create(['sector_id' => $sector->id, 'created_by' => $person->id, 'starts_at' => '2026-11-17 08:00:00', 'ends_at' => '2026-11-17 09:00:00']);
        $this->assertSame($person->id, $period->person->id);
        $this->assertSame($person->id, $sector->responsibles()->firstOrFail()->id);
        $this->assertSame($sector->id, $person->sectors()->firstOrFail()->id);
        $this->assertSame($period->id, $sector->responsibleAssignments()->firstOrFail()->id);
        $this->assertSame($person->id, $shift->responsible->id);
        $this->assertSame($person->id, $shift->creator->id);
        $this->assertSame($shift->id, $person->createdShifts()->firstOrFail()->id);
    }
}
