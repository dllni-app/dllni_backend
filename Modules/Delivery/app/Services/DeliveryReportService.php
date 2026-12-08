<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Models\Dispute;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Enums\DeliveryFinancialTransactionType;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Models\DeliveryOrderEvent;
use Modules\Delivery\Support\DeliveryWorkEligibility;

final class DeliveryReportService
{
    /**
     * @return array{
     *     statusCounts: array<string, int>,
     *     completedPerDay: array<string, int>,
     *     driverAvailability: array<string, int>,
     *     financial: array<string, float|string|null>,
     *     disputesCount: int,
     *     openDisputesCount: int,
     *     periodDays: int,
     * }
     */
    public function summary(DeliveryCompany $company, int $days = 30, bool $includeFinancial = true): array
    {
        return $this->scopedSummary($company, $days, $includeFinancial);
    }

    /** Platform callers must authorize the scope. Finance is presented separately by currency. */
    public function platformSummary(?DeliveryCompany $company, int $days = 30, ?string $sourceType = null): array
    {
        return $this->scopedSummary($company, $days, false, $sourceType);
    }

    private function scopedSummary(?DeliveryCompany $company, int $days, bool $includeFinancial, ?string $sourceType = null): array
    {
        $days = max(7, min($days, 90));
        $from = now()->startOfDay()->subDays($days - 1);
        $until = $from->copy()->addDays($days);
        $companyId = $company?->id;
        $orders = DeliveryOrder::query()->when($companyId !== null, fn (Builder $query) => $query->where('company_id', $companyId));
        match ($sourceType) {
            'restaurant_order', 'supermarket_order' => $orders->where('source_type', $sourceType),
            default => null,
        };

        $statusCounts = (clone $orders)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $completedPerDay = (clone $orders)
            ->where('status', DeliveryOrderStatus::Completed->value)
            ->where('completed_at', '>=', $from)
            ->where('completed_at', '<', $until)
            ->selectRaw('DATE(completed_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('total', 'day')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $dailyCounts = [];
        for ($day = $from->copy(); $day->lt($until); $day = $day->addDay()) {
            $date = $day->toDateString();
            $dailyCounts[$date] = $completedPerDay[$date] ?? 0;
        }
        $completedPerDay = $dailyCounts;

        // Availability is a current fleet snapshot, not filtered by order source.
        $driversQuery = DeliveryDriver::query()->when($companyId !== null, fn (Builder $query) => $query->where('company_id', $companyId));
        $eligible = $company === null ? null : DeliveryWorkEligibility::mayReceiveWork($company);
        $driverAvailability = [];
        foreach (['available', 'busy', 'offline', 'restricted', 'inactive'] as $state) {
            $driverAvailability[$state === 'restricted' ? 'suspended' : $state] = DeliveryWorkEligibility::driverStatusQuery(clone $driversQuery, $state, $eligible)->count();
        }
        $driverAvailability['total'] = (clone $driversQuery)->count();

        $financial = [];
        $account = $includeFinancial && $company !== null
            ? $company->financialAccounts()->where('currency', (string) config('delivery.pricing.default_currency', 'SYP'))->first()
            : null;
        if ($account !== null) {
            $feesInPeriod = (float) DeliveryFinancialTransaction::query()
                ->where('account_id', $account->id)
                ->where('transaction_type', DeliveryFinancialTransactionType::OrderFeeDebit->value)
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $until)
                ->sum('amount');
            $financial = [
                'currentBalance' => (float) $account->current_balance,
                'financialLimit' => (float) $account->financial_limit,
                'currency' => $account->currency,
                'feesInPeriod' => $feesInPeriod,
                'isSuspended' => (bool) $account->is_suspended,
            ];
        }

        $orderIds = (clone $orders)->select('id');

        $disputesCount = Dispute::query()
            ->where('booking_type', 'delivery_order')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->whereIn('booking_id', $orderIds)
            ->count();

        $openDisputesCount = Dispute::query()
            ->where('booking_type', 'delivery_order')
            ->whereIn('booking_id', $orderIds)
            ->whereIn('status', ['open', 'under_review'])
            ->count();

        return [
            'statusCounts' => $statusCounts,
            'completedPerDay' => $completedPerDay,
            'driverAvailability' => $driverAvailability,
            'financial' => $financial,
            'disputesCount' => $disputesCount,
            'openDisputesCount' => $openDisputesCount,
            'periodDays' => $days,
            'from' => $from->toDateString(),
            'through' => $until->copy()->subDay()->toDateString(),
            'performance' => $this->performance($orders, $from, $until),
        ];
    }

