<?php

namespace App\Services;

use App\Events\ReportStatusChanged;
use App\Exceptions\EvidenceStorageException;
use App\Exceptions\ReportStateConflictException;
use App\Models\CommunityNotification;
use App\Models\Report;
use App\Models\ReportEvidence;
use App\Models\ReportFollowup;
use App\Models\Sector;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReportService
{
    public function __construct(private ReportAccess $access) {}

    /** @param array<string, mixed> $data
     * @param  list<UploadedFile>  $files
     */
    public function create(array $data, array $files, Authenticatable $user): Report
    {
        $actor = $this->access->actor($user);
        $stored = [];
        try {
            [$report, $followup, $notification] = DB::transaction(function () use ($data, $files, $user, $actor, &$stored): array {
                $sector = Sector::query()->lockForUpdate()->findOrFail((int) $data['sector_id']);
                Gate::forUser($user)->authorize('create-reports', $sector);
                if ($sector->status !== 'active') {
                    throw ValidationException::withMessages(['sector_id' => 'El sector debe estar activo.']);
                }
                $shiftId = isset($data['related_shift_id']) ? (int) $data['related_shift_id'] : null;
                if ($shiftId !== null && ! Shift::query()->whereKey($shiftId)->where('sector_id', $sector->id)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['related_shift_id' => 'El turno debe pertenecer al sector del reporte.']);
                }
                $report = Report::create([
                    'report_number' => 'REP-'.Str::ulid(), 'sector_id' => $sector->id,
                    'reporter_id' => $actor->id, 'related_shift_id' => $shiftId,
                    'category' => $data['category'], 'title' => $data['title'] ?? null,
                    'description' => $data['description'], 'location_description' => $data['location_description'] ?? null,
                    'reported_at' => CarbonImmutable::parse((string) $data['reported_at'])->utc()->toDateTimeString(),
                    'priority' => 'medium', 'status' => 'pending',
                ]);
                $followup = $report->followups()->create(['actor_id' => $actor->id, 'previous_status' => null,
                    'new_status' => 'pending', 'comment' => 'Reporte registrado.']);
                $this->storeFiles($report, $followup, $actor->id, $files, $stored);
                $notification = $this->notify($report, 'Recibimos tu reporte '.$report->report_number.'. Estado: Pendiente.');

                return [$report, $followup, $notification];
            });
        } catch (Throwable $exception) {
            $this->cleanup($stored);
            throw $exception;
        }
        // Outside file compensation: a delivery listener must never delete committed files.
        event(new ReportStatusChanged($report->id, $followup->id, [$notification->id]));

        return $this->details($report);
    }

    /** @param array<string, mixed> $data
     * @param  list<UploadedFile>  $files
     */
    public function followup(Report $report, array $data, array $files, Authenticatable $user): Report
    {
        $actor = $this->access->actor($user);
        $stored = [];
        try {
            [$updated, $followup, $notification] = DB::transaction(function () use ($report, $data, $files, $user, $actor, &$stored): array {
                $locked = Report::query()->lockForUpdate()->findOrFail($report->id);
                Gate::forUser($user)->authorize('manage-reports', $locked->sector);
                if ($locked->status !== $data['expected_status']) {
                    throw new ReportStateConflictException($locked->status);
                }
                $next = (string) $data['status'];
                if (in_array($locked->status, ['closed', 'rejected'], true)
                    || ($next !== $locked->status && (Report::NEXT[$locked->status] ?? null) !== $next)) {
                    throw ValidationException::withMessages(['status' => 'Sigue el orden Pendiente → En proceso → Resuelto → Cerrado. Los estados finales no se reabren.']);
                }
                $previous = $locked->status;
                $followup = $locked->followups()->create(['actor_id' => $actor->id,
                    'previous_status' => $previous, 'new_status' => $next, 'comment' => $data['comment']]);
                $locked->status = $next;
                if ($next === 'resolved' && $previous !== $next) {
                    $locked->resolved_at = now();
                }
                if ($next === 'closed') {
                    $locked->closed_at = now();
                }
                $locked->save();
                $this->storeFiles($locked, $followup, $actor->id, $files, $stored);
                $notification = $previous !== $next
                    ? $this->notify($locked, 'Tu reporte '.$locked->report_number.' cambió a '.$this->statusLabel($next).'.')
                    : null;

                return [$locked, $followup, $notification];
            });
        } catch (Throwable $exception) {
            $this->cleanup($stored);
            throw $exception;
        }
        if ($notification !== null) {
            event(new ReportStatusChanged($updated->id, $followup->id, [$notification->id]));
        }

        return $this->details($updated);
    }

    public function details(Report $report): Report
    {
        return $report->load(['sector', 'reporter', 'evidences', 'followups.actor', 'followups.evidences']);
    }

    /** @param list<UploadedFile> $files
     * @param  list<array{disk: string, key: string}>  $stored
     */
    private function storeFiles(Report $report, ReportFollowup $followup, int $actorId, array $files, array &$stored): void
    {
        $disk = (string) config('reports.evidence_disk');
        foreach ($files as $file) {
            $key = 'reports/'.$report->id.'/'.Str::uuid().'.'.$file->guessExtension();
            // Record the intended key before uploading, including partially failed writes.
            $stored[] = ['disk' => $disk, 'key' => $key];
            try {
                $path = Storage::disk($disk)->putFileAs('reports/'.$report->id, $file, basename($key));
                if ($path === false) {
                    throw new EvidenceStorageException;
                }
            } catch (Throwable $exception) {
                Log::error('Report evidence upload failed.', ['disk' => $disk, 'exception_class' => $exception::class]);
                throw new EvidenceStorageException('No se pudo guardar la evidencia. El reporte no se modificó.', previous: $exception);
            }
            $name = str_replace(["\r", "\n", '\\', '/'], '_', $file->getClientOriginalName());
            ReportEvidence::create([
                'report_id' => $report->id, 'followup_id' => $followup->id, 'uploaded_by' => $actorId,
                'file_name' => mb_substr($name, 0, 255), 'storage_key' => $path, 'storage_disk' => $disk,
                'mime_type' => $file->getMimeType(), 'file_size_bytes' => $file->getSize(), 'uploaded_at' => now(),
            ]);
        }
    }

    /** @param list<array{disk: string, key: string}> $stored */
    private function cleanup(array $stored): void
    {
        foreach ($stored as $file) {
            try {
                if (! Storage::disk($file['disk'])->delete($file['key'])) {
                    Log::error('Report evidence cleanup needs retry.', $file);
                }
            } catch (Throwable) {
                Log::error('Report evidence cleanup needs retry.', $file);
            }
        }
    }

    private function notify(Report $report, string $message): CommunityNotification
    {
        return CommunityNotification::create(['person_id' => $report->reporter_id, 'report_id' => $report->id,
            'channel' => 'in_app', 'status' => 'pending', 'message' => $message]);
    }

    private function statusLabel(string $status): string
    {
        return ['pending' => 'Pendiente', 'in_progress' => 'En proceso', 'resolved' => 'Resuelto',
            'closed' => 'Cerrado', 'rejected' => 'Rechazado'][$status] ?? $status;
    }
}
