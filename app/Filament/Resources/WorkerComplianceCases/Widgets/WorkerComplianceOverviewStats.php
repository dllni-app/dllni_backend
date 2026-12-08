<?php

declare(strict_types=1);

namespace App\Filament\Resources\WorkerComplianceCases\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Services\WorkerComplianceCollectionPolicy;

final class WorkerComplianceOverviewStats extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return auth()->user()?->can('cleaning.worker_compliance.overview.view') ?? false;
    }

    protected function getStats(): array
    {
        $now = now();
        $states = DB::table('worker_compliance_states')->where('is_enrolled', true);
        $sessions = (clone $states)
            ->whereNotNull('epoch')->whereNull('revoked_at')
            ->where('lease_expires_at', '>', $now)
            ->where('notice_version', config('cleaning.worker_compliance.notice_version'))
            ->whereIn('platform', config('cleaning.worker_compliance.enabled_platforms', []))
            ->whereIn('worker_id', \App\Models\Worker::query()->where('is_active', true)
                ->where('is_suspended', false)->select('id'));
        $enrolled = (clone $states)->count();
        $active = 0;
        $recent = 0;
        if (WorkerComplianceCollectionPolicy::hasSecureConfiguration()) {
            // Only aggregate health metadata; never fetch raw location samples.
            // Compare build versions with the same policy used by the API.
            $groups = $sessions->select('platform', 'build')
                ->selectRaw('COUNT(*) AS total')
                ->selectRaw(
                    'SUM(CASE WHEN last_contact_at >= ? AND last_reported_permission_state = ? AND last_reported_location_services_enabled = ? THEN 1 ELSE 0 END) AS recent',
                    [$now->copy()->subMinutes(15), 'always', true],
                )
                ->groupBy('platform', 'build')
                ->get();
            foreach ($groups as $group) {
                if (! WorkerComplianceCollectionPolicy::allows($group->platform, $group->build)) {
                    continue;
                }
                $active += (int) $group->total;
                $recent += (int) $group->recent;
            }
        }

        return [
            Stat::make(__('worker_compliance.overview.enrolled'), $enrolled)
                ->icon('heroicon-o-user-group')
                ->color('primary'),
            Stat::make(__('worker_compliance.overview.recent_contact'), $recent)
                ->icon('heroicon-o-signal')
                ->color('success'),
            Stat::make(__('worker_compliance.overview.stale'), $active - $recent)
                ->description(__('worker_compliance.overview.stale_description'))
                ->icon('heroicon-o-clock')
                ->color('warning'),
            Stat::make(__('worker_compliance.overview.unknown'), max(0, $enrolled - $active))
                ->icon('heroicon-o-question-mark-circle')
                ->color('gray'),
            Stat::make(__('worker_compliance.overview.unresolved'), DB::table('worker_compliance_review_cases')->whereIn('status', ['new', 'under_review'])->count())
                ->icon('heroicon-o-exclamation-triangle')
                ->color('danger'),
        ];
    }
}