    private function performance(Builder $base, $from, $until): array
    {
        $cohort = (clone $base)->where('created_at', '>=', $from)->where('created_at', '<', $until);
        $cohortTotal = (clone $cohort)->count();
        $assigned = (clone $cohort)->where(fn ($query) => $query->whereNotNull('accepted_at')->orWhereHas('assignmentAttempts', fn ($attempts) => $attempts->where('status', 'accepted')))->count();
        $stopped = (clone $cohort)->where('status', 'stopped')->whereNull('accepted_at')->whereDoesntHave('assignmentAttempts', fn ($attempts) => $attempts->where('status', 'accepted'))->count();
        $counts = [
            'created' => $cohortTotal, 'assigned' => $assigned, 'stopped' => $stopped,
            'completed' => (clone $base)->where('status', DeliveryOrderStatus::Completed->value)->where('completed_at', '>=', $from)->where('completed_at', '<', $until)->count(),
            'cancelled' => (clone $base)->where('status', 'cancelled')->where('cancelled_at', '>=', $from)->where('cancelled_at', '<', $until)->count(),
            'returned' => (clone $base)->where('status', DeliveryOrderStatus::ReturnedToMerchant->value)->where('returned_to_merchant_at', '>=', $from)->where('returned_to_merchant_at', '<', $until)->count(),
        ];
        $counts['unassigned_other'] = max(0, $cohortTotal - $assigned - $stopped);
        $samples = ['assignment' => ['sum' => 0, 'n' => 0], 'preparation_delay' => ['sum' => 0, 'n' => 0], 'pickup' => ['sum' => 0, 'n' => 0], 'delivery' => ['sum' => 0, 'n' => 0]];
        $observe = static function (string $key, $start, $end, bool $delay = false) use (&$samples): void {
            if ($start === null || $end === null) {
                return;
            }
            $seconds = $end->getTimestamp() - $start->getTimestamp();
            if ($seconds < 0 && ! $delay) {
                return;
            }
            $samples[$key]['sum'] += $delay ? max(0, $seconds) : $seconds;
            $samples[$key]['n']++;
        };
        (clone $base)->where(fn ($q) => $q->whereBetween('accepted_at', [$from, $until])->orWhereBetween('merchant_ready_at', [$from, $until])->orWhereBetween('picked_up_at', [$from, $until])->orWhereBetween('delivered_at', [$from, $until]))
            ->chunkById(200, function ($rows) use ($from, $until, $observe): void {
                $dispatchStarts = DeliveryOrderEvent::query()->whereIn('order_id', $rows->pluck('id'))->where('to_status', 'searching_for_driver')->selectRaw('order_id, MIN(created_at) AS dispatch_start')->groupBy('order_id')->pluck('dispatch_start', 'order_id');
                $within = fn ($date) => $date !== null && $date->gte($from) && $date->lt($until);
                foreach ($rows as $order) {
                    if ($within($order->accepted_at) && isset($dispatchStarts[$order->id])) {
                        $observe('assignment', \Illuminate\Support\Carbon::parse($dispatchStarts[$order->id]), $order->accepted_at);
                    }
                    if ($within($order->merchant_ready_at)) {
                        $observe('preparation_delay', $order->estimated_ready_at, $order->merchant_ready_at, true);
                    }
                    if ($within($order->picked_up_at)) {
                        $observe('pickup', $order->accepted_at, $order->picked_up_at);
                    }
                    if ($within($order->delivered_at)) {
                        $observe('delivery', $order->picked_up_at, $order->delivered_at);
                    }
                }
            });
        $durations = [];
        foreach ($samples as $name => $sample) {
            $durations[$name] = ['averageMinutes' => $sample['n'] > 0 ? round($sample['sum'] / $sample['n'] / 60, 1) : null, 'samples' => $sample['n']];
        }
        return ['counts' => $counts, 'durations' => $durations,
            'assignmentRate' => $cohortTotal > 0 ? round(100 * $assigned / $cohortTotal, 1) : null,
            'returnRate' => $counts['completed'] + $counts['returned'] > 0 ? round(100 * $counts['returned'] / ($counts['completed'] + $counts['returned']), 1) : null];
    }
}
