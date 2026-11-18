<?php

namespace Tests\Feature;

use App\Models\CommunityNotification;
use App\Models\Person;
use App\Models\Report;
use App\Models\ReportEvidence;
use App\Models\Sector;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ReportApiTest extends TestCase
{
    use RefreshDatabase;

    private ?int $deniedSector = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['reports.evidence_disk' => 'report-evidences']);
        Storage::fake('report-evidences');
        Gate::define('view-reports', fn (User $user): bool => $user->email !== 'blocked@example.test');
        Gate::define('create-reports', fn (User $user, ?Sector $sector = null): bool => $user->email !== 'blocked@example.test'
            && ($sector === null || $sector->id !== $this->deniedSector));
        Gate::define('manage-reports', fn (User $user, ?Sector $sector = null): bool => $user->email === 'coordinator@example.test'
            && ($sector === null || $sector->id !== $this->deniedSector));
    }

    private function signIn(string $role = 'neighbor', bool $linked = true): Person
    {
        $person = Person::firstOrCreate(['document_number' => 'REPORT-'.$role],
            ['first_name' => ucfirst($role), 'last_name' => 'Prueba', 'status' => 'active']);
        $user = User::factory()->create(['email' => $role.'@example.test']);
        if ($linked) {
            $user->setRelation('person', $person);
        }
        $this->actingAs($user);

        return $person;
    }

    /** @return array<string, mixed> */
    private function payload(?Sector $sector = null): array
    {
        $sector ??= Sector::create(['name' => 'Sector '.Sector::count(), 'status' => 'active']);

        return ['sector_id' => $sector->id, 'category' => 'no_supply', 'description' => 'No llega agua al sector.',
            'reported_at' => '2026-01-01T08:00:00-06:00'];
    }

    /** @param array<string, mixed> $data */
    private function sendReport(array $data): TestResponse
    {
        return $this->post('/api/reports', $data, ['Accept' => 'application/json']);
    }

    private function pdf(string $name = 'evidencia.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");
    }

    private function record(Person $owner, ?Sector $sector = null, string $status = 'pending'): Report
    {
        $sector ??= Sector::create(['name' => 'Sector '.Sector::count(), 'status' => 'active']);

        return Report::create(['report_number' => 'REP-'.str_pad((string) (Report::count() + 1), 26, '0', STR_PAD_LEFT),
            'sector_id' => $sector->id, 'reporter_id' => $owner->id, 'category' => 'no_supply',
            'description' => 'Descripción privada', 'status' => $status, 'reported_at' => '2026-01-01 14:00:00']);
    }

    /** @param array<string, mixed> $extra */
    private function advance(Report $report, string $status, string $expected = 'pending', array $extra = []): TestResponse
    {
        return $this->post('/api/reports/'.$report->id.'/followups',
            array_merge(['status' => $status, 'expected_status' => $expected, 'comment' => 'Se revisó el problema.'], $extra),
            ['Accept' => 'application/json']);
    }

    public function test_authentication_verification_and_gates_are_required(): void
    {
        $this->get('/reportes')->assertRedirect(route('login'));
        $this->getJson('/api/reports')->assertUnauthorized();
        $this->sendReport([])->assertUnauthorized();
        $this->actingAs(User::factory()->unverified()->create());
        $this->getJson('/api/reports')->assertForbidden();
        $this->sendReport([])->assertForbidden();
        $this->get('/reportes')->assertRedirect(route('verification.notice'));
        $this->signIn('blocked');
        $this->get('/reportes')->assertForbidden();
        $this->getJson('/api/reports')->assertForbidden();
        $this->sendReport([])->assertForbidden();
    }

    public function test_explicit_active_person_link_is_required_and_ids_are_not_inferred(): void
    {
        $person = $this->signIn(linked: false);
        $this->sendReport($this->payload())->assertForbidden();
        $this->getJson('/api/reports')->assertForbidden();
        $this->getJson('/api/report-notifications')->assertForbidden();
        $this->assertDatabaseCount('reports', 0);
        $user = auth()->user();
        $user->setRelation('person', $person);
        $person->update(['status' => 'inactive']);
        $this->sendReport($this->payload())->assertForbidden();
    }

    public function test_page_mounts_react_and_lookup_does_not_need_sector_administration(): void
    {
        $this->signIn();
        $sector = Sector::create(['name' => 'Sector A', 'status' => 'active']);
        Sector::create(['name' => 'Sector Inactivo', 'status' => 'inactive']);
        $this->get('/reportes')->assertOk()->assertSee('id="reports-root"', false)->assertSee('data-csrf-token=', false);
        $this->getJson('/api/report-sectors')->assertOk()->assertExactJson(['data' => [['id' => $sector->id, 'name' => 'Sector A']]]);
        $this->getJson('/api/sectors')->assertForbidden();
    }

    public function test_creates_pending_report_number_history_private_evidence_and_notification(): void
    {
        $person = $this->signIn();
        $response = $this->sendReport($this->payload() + ['evidences' => [$this->pdf()]])
            ->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.reporter.id', $person->id)->assertJsonPath('data.followups.0.new_status', 'pending')
            ->assertJsonPath('data.followups.0.actor.id', $person->id)
            ->assertJsonPath('data.reported_at', '2026-01-01T14:00:00+00:00')
            ->assertJsonMissingPath('data.evidences.0.storage_key')->assertJsonMissingPath('data.evidences.0.storage_disk')
            ->assertJsonMissingPath('data.reporter.document_number')->assertJsonMissingPath('data.reporter.email');
        $this->assertMatchesRegularExpression('/^REP-[0-9A-HJKMNP-TV-Z]{26}$/', $response->json('data.report_number'));
        $this->assertDatabaseHas('notifications', ['person_id' => $person->id, 'report_id' => $response->json('data.id'), 'status' => 'pending', 'channel' => 'in_app']);
        $evidence = ReportEvidence::firstOrFail();
        Storage::disk('report-evidences')->assertExists($evidence->storage_key);
        $this->get($response->json('data.evidences.0.download_url'))->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload('evidencia.pdf');
    }

    public function test_report_numbers_are_unique_without_using_row_counts(): void
    {
        $this->signIn();
        $payload = $this->payload();
        for ($i = 0; $i < 4; $i++) {
            $this->sendReport($payload)->assertCreated();
        }
        $this->assertSame(4, Report::query()->distinct()->count('report_number'));
    }

    public function test_required_fields_and_future_date_are_validated(): void
    {
        $this->signIn();
        $this->sendReport([])->assertUnprocessable()->assertJsonValidationErrors(['sector_id', 'category', 'description', 'reported_at']);
        $data = $this->payload();
        $data['reported_at'] = now()->addDay()->toIso8601String();
        $this->sendReport($data)->assertUnprocessable()->assertJsonValidationErrors('reported_at');
        $data['reported_at'] = '2026-02-30T10:00:00Z';
        $this->sendReport($data)->assertUnprocessable();
        $data['reported_at'] = '2026-01-01 10:00:00';
        $this->sendReport($data)->assertUnprocessable();
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_client_cannot_impersonate_reporter_or_set_workflow_fields(): void
    {
        $this->signIn();
        $this->sendReport($this->payload() + ['reporter_id' => 99, 'report_number' => 'FAKE',
            'status' => 'resolved', 'priority' => 'critical', 'assigned_to' => 99, 'resolved_at' => now()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors(['reporter_id', 'report_number', 'status', 'priority', 'assigned_to', 'resolved_at']);
        $this->assertDatabaseCount('reports', 0);
    }

    public function test_inactive_or_unauthorized_sector_cannot_receive_a_report(): void
    {
        $this->signIn();
        $sector = Sector::create(['name' => 'Inactivo', 'status' => 'inactive']);
        $this->sendReport($this->payload($sector))->assertUnprocessable()->assertJsonValidationErrors('sector_id');
        $sector->update(['status' => 'active']);
        $this->deniedSector = $sector->id;
        $this->sendReport($this->payload($sector))->assertForbidden();
    }

    public function test_related_shift_must_belong_to_the_report_sector(): void
    {
        $person = $this->signIn();
        $sector = Sector::create(['name' => 'Turno', 'status' => 'active']);
        $shift = Shift::create(['sector_id' => $sector->id, 'responsible_id' => $person->id, 'created_by' => $person->id,
            'status' => 'planned', 'starts_at' => '2026-01-01 14:00:00', 'ends_at' => '2026-01-01 15:00:00']);
        $this->sendReport($this->payload() + ['related_shift_id' => $shift->id])->assertUnprocessable()->assertJsonValidationErrors('related_shift_id');
        $this->sendReport($this->payload($sector) + ['related_shift_id' => $shift->id])->assertCreated();
    }

    public function test_five_megabytes_is_accepted_but_larger_files_are_rejected(): void
    {
        $this->signIn();
        $data = $this->payload();
        $this->sendReport($data + ['evidences' => [UploadedFile::fake()->create('grande.pdf', 5121, 'application/pdf')]])
            ->assertUnprocessable()->assertJsonValidationErrors('evidences.0');
        $this->assertDatabaseCount('reports', 0);
        $this->sendReport($data + ['evidences' => [UploadedFile::fake()->create('limite.pdf', 5120, 'application/pdf')]])->assertCreated();
    }

    public function test_file_types_spoofed_content_and_maximum_file_count_are_validated(): void
    {
        $this->signIn();
        $data = $this->payload();
        foreach (['archivo.svg', 'archivo.html', 'archivo.php'] as $name) {
            $this->sendReport($data + ['evidences' => [UploadedFile::fake()->createWithContent($name, '<script>alert(1)</script>')]])->assertUnprocessable();
        }
        $fake = UploadedFile::fake()->createWithContent('falso.png', '<?php echo "bad";');
        $realUpload = new UploadedFile($fake->getPathname(), 'falso.png', 'image/png', null, true);
        $this->sendReport($data + ['evidences' => [$realUpload]])->assertUnprocessable();
        $this->sendReport($data + ['evidences' => array_map(fn ($i) => $this->pdf($i.'.pdf'), range(1, 6))])->assertUnprocessable();
        $this->assertDatabaseCount('reports', 0);
        $this->assertSame([], Storage::disk('report-evidences')->allFiles());
    }

    public function test_neighbor_cannot_read_foreign_report_history_evidence_or_notifications(): void
    {
        $owner = $this->signIn();
        $id = $this->sendReport($this->payload() + ['evidences' => [$this->pdf()]])->assertCreated()->json('data.id');
        $evidence = ReportEvidence::firstOrFail();
        $notification = CommunityNotification::firstOrFail();
        $this->signIn('other');
        $this->getJson('/api/reports')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/reports/'.$id)->assertNotFound();
        $this->getJson('/api/report-evidences/'.$evidence->id.'/download')->assertNotFound();
        $this->postJson('/api/report-notifications/'.$notification->id.'/delivered')->assertNotFound();
        $this->getJson('/api/report-notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('notifications', ['id' => $notification->id, 'status' => 'pending']);
    }

    public function test_coordinator_is_scoped_to_authorized_sectors(): void
    {
        $owner = $this->signIn();
        $first = $this->record($owner);
        $second = $this->record($owner);
        $this->deniedSector = $second->sector_id;
        $this->signIn('coordinator');
        $this->getJson('/api/reports')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id);
        $this->getJson('/api/reports/'.$second->id)->assertNotFound();
        $this->advance($second, 'in_progress')->assertForbidden();
        $this->getJson('/api/reports/'.$first->id)->assertOk()->assertJsonPath('data.can_manage', true);
    }

    public function test_neighbors_cannot_change_status_even_on_their_own_report(): void
    {
        $owner = $this->signIn();
        $report = $this->record($owner);
        $this->advance($report, 'in_progress')->assertForbidden();
        $this->assertDatabaseCount('report_followups', 0);
    }

    public function test_full_state_flow_preserves_actor_dates_evidence_and_notifies_neighbor(): void
    {
        $owner = $this->signIn();
        $report = $this->record($owner);
        $coordinator = $this->signIn('coordinator');
        $this->advance($report, 'in_progress')->assertCreated()->assertJsonPath('data.followups.0.actor.id', $coordinator->id);
        $this->advance($report, 'resolved', 'in_progress', ['evidences' => [$this->pdf('solucion.pdf')]])
            ->assertCreated()->assertJsonPath('data.status', 'resolved')->assertJsonCount(2, 'data.followups')
            ->assertJsonPath('data.followups.1.previous_status', 'in_progress')
            ->assertJsonPath('data.followups.1.evidences.0.file_name', 'solucion.pdf');
        $resolved = $report->fresh()->resolved_at;
        $this->assertNotNull($resolved);
        $this->advance($report, 'closed', 'resolved')->assertCreated()->assertJsonPath('data.status', 'closed')->assertJsonCount(3, 'data.followups');
        $this->assertNotNull($report->fresh()->closed_at);
        $this->assertTrue($resolved->equalTo($report->fresh()->resolved_at));
        $this->assertDatabaseCount('notifications', 3);
        $this->assertSame([$owner->id], CommunityNotification::query()->distinct()->pluck('person_id')->all());
        $this->assertDatabaseHas('report_evidences', ['uploaded_by' => $coordinator->id]);
    }

    public function test_invalid_skips_backwards_reopen_and_rejected_transition_are_rejected(): void
    {
        $owner = $this->signIn();
        $pending = $this->record($owner);
        $closed = $this->record($owner, status: 'closed');
        $resolved = $this->record($owner, status: 'resolved');
        $this->signIn('coordinator');
        $this->advance($pending, 'closed')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->advance($pending, 'rejected')->assertUnprocessable();
        $this->advance($closed, 'in_progress', 'closed')->assertUnprocessable();
        $this->advance($resolved, 'pending', 'resolved')->assertUnprocessable();
        $this->assertDatabaseCount('report_followups', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_stale_status_returns_conflict_without_duplicate_history_or_notice(): void
    {
        $owner = $this->signIn();
        $report = $this->record($owner);
        $this->signIn('coordinator');
        $this->advance($report, 'in_progress')->assertCreated();
        $this->advance($report, 'in_progress')->assertConflict()->assertJsonPath('current_status', 'in_progress');
        $this->assertDatabaseCount('report_followups', 1);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_comments_are_required_and_same_status_comment_does_not_duplicate_notice(): void
    {
        $owner = $this->signIn();
        $report = $this->record($owner);
        $this->signIn('coordinator');
        $this->advance($report, 'in_progress', extra: ['comment' => ''])->assertUnprocessable()->assertJsonValidationErrors('comment');
        $this->advance($report, 'pending', extra: ['comment' => 'Se programó una visita.'])->assertCreated();
        $this->assertDatabaseCount('report_followups', 1);
        $this->assertDatabaseCount('notifications', 0);
        $this->advance($report, 'in_progress', extra: ['actor_id' => 999])->assertUnprocessable()->assertJsonValidationErrors('actor_id');
    }

    public function test_status_and_sector_filters_pagination_and_invalid_values(): void
    {
        $owner = $this->signIn();
        $first = $this->record($owner);
        $this->record($owner, status: 'resolved');
        $this->getJson('/api/reports?status=pending&sector_id='.$first->sector_id)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/reports?per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/reports?status=fake')->assertUnprocessable();
        $this->getJson('/api/reports?per_page=101')->assertUnprocessable();
    }

    public function test_local_evidence_remains_downloadable_after_default_disk_changes(): void
    {
        $this->signIn();
        $response = $this->sendReport($this->payload() + ['evidences' => [$this->pdf()]])->assertCreated();
        config(['reports.evidence_disk' => 's3']);
        $this->get($response->json('data.evidences.0.download_url'))->assertOk()->assertDownload('evidencia.pdf');
        $record = ReportEvidence::firstOrFail();
        Storage::disk('report-evidences')->delete($record->storage_key);
        $this->getJson($response->json('data.evidences.0.download_url'))->assertNotFound();
    }

    public function test_storage_failure_rolls_back_report_history_and_notice(): void
    {
        $this->signIn();
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('report-evidences')->andReturn($disk);
        $this->sendReport($this->payload() + ['evidences' => [$this->pdf()]])->assertStatus(503);
        $this->assertDatabaseCount('reports', 0);
        $this->assertDatabaseCount('report_followups', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('report_evidences', 0);
    }

    public function test_database_failure_after_upload_compensates_the_private_file(): void
    {
        $this->signIn();
        ReportEvidence::creating(fn () => throw new RuntimeException('Simulated database failure'));
        $this->sendReport($this->payload() + ['evidences' => [$this->pdf()]])->assertStatus(500);
        $this->assertSame([], Storage::disk('report-evidences')->allFiles());
        $this->assertDatabaseCount('reports', 0);
        $this->assertDatabaseCount('report_followups', 0);
    }

    public function test_followup_upload_failure_preserves_previous_state_and_history(): void
    {
        $owner = $this->signIn();
        $report = $this->record($owner);
        $this->signIn('coordinator');
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andThrow(new RuntimeException('S3 unavailable'));
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('report-evidences')->andReturn($disk);
        $this->advance($report, 'in_progress', extra: ['evidences' => [$this->pdf()]])->assertStatus(503);
        $this->assertSame('pending', $report->fresh()->status);
        $this->assertDatabaseCount('report_followups', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_notification_delivery_acknowledgement_is_personal_and_idempotent(): void
    {
        $this->signIn();
        $this->sendReport($this->payload())->assertCreated();
        $notice = CommunityNotification::firstOrFail();
        $this->getJson('/api/report-notifications')->assertOk()->assertJsonPath('data.0.status', 'pending');
        $this->postJson('/api/report-notifications/'.$notice->id.'/delivered')->assertOk()->assertJsonPath('data.status', 'sent');
        $sentAt = $notice->fresh()->sent_at;
        $this->postJson('/api/report-notifications/'.$notice->id.'/delivered')->assertOk();
        $this->assertTrue($sentAt->equalTo($notice->fresh()->sent_at));
        $this->assertDatabaseCount('notifications', 1);
    }
}
