<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\SystemAlertStatus;
use App\Filament\Resources\SystemAlerts\SystemAlertResource;
use App\Models\SystemAlert;
use App\Models\User;
use App\Models\Worker;
use App\Support\DashboardAdminRecipients;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

final class WorkerLocationAlertService
{
    public function reportDisabled(
        Worker $worker,
        string $reason,
        ?string $permissionState,
        bool $locationServicesEnabled,
        ?object $latestRow = null,
    ): SystemAlert {
        $worker->loadMissing('user');
        $workerName = (string) ($worker->user?->name ?: $worker->first_name ?: 'عامل #'.$worker->id);
        $workerPhone = (string) ($worker->user?->phone ?: 'لا يوجد هاتف');

        $reasonLabel = match ($reason) {
            'location_services_off' => 'إغلاق خدمة الموقع (GPS) على الهاتف',
            'permission_denied', 'permission_denied_forever' => 'سحب أو رفض صلاحية الوصول للموقع',
            default => 'توقف إرسال الموقع من تطبيق العامل',
        };

        $message = sprintf(
            'قام العامل %s (%s) بـ %s.',
            $workerName,
            $workerPhone,
            $reasonLabel,
        );

        $payload = [
            'worker_id' => (int) $worker->id,
            'worker_name' => $workerName,
            'worker_phone' => $worker->user?->phone,
            'reason' => $reason,
            'reason_label' => $reasonLabel,
            'location_services_enabled' => $locationServicesEnabled,
            'permission_state' => $permissionState,
            'last_latitude' => $latestRow?->latitude !== null ? (float) $latestRow->latitude : null,
            'last_longitude' => $latestRow?->longitude !== null ? (float) $latestRow->longitude : null,
            'last_recorded_at' => $latestRow?->recorded_at !== null ? (string) $latestRow->recorded_at : null,
            'last_reported_at' => now()->toIso8601String(),
            'message' => $message,
        ];

        $existing = DB::transaction(function () use ($worker, $payload): array {
            $open = SystemAlert::query()
                ->where('booking_type', 'worker')
                ->where('booking_id', $worker->id)
                ->where('alert_type', AlertType::WorkerLocationDisabled->value)
                ->whereIn('status', [SystemAlertStatus::New->value, SystemAlertStatus::Acknowledged->value])
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($open instanceof SystemAlert) {
                $open->forceFill([
                    'payload' => array_merge(is_array($open->payload) ? $open->payload : [], $payload),
                ])->save();

                return ['alert' => $open, 'created' => false];
            }

            $created = SystemAlert::query()->create([
                'booking_id' => $worker->id,
                'booking_type' => 'worker',
                'alert_type' => AlertType::WorkerLocationDisabled->value,
                'severity' => AlertSeverity::High->value,
                'status' => SystemAlertStatus::New->value,
                'payload' => $payload,
            ]);

            return ['alert' => $created, 'created' => true];
        });

        /** @var SystemAlert $alert */
        $alert = $existing['alert'];

        if ($existing['created']) {
            $this->notifyAdmins($alert, $workerName, $workerPhone, $reasonLabel);
        }

        return $alert;
    }

    public function resolveIfOpen(Worker $worker): int
    {
        return SystemAlert::query()
            ->where('booking_type', 'worker')
            ->where('booking_id', $worker->id)
            ->where('alert_type', AlertType::WorkerLocationDisabled->value)
            ->whereIn('status', [SystemAlertStatus::New->value, SystemAlertStatus::Acknowledged->value])
            ->update([
                'status' => SystemAlertStatus::Resolved->value,
                'resolved_at' => now(),
                'resolution_note' => 'تمت إعادة تفعيل خدمة الموقع وإرسال إحداثيات جديدة من تطبيق العامل.',
                'updated_at' => now(),
            ]);
    }

    private function notifyAdmins(SystemAlert $alert, string $workerName, string $workerPhone, string $reasonLabel): void
    {
        $recipients = DashboardAdminRecipients::all()
            ->merge(
                User::query()
                    ->where('is_active', true)
                    ->whereNull('module_type')
                    ->whereHas('roles', static fn ($q) => $q->whereIn('name', ['Cleaning Ops Manager', 'Customer Support']))
                    ->get(),
            )
            ->unique('id')
            ->filter(static fn (User $user): bool => (bool) $user->is_active)
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $notification = Notification::make()
            ->danger()
            ->title('إنذار: إغلاق موقع العامل')
            ->body("العامل {$workerName} ({$workerPhone}) — {$reasonLabel}");

        try {
            $url = SystemAlertResource::getUrl('view', ['record' => $alert]);
            $notification->actions([
                Action::make('viewAlert')
                    ->label('عرض التنبيه')
                    ->url($url),
            ]);
        } catch (\Throwable) {
            // Route generation may be unavailable in isolated CLI contexts.
        }

        $notification->sendToDatabase($recipients);
    }
}
