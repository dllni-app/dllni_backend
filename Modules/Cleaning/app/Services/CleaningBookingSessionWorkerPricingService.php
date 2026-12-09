<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;

final class CleaningBookingSessionWorkerPricingService
{
    public function __construct(
        private readonly CleaningPricingCalculator $pricingCalculator,
    ) {}

    /**
     * @return array{serviceShareAmount:float,travelFee:float,adminMarginAmount:float,workerAmount:float,currency:string}
     */
    public function quoteForNextSeat(
        CleaningBookingSession $session,
        Worker $worker,
        int $acceptedBefore,
    ): array {
        $booking = $session->relationLoaded('booking')
            ? $session->booking
            : $session->booking()->firstOrFail();

        if ($booking->contract_version === 'v3') {
            return DB::transaction(function () use ($booking, $session, $acceptedBefore): array {
                $lockedBooking = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
                $visit = $lockedBooking->sessions()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                [, $snapshot, $row, $basis, $revision] = app(CleaningV3LiveExtensionService::class)->effectivePrice($lockedBooking, $visit);
                app(CleaningV3ConfirmedVisitPrice::class)->assertPersisted($visit, $row, $basis, $revision);

                return $this->signedSeat($snapshot, $row, $basis, $acceptedBefore);
            }, 3);
        }

        $requiredWorkers = max(1, (int) ($session->required_workers ?? 1));
        $slot = min($requiredWorkers, max(1, $acceptedBefore + 1));
        $supervisorFee = min(max(0.0, (float) ($session->pricing_snapshot['supervisorFeeIncluded'] ?? 0)), max(0.0, (float) $session->base_price));
        $generalServiceTotal = max(0.0, (float) $session->base_price + (float) $session->addons_total - $supervisorFee);
        // Materials are an operational charge, not earnings for the attending workers.
        // Only subtract them when the persisted addon breakdown reconciles.
        if ($session->special_services_total !== null && $session->materials_total !== null
            && abs(round((float) $session->special_services_total + (float) $session->materials_total - (float) $session->addons_total, 2)) <= 0.01) {
            $generalServiceTotal = round(max(0.0, (float) $session->base_price + (float) $session->special_services_total - $supervisorFee), 2);
        }
        $targetAdminMargin = max(0.0, (float) $session->admin_margin_amount);

        if ($targetAdminMargin <= 0.0 && $generalServiceTotal > 0.0) {
            $targetAdminMargin = (float) $this->pricingCalculator
                ->provisional($generalServiceTotal, 0.0)['adminMargin'];
        }

        $serviceShare = $this->allocateSlotAmount($generalServiceTotal, $requiredWorkers, $slot);
        $adminMarginShare = $this->allocateSlotAmount($targetAdminMargin, $requiredWorkers, $slot);
        $travel = $this->travelForWorker($booking, $serviceShare, $worker);

        return [
            'serviceShareAmount' => round($serviceShare, 2),
            'travelFee' => round($travel, 2),
            'adminMarginAmount' => round($adminMarginShare, 2),
            // Platform margin is customer/platform money and is not deducted
            // a second time from the worker's service + travel entitlement.
            'workerAmount' => round(max(0.0, $serviceShare + $travel), 2),
            'currency' => (string) config('app.currency', 'SYP'),
        ];
    }

    /** Estimate an offered seat from the signed terms, not actual attendance or a payout. */
    private function signedSeat(array $snapshot, array $row, array $basis, int $acceptedBefore): array
    {
        app(CleaningV3CashSettlementBasis::class)->assertValid($snapshot);
        $workers = $row['pricedWorkers'];
        if ($acceptedBefore < 0 || $acceptedBefore >= $workers) {
            throw new DomainException('V3_WORKER_SEAT_UNAVAILABLE');
        }
        $cents = CleaningV3CashSettlementBasis::cents(...);
        $base = $cents($row['baseAmountSyp']) + $cents($row['addonsAmountSyp']);
        $labor = $base - $cents($basis['materialAmountSyp']);
        $travel = $cents($row['travelAmountSyp']);
        $policy = $snapshot['settlementBasis'];
        $commission = CleaningV3CashSettlementBasis::workerCommissionCents($policy, $basis, $base);
        $share = static fn (int $pool): int => intdiv($pool * ($acceptedBefore + 1), $workers)
            - intdiv($pool * $acceptedBefore, $workers);
        $service = $share($labor);
        $transport = $share($travel);
        $commissionShare = $share($commission);
        if (($policy['inclusiveCommission'] ?? false) === true) {
            $commissionShare = CleaningV3CashSettlementBasis::commissionForGrossPrefix($labor, $commission, intdiv($labor * ($acceptedBefore + 1), $workers))
                - CleaningV3CashSettlementBasis::commissionForGrossPrefix($labor, $commission, intdiv($labor * $acceptedBefore, $workers));
        }

        return [
            'serviceShareAmount' => $service / 100.0,
            'travelFee' => $transport / 100.0,
            'adminMarginAmount' => (($basis['commissionAdded'] ?? false) === true ? 0 : $commissionShare) / 100.0,
            'workerAmount' => ($service + $transport) / 100.0,
            'workerAmountSyp' => CleaningV3CashSettlementBasis::money($service + $transport),
            ...(($policy['inclusiveCommission'] ?? false) === true ? [
                'netWorkerAmountSyp' => CleaningV3CashSettlementBasis::money($service + $transport - $commissionShare),
                'netServiceShareAmount' => ($service - $commissionShare) / 100.0,
            ] : []),
            'currency' => 'SYP',
        ];
    }

    private function travelForWorker(CleaningBooking $booking, float $serviceShare, Worker $worker): float
    {
        // Only the configured per-worker allowance is used; location is irrelevant.
        $pricing = $this->pricingCalculator->finalizedForWorker(
            $serviceShare,
            0.0,
            $booking->address_latitude !== null ? (float) $booking->address_latitude : null,
            $booking->address_longitude !== null ? (float) $booking->address_longitude : null,
            $worker,
        );

        return (float) ($pricing['travelFee'] ?? 0.0);
    }

    private function allocateSlotAmount(float $total, int $slots, int $slot): float
    {
        if ($total <= 0.0) {
            return 0.0;
        }

        $slots = max(1, $slots);
        $slot = max(1, min($slots, $slot));
        $regularShare = round($total / $slots, 2);

        if ($slot < $slots) {
            return $regularShare;
        }

        return round(max(0.0, $total - ($regularShare * ($slots - 1))), 2);
    }
}
