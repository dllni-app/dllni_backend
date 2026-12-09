<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Support;

use App\Enums\UserModuleType;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Cleaning\Services\WorkerComplianceCollectionPolicy;

final class WorkerGpsIndicator
{
    public static function canView(): bool
    {
        return auth()->user()?->can('cleaning.worker_compliance.overview.view') ?? false;
    }

    public static function withHealth(Builder $query): Builder
    {
        if (! self::canView()) {
            return $query;
        }

        return $query->with(['gpsHealth' => fn ($health) => $health->select([
            'worker_id', 'is_enrolled', 'epoch', 'platform', 'build', 'notice_version',
            'lease_expires_at', 'revoked_at', 'last_contact_at',
            'last_reported_permission_state', 'last_reported_location_services_enabled',
        ])]);
    }

    public static function status(Worker $worker): string
    {
        $health = $worker->relationLoaded('gpsHealth') ? $worker->gpsHealth : null;

        if (! self::canView() || $worker->user?->module_type !== UserModuleType::CleaningWorker
            || ! $worker->is_active || $worker->is_suspended
            || $health === null || ! $health->is_enrolled || $health->epoch === null
            || $health->revoked_at !== null || ! $health->lease_expires_at?->isFuture()
            || $health->notice_version !== config('cleaning.worker_compliance.notice_version')
            || ! WorkerComplianceCollectionPolicy::allows($health->platform, $health->build)
            || $health->last_contact_at === null
            || $health->last_contact_at->lt(now()->subMinutes(5))) {
            return 'unknown';
        }

        if ($health->last_reported_location_services_enabled === false) {
            return 'disabled';
        }

        if ($health->last_reported_location_services_enabled !== true) {
            return 'unknown';
        }

        return WorkerComplianceCollectionPolicy::hasLocationPermission($health->last_reported_permission_state, true)
            ? 'enabled'
            : 'permission';
    }

    public static function name(Worker $worker, string $name): HtmlString|string
    {
        if (! self::canView() || $worker->user?->module_type !== UserModuleType::CleaningWorker) {
            return $name;
        }

        $status = self::status($worker);
        $color = match ($status) {
            'enabled' => '#22c55e',
            'disabled' => '#ef4444',
            'permission' => '#f59e0b',
            default => '#9ca3af',
        };
        $label = e(__('worker_compliance.gps.'.$status));

        return new HtmlString('<span style="display:inline-flex;align-items:center;gap:0.5rem">'
            .'<span role="img" aria-label="'.$label.'" data-gps-status="'.$status.'" title="'.$label.'" style="display:inline-block;width:9px;height:9px;flex-shrink:0;border-radius:50%;background-color:'.$color.'"></span>'
            .'<span>'.e($name).'</span></span>');
    }
}
