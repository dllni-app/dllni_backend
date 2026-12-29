<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningWorkers\CleaningWorkerResource;
use App\Filament\Resources\Workers\WorkerResource;
use App\Models\Worker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;

final class CleaningWorkersLiveMapController
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(
            $request->user() && (WorkerResource::canViewAny() || CleaningWorkerResource::canViewAny()),
            403,
        );

        $workers = Worker::query()
            ->where('is_active', true)
            ->whereHas('user', static fn ($q) => $q->where('module_type', 'cleaning_worker'))
            ->with('user')
            ->orderBy('id')
            ->get();

        $workerIds = $workers->pluck('id')->all();
        $locations = $workerIds === []
            ? collect()
            : DB::table('worker_latest_locations')
                ->whereIn('worker_id', $workerIds)
                ->get()
                ->keyBy('worker_id');

        $activeAssignments = $workerIds === []
            ? collect()
            : CleaningBookingWorkerAssignment::query()
                ->whereIn('worker_id', $workerIds)
                ->whereIn('status', [
                    CleaningBookingWorkerAssignmentStatus::Accepted->value,
                    CleaningBookingWorkerAssignmentStatus::AwaitingStartVerification->value,
                    CleaningBookingWorkerAssignmentStatus::StartApproved->value,
                    CleaningBookingWorkerAssignmentStatus::InProgress->value,
                    CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value,
                    CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested->value,
                ])
                ->with('booking:id,booking_number,status')
                ->latest('id')
                ->get()
                ->unique('worker_id')
                ->keyBy('worker_id');

        $liveThreshold = now()->subMinutes(5);
        $items = [];
        $summary = [
            'total' => $workers->count(),
            'live' => 0,
            'stale' => 0,
            'disabled' => 0,
            'unknown' => 0,
        ];

        foreach ($workers as $worker) {
            $loc = $locations->get((int) $worker->id);
            $assignment = $activeAssignments->get((int) $worker->id);
            $booking = $assignment?->booking;

            $lat = $loc?->latitude !== null ? (float) $loc->latitude : null;
            $lng = $loc?->longitude !== null ? (float) $loc->longitude : null;
            $recordedAt = $loc?->recorded_at !== null ? Carbon::parse((string) $loc->recorded_at) : null;
            $heartbeatAt = $loc?->last_heartbeat_at !== null ? Carbon::parse((string) $loc->last_heartbeat_at) : $recordedAt;
            $disabledAt = $loc?->location_disabled_at !== null ? Carbon::parse((string) $loc->location_disabled_at) : null;
            $servicesEnabled = $loc !== null ? (bool) ($loc->location_services_enabled ?? true) : null;

            $gpsStatus = match (true) {
                $servicesEnabled === false => 'disabled',
                $lat === null || $lng === null => 'unknown',
                $heartbeatAt !== null && $heartbeatAt->greaterThanOrEqualTo($liveThreshold) => 'live',
                default => 'stale',
            };

            $summary[$gpsStatus]++;

            $gpsStatusLabel = match ($gpsStatus) {
                'live' => 'موقع مباشر نشط',
                'stale' => 'آخر موقع محفوظ (غير محدّث مؤخراً)',
                'disabled' => 'الموقع مغلق (إنذار)',
                default => 'لم يرسل موقعاً بعد',
            };

            $workerUrl = WorkerResource::canView($worker)
                ? WorkerResource::getUrl('view', ['record' => $worker])
                : (CleaningWorkerResource::canView($worker)
                    ? CleaningWorkerResource::getUrl('view', ['record' => $worker])
                    : null);

            $bookingUrl = $booking instanceof CleaningBooking && CleaningBookingResource::canView($booking)
                ? CleaningBookingResource::getUrl('view', ['record' => $booking])
                : null;

            $items[] = [
                'workerId' => (int) $worker->id,
                'name' => (string) ($worker->user?->name ?: $worker->first_name ?: 'عامل #'.$worker->id),
                'phone' => $worker->user?->phone,
                'isAvailable' => (bool) ($worker->is_active && ! $worker->is_suspended),
                'latitude' => $lat,
                'longitude' => $lng,
                'recordedAt' => $recordedAt?->toIso8601String(),
                'lastHeartbeatAt' => $heartbeatAt?->toIso8601String(),
                'locationServicesEnabled' => $servicesEnabled ?? true,
                'permissionState' => $loc?->permission_state,
                'locationDisabledAt' => $disabledAt?->toIso8601String(),
                'appState' => $loc?->app_state,
                'gpsStatus' => $gpsStatus,
                'gpsStatusLabel' => $gpsStatusLabel,
                'workerUrl' => $workerUrl,
                'activeBookingNumber' => $booking?->booking_number,
                'activeBookingUrl' => $bookingUrl,
            ];
        }

        // Prioritize disabled-GPS workers first, then live, then stale, then unknown.
        $order = ['disabled' => 0, 'live' => 1, 'stale' => 2, 'unknown' => 3];
        usort($items, static fn (array $a, array $b): int => ($order[$a['gpsStatus']] ?? 9) <=> ($order[$b['gpsStatus']] ?? 9));

        return response()->json([
            'data' => [
                'summary' => $summary,
                'workers' => $items,
                'updatedAt' => now()->toIso8601String(),
            ],
        ]);
    }
}
