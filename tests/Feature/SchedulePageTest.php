<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Resource as DistributionResource;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class SchedulePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('view-shifts', fn (User $user): bool => $user->email === 'neighbor@example.test');
        config(['shifts.timezone' => 'America/Guatemala']);
    }

    private function neighbor(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'neighbor@example.test']));
    }

    public function test_guest_must_sign_in_to_consult_schedules(): void
    {
        $this->get('/horarios')->assertRedirect(route('login'));
        $this->getJson('/api/schedule-sectors')->assertUnauthorized();
    }

    public function test_unverified_neighbor_is_rejected(): void
    {
        $this->actingAs(User::factory()->unverified()->create(['email' => 'neighbor@example.test']));
        $this->get('/horarios')->assertRedirect(route('verification.notice'));
        $this->getJson('/api/schedule-sectors')->assertForbidden();
    }

    public function test_permission_is_required_for_page_and_lookup(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/horarios')->assertForbidden();
        $this->getJson('/api/schedule-sectors')->assertForbidden();
    }

    public function test_neighbor_can_open_react_view_with_local_today_without_management_access(): void
    {
        $this->neighbor();
        $this->travelTo(now()->setTimezone('UTC')->setDate(2026, 11, 19)->setTime(2, 0));
        $this->get('/horarios')->assertOk()
            ->assertSee('id="schedule-root"', false)
            ->assertSee('data-today="2026-11-18"', false)
            ->assertSee('America/Guatemala')
            ->assertSee(route('schedule-sectors.index'));
        $this->getJson('/api/sectors')->assertForbidden();
        $this->postJson('/api/shifts', [])->assertForbidden();
    }

    public function test_lookup_contains_only_public_fields_and_includes_historical_sectors(): void
    {
        $this->neighbor();
        $z = Sector::create(['name' => 'Zona norte', 'description' => 'Interno', 'status' => 'inactive']);
        $a = Sector::create(['name' => 'Alameda', 'status' => 'active']);
        $this->getJson('/api/schedule-sectors')->assertOk()->assertExactJson([
            'data' => [
                ['id' => $a->id, 'name' => 'Alameda', 'status' => 'active'],
                ['id' => $z->id, 'name' => 'Zona norte', 'status' => 'inactive'],
            ],
        ]);
    }

    public function test_neighbor_filters_local_day_and_sector_without_private_information(): void
    {
        $this->neighbor();
        $sector = Sector::create(['name' => 'Alameda', 'status' => 'active']);
        $other = Sector::create(['name' => 'Otro', 'status' => 'active']);
        $person = Person::create(['first_name' => 'Ana', 'last_name' => 'López',
            'document_number' => 'PRIVADO-001', 'email' => 'privado@example.test', 'status' => 'active']);
        $resource = DistributionResource::create(['name' => 'Bomba principal', 'resource_type' => 'pump', 'status' => 'available']);
        $attributes = ['responsible_id' => $person->id, 'created_by' => $person->id,
            'starts_at' => '2026-11-19 05:30:00', 'ends_at' => '2026-11-19 06:30:00',
            'status' => 'planned', 'notes' => 'NOTA PRIVADA'];
        $shift = Shift::create($attributes + ['sector_id' => $sector->id]);
        $shift->resources()->attach($resource);
        Shift::create($attributes + ['sector_id' => $other->id]);
        $this->getJson('/api/shifts?sector_id='.$sector->id.'&date=2026-11-18&per_page=6')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shift->id)
            ->assertJsonPath('data.0.responsible.full_name', 'Ana López')
            ->assertJsonPath('data.0.resources.0.name', 'Bomba principal')
            ->assertJsonPath('data.0.status', 'planned')
            ->assertJsonMissingPath('data.0.notes')->assertJsonMissingPath('data.0.created_by')
            ->assertDontSee('PRIVADO-001')->assertDontSee('privado@example.test');
        $this->getJson('/api/shifts?sector_id='.$sector->id.'&date=2026-11-19')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/shifts?sector_id='.$sector->id.'&date=2026-11-20')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_invalid_filters_are_rejected_and_empty_lookup_is_valid(): void
    {
        $this->neighbor();
        $this->getJson('/api/schedule-sectors')->assertOk()->assertExactJson(['data' => []]);
        $this->getJson('/api/shifts?date=2026-02-30')->assertUnprocessable();
        $this->getJson('/api/shifts?sector_id=999')->assertUnprocessable();
    }
}
