<?php

namespace Tests\Feature;

use App\Events\ReportStatusChanged;
use App\Models\Person;
use App\Models\Report;
use App\Models\Sector;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class ReportEventTest extends TestCase
{
    use DatabaseMigrations;

    /** @return array{user: User, report: Report} */
    private function fixture(): array
    {
        Gate::define('manage-reports', fn (User $user, ?Sector $sector = null): bool => true);
        $person = Person::create(['first_name' => 'Actor', 'last_name' => 'Evento', 'document_number' => 'EVENT-REPORT', 'status' => 'active']);
        $user = User::factory()->create();
        $user->setRelation('person', $person);
        $sector = Sector::create(['name' => 'Eventos', 'status' => 'active']);
        $report = Report::create(['report_number' => 'REP-EVENT', 'sector_id' => $sector->id, 'reporter_id' => $person->id,
            'category' => 'other', 'description' => 'Evento de prueba', 'reported_at' => now(), 'status' => 'pending']);

        return compact('user', 'report');
    }

    public function test_event_is_dispatched_after_commit_with_persisted_history_and_notice(): void
    {
        $data = $this->fixture();
        $level = null;
        Event::listen(ReportStatusChanged::class, function (ReportStatusChanged $event) use (&$level): void {
            $level = DB::transactionLevel();
            $this->assertDatabaseHas('report_followups', ['id' => $event->followupId, 'new_status' => 'in_progress']);
            $this->assertDatabaseHas('notifications', ['id' => $event->notificationIds[0], 'report_id' => $event->reportId]);
        });
        app(ReportService::class)->followup($data['report'], ['status' => 'in_progress', 'expected_status' => 'pending', 'comment' => 'Atención'], [], $data['user']);
        $this->assertSame(0, $level);
    }

    public function test_outer_rollback_discards_status_history_notice_and_deferred_event(): void
    {
        $data = $this->fixture();
        $dispatches = 0;
        Event::listen(ReportStatusChanged::class, function () use (&$dispatches): void {
            $dispatches++;
        });
        DB::beginTransaction();
        try {
            app(ReportService::class)->followup($data['report'], ['status' => 'in_progress', 'expected_status' => 'pending', 'comment' => 'Atención'], [], $data['user']);
            $this->assertSame(0, $dispatches);
            DB::rollBack();
            $this->assertSame(0, $dispatches);
            $this->assertSame('pending', $data['report']->fresh()->status);
            $this->assertDatabaseCount('report_followups', 0);
            $this->assertDatabaseCount('notifications', 0);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }
}
