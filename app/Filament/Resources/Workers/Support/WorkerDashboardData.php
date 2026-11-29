<?php

declare(strict_types=1);

namespace App\Filament\Resources\Workers\Support;

use App\Enums\WorkerCustomerRatingType;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Modules\Cleaning\Services\DepositService;
use Modules\Cleaning\Services\WorkerDispatchEligibilityService;
use Modules\Cleaning\Services\CleaningBookingSessionSolvencyService;

/** Read-only presentation of the existing account, funding and dispatch policies. */
final class WorkerDashboardData
{
    public static function accountStatus(Worker $worker): string
    {
        if ($worker->is_suspended) {
            return 'suspended';
        }
        return $worker->is_active && $worker->user?->is_active ? 'active' : 'inactive';
    }

    public static function accountQuery(Builder $query, string $status): Builder
    {
        return match ($status) {
            'suspended' => $query->where('is_suspended', true),
            'active' => $query->where('is_suspended', false)->where('is_active', true)
                ->whereHas('user', fn (Builder $user) => $user->where('is_active', true)),
            'inactive' => $query->where('is_suspended', false)->where(fn (Builder $q) => $q
                ->where('is_active', false)->orWhereDoesntHave('user', fn (Builder $user) => $user->where('is_active', true))),
            default => $query,
        };
    }

    public static function workTypes(): array
    {
        return [
            'cleaning' => __('cleaning_admin.worker_workspace.types.cleaning'),
            'events' => __('cleaning_admin.worker_workspace.types.events'),
            'hourly' => __('cleaning_admin.worker_workspace.types.hourly'),
        ];
    }

    public static function services(Worker $worker): array
    {
        return array_map(fn (string $type): string => self::workTypes()[$type], $worker->preferredWorkTypes());
    }

    public static function rating(Worker $worker): ?float
    {
        $worker->loadMissing('customerRatings');
        $ratings = $worker->customerRatings->where('rating_type', WorkerCustomerRatingType::CustomerToWorker)
            ->filter(fn ($rating) => $rating->rating >= 1 && $rating->rating <= 5);
        return $ratings->isEmpty() ? null : (float) $ratings->avg('rating');
    }

    public static function ratingCount(Worker $worker): int
    {
        $worker->loadMissing('customerRatings');
        return $worker->customerRatings->where('rating_type', WorkerCustomerRatingType::CustomerToWorker)
            ->filter(fn ($rating) => $rating->rating >= 1 && $rating->rating <= 5)->count();
    }

    public static function dispatchReason(Worker $worker): string
    {
        $account = self::accountStatus($worker);
        if ($account !== 'active') {
            return $account === 'suspended' ? 'worker_suspended' : 'worker_inactive';
        }
        if (self::fundingStatus($worker) === 'inactive') {
            return 'financial_account_closed';
        }
        return app(WorkerDispatchEligibilityService::class)->forNewRequests($worker)['reasonCode'];
    }

    public static function fundingStatus(Worker $worker): string
    {
        return app(DepositService::class)->fundingStatus($worker);
    }

    public static function capacity(Worker $worker): array
    {
        return app(CleaningBookingSessionSolvencyService::class)->capacitySummary($worker);
    }

    /** Evaluate the same existing policy as the displayed value, not an approximate SQL copy. */
    public static function matching(Builder $query, callable $predicate): Builder
    {
        $ids = [];
        (clone $query)->withoutEagerLoads()->with(['user', 'deposit'])->reorder()
            ->chunkById(200, function ($workers) use (&$ids, $predicate): void {
                foreach ($workers as $worker) {
                    if ($predicate($worker)) {
                        $ids[] = $worker->getKey();
                    }
                }
            }, 'workers.id', 'id');
        return $query->whereIn('workers.id', $ids);
    }
}
