<?php

namespace App\Http\Controllers;

use App\Exceptions\EvidenceStorageException;
use App\Exceptions\ReportStateConflictException;
use App\Http\Requests\ListReportsRequest;
use App\Http\Requests\StoreReportFollowupRequest;
use App\Http\Requests\StoreReportRequest;
use App\Http\Resources\ReportResource;
use App\Models\Report;
use App\Models\ReportEvidence;
use App\Models\Sector;
use App\Services\ReportAccess;
use App\Services\ReportService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ReportController extends Controller
{
    public function __construct(private ReportService $service, private ReportAccess $access) {}

    public function page(): View
    {
        return view('reports.index', ['canCreate' => Gate::allows('create-reports'), 'timezone' => (string) config('shifts.timezone')]);
    }

    public function sectors(): JsonResponse
    {
        return response()->json(['data' => Sector::query()->where('status', 'active')->orderBy('name')->get(['id', 'name'])]);
    }

    public function index(ListReportsRequest $request): AnonymousResourceCollection
    {
        $query = $this->access->visible($this->user($request))->with(['sector', 'reporter']);
        foreach (['sector_id', 'status'] as $field) {
            $value = $request->validated($field);
            if ($value !== null) {
                $query->where($field, $value);
            }
        }

        return ReportResource::collection($query->orderByDesc('reported_at')->orderByDesc('id')
            ->paginate((int) $request->validated('per_page', 10))->withQueryString());
    }

    public function show(Request $request, Report $report): ReportResource
    {
        $this->access->authorizeView($report, $this->user($request));

        return new ReportResource($this->service->details($report));
    }

    public function store(StoreReportRequest $request): JsonResponse
    {
        try {
            $report = $this->service->create($request->safe()->except('evidences'), $this->files($request), $this->user($request));
        } catch (EvidenceStorageException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return (new ReportResource($report))->additional(['message' => 'Reporte registrado. Guarda tu número de reporte.'])
            ->response()->setStatusCode(201);
    }

    public function followup(StoreReportFollowupRequest $request, Report $report): JsonResponse
    {
        try {
            $updated = $this->service->followup($report, $request->safe()->except('evidences'), $this->files($request), $this->user($request));
        } catch (ReportStateConflictException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'current_status' => $exception->currentStatus], 409);
        } catch (EvidenceStorageException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        return (new ReportResource($updated))->additional(['message' => 'Seguimiento registrado.'])->response()->setStatusCode(201);
    }

    public function download(Request $request, ReportEvidence $evidence): StreamedResponse|JsonResponse
    {
        $this->access->authorizeView($evidence->report, $this->user($request));
        try {
            $exists = Storage::disk($evidence->storage_disk)->exists($evidence->storage_key);
        } catch (Throwable) {
            return response()->json(['message' => 'La evidencia no está disponible temporalmente.'], 503);
        }
        abort_unless($exists, 404);
        try {
            return Storage::disk($evidence->storage_disk)->download($evidence->storage_key, $evidence->file_name,
                ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
        } catch (Throwable $exception) {
            Log::error('Report evidence download failed.', ['evidence_id' => $evidence->id, 'exception_class' => $exception::class]);

            return response()->json(['message' => 'La evidencia no está disponible temporalmente.'], 503);
        }
    }

    private function user(Request $request): Authenticatable
    {
        $user = $request->user();
        abort_unless($user instanceof Authenticatable, 401);

        return $user;
    }

    /** @return list<UploadedFile> */
    private function files(Request $request): array
    {
        $files = $request->file('evidences', []);

        return is_array($files) ? array_values($files) : [];
    }
}
