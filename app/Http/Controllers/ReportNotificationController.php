<?php

namespace App\Http\Controllers;

use App\Models\CommunityNotification;
use App\Services\ReportAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportNotificationController extends Controller
{
    public function __construct(private ReportAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $actorId = $this->actorId($request);

        return response()->json(['data' => CommunityNotification::query()->where('person_id', $actorId)
            ->whereNotNull('report_id')->where('channel', 'in_app')->whereIn('status', ['pending', 'sent'])
            ->orderByDesc('id')->limit(20)->get(['id', 'report_id', 'message', 'status', 'sent_at', 'created_at'])]);
    }

    public function delivered(Request $request, int $notification): JsonResponse
    {
        $actorId = $this->actorId($request);
        $record = DB::transaction(function () use ($actorId, $notification): CommunityNotification {
            $record = CommunityNotification::query()->whereKey($notification)->where('person_id', $actorId)
                ->whereNotNull('report_id')->where('channel', 'in_app')->whereIn('status', ['pending', 'sent'])->lockForUpdate()->firstOrFail();
            if ($record->status === 'pending') {
                $record->update(['status' => 'sent', 'sent_at' => now()]);
            }

            return $record;
        });

        return response()->json(['data' => ['id' => $record->id, 'status' => $record->status, 'sent_at' => $record->sent_at?->toIso8601String()]]);
    }

    private function actorId(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof Authenticatable, 401);

        return $this->access->actor($user)->id;
    }
}
