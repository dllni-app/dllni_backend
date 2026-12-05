<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Models\Dispute;
use Modules\Delivery\Enums\DeliveryDriverAvailabilityStatus;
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
    public function __construct(
        private readonly FinancialLedgerService $ledgerService,
    ) {}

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
        $days = max(7, min($days, 90));
        $from = now()->startOfDay()->subDays($days - 1);
        $until = $from->copy()->addDays($days);
        $companyId = $company->id;

        $statusCounts = DeliveryOrder::query()
            ->where('company_id', $companyId)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $completedPerDay = DeliveryOrder::query()
            ->where('company_id', $companyId)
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

        $driversQuery = DeliveryDriver::query()->where('company_id', $companyId);
        $operationalDrivers = (clone $driversQuery)->where('is_active', true)->where('is_suspended', false);
        $activeDrivers = (clone $driversQuery)->whereHas('orders', fn ($q) => $q->activeAssignment());
        $eligible = DeliveryWorkEligibility::mayReceiveWork($company);

        $driverAvailability = [
            'available' => $eligible ? (clone $operationalDrivers)->whereDoesntHave('orders', fn ($q) => $q->activeAssignment())->where('availability_status', 'available')->count() : 0,
            'busy' => (clone $activeDrivers)->count(),
            'offline' => $eligible ? (clone $operationalDrivers)->whereDoesntHave('orders', fn ($q) => $q->activeAssignment())->where('availability_status', '!=', 'available')->count() : 0,
            'suspended' => (clone $driversQuery)->whereDoesntHave('orders', fn ($q) => $q->activeAssignment())->where('is_active', true)->where(fn ($q) => $eligible ? $q->where('is_suspended', true) : $q)->count(),
            'inactive' => (clone $driversQuery)->whereDoesntHave('orders', fn ($q) => $q->activeAssignment())->where('is_active', false)->count(),
            'total' => (clone $driversQuery)->count(),
        ];

        $financial = [];
        if ($includeFinancial) {
            $account = $this->ledgerService->accountForCompany($company);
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

        $orderIds = DeliveryOrder::query()
            ->where('company_id', $companyId)
            ->select('id');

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
            'performance' => $this->performance($companyId, $from, $until),
        ];
    }

    private function performance(int $companyId, $from, $until): array
    {
        $base = DeliveryOrder::query()->where('company_id', $companyId);
        $cohort = (clone $base)->where('created_at', '>=', $from)->where('created_at', '<', $until);
        $cohortTotal = (clone $cohort)->count();
        $assigned = (clone $cohort)->where(fn ($query) => $query->whereNotNull('accepted_at')->orWhereHas('assignmentAttempts', fn ($attempts) => $attempts->where('status', 'accepted')))->count();
        $stopped = (clone $cohort)->where('status', 'stopped')->whereNull('accepted_at')->whereDoesntHave('assignmentAttempts', fn ($attempts) => $attempts->where('status', 'accepted'))->count();
        $counts = [
            'created' => $cohortTotal, 'assigned' => $assigned, 'stopped' => $stopped,
            'completed' => (clone $base)->where('completed_at', '>=', $from)->where('completed_at', '<', $until)->count(),
            'cancelled' => (clone $base)->where('status', 'cancelled')->where('cancelled_at', '>=', $from)->where('cancelled_at', '<', $until)->count(),
            'returned' => (clone $base)->where('returned_to_merchant_at', '>=', $from)->where('returned_to_merchant_at', '<', $until)->count(),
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
