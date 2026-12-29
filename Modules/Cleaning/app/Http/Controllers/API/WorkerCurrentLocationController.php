<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Services\WorkerLocationAlertService;

final readonly class WorkerCurrentLocationController
{
    public function __construct(
        private WorkerLocationAlertService $alerts,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $worker = $request->user()?->worker;
        if ($worker === null) {
            return response()->json(['message' => 'حساب العامل غير متاح.'], 403);
        }

        $locationEnabledInput = $request->has('location_services_enabled')
            ? $request->boolean('location_services_enabled')
            : true;
        $permissionInput = $request->input('permission_state');
        $permissionDenied = in_array($permissionInput, ['denied', 'denied_forever'], true);
        $isLocationDisabled = ! $locationEnabledInput || $permissionDenied;

        $validated = $request->validate([
            'latitude' => [$isLocationDisabled ? 'nullable' : 'required', 'numeric', 'between:-90,90'],
            'longitude' => [$isLocationDisabled ? 'nullable' : 'required', 'numeric', 'between:-180,180'],
            'location_services_enabled' => ['sometimes', 'boolean'],
            'permission_state' => ['nullable', 'string', 'in:always,while_in_use,denied,denied_forever,unknown'],
            'accuracy_m' => ['nullable', 'numeric', 'between:0,20000'],
            'app_state' => ['nullable', 'string', 'in:foreground,background'],
        ]);

        $now = now();
        $existing = DB::table('worker_latest_locations')
            ->where('worker_id', (int) $worker->id)
            ->first();

        if ($isLocationDisabled) {
            $reason = ! $locationEnabledInput
                ? 'location_services_off'
                : ($permissionInput === 'denied_forever' ? 'permission_denied_forever' : 'permission_denied');

            DB::table('worker_latest_locations')->updateOrInsert(
                ['worker_id' => (int) $worker->id],
                [
                    'latitude' => $existing?->latitude,
                    'longitude' => $existing?->longitude,
                    'recorded_at' => $existing?->recorded_at,
                    'location_services_enabled' => false,
                    'permission_state' => $validated['permission_state'] ?? ($locationEnabledInput ? 'denied' : $existing?->permission_state),
                    'location_disabled_at' => $existing?->location_disabled_at ?? $now,
                    'last_heartbeat_at' => $now,
                    'app_state' => $validated['app_state'] ?? $existing?->app_state,
                    'updated_at' => $now,
                ],
            );

            $alert = $this->alerts->reportDisabled(
                worker: $worker,
                reason: $reason,
                permissionState: $validated['permission_state'] ?? null,
                locationServicesEnabled: $locationEnabledInput,
                latestRow: $existing,
            );

            return response()->json([
                'message' => 'تم تسجيل إغلاق خدمة الموقع وإرسال إنذار للإدارة.',
                'locationServicesEnabled' => false,
                'alertActive' => true,
                'alertId' => $alert->id,
            ]);
        }

        DB::table('worker_latest_locations')->updateOrInsert(
            ['worker_id' => (int) $worker->id],
            [
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
                'recorded_at' => $now,
                'location_services_enabled' => true,
                'permission_state' => $validated['permission_state'] ?? $existing?->permission_state ?? 'always',
                'location_disabled_at' => null,
                'last_heartbeat_at' => $now,
                'accuracy_m' => $validated['accuracy_m'] ?? null,
                'app_state' => $validated['app_state'] ?? $existing?->app_state,
                'updated_at' => $now,
            ],
        );

        $this->alerts->resolveIfOpen($worker);

        return response()->json([
            'message' => 'تم تحديث موقع العامل.',
            'locationServicesEnabled' => true,
            'alertActive' => false,
        ]);
    }
}
