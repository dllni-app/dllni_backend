<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Models\Dispute;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryDriverTrustLog;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Support\ResolvesDisputeStatus;

final class DriverTrustService
{
    use ResolvesDisputeStatus;

    public function __construct(
        private readonly DeliveryNotificationService $notifications,
        private readonly FinancialLedgerService $ledgerService,
        private readonly FinancialSuspensionService $suspensionService,
    ) {}

    public function incrementOpenDisputes(DeliveryDriver $driver): void
    {
        DeliveryDriver::query()
            ->whereKey($driver->id)
            ->increment('open_disputes_count');
    }

    public function decrementOpenDisputes(DeliveryDriver $driver): void
    {
        $this->syncOpenDisputesCount($driver);
    }

    public function applyDisputePenalty(DeliveryDriver $driver, Dispute $dispute, ?int $delta = null): void
    {
        if ((int) $dispute->delivery_incident_driver_id !== (int) $driver->id
            || ! DeliveryDisputeService::hasVerifiedParticipant($dispute)) {
            throw new \InvalidArgumentException('Dispute penalty requires the verified incident participant.');
        }
        $delta ??= (int) config('delivery.trust.dispute_penalty', 10);

        $this->adjustScore(
            driver: $driver,
            delta: -abs($delta),
            reason: 'dispute_penalty',
            relatedDisputeId: $dispute->id,
        );
    }

    public function recoverScore(DeliveryDriver $driver, int $points): void
    {
        $maxScore = (int) config('delivery.trust.max_score', 100);

        if ((int) $driver->trust_score >= $maxScore || (int) $driver->open_disputes_count > 0) {
            return;
        }

        $this->adjustScore(
            driver: $driver,
            delta: max(1, $points),
            reason: 'scheduled_recovery',
        );
    }

    public function handleDisputeOpened(DeliveryOrder $order, Dispute $dispute): void
    {
        $driver = $order->driver;

        if (! $driver instanceof DeliveryDriver) {
            return;
        }

        $this->incrementOpenDisputes($driver);
    }

    public function handleDisputeStatusChanged(DeliveryOrder $order, Dispute $dispute): void
    {
        $driver = $order->driver;

        if (! $driver instanceof DeliveryDriver) {
            return;
        }

        $current = $this->resolveDisputeStatus($dispute->status);

        if ($current === null || ! $current->isTerminal()) {
            return;
        }

        DB::transaction(function () use ($order, $dispute, $driver): void {
            // The admin decision owns the outer transaction; repeat effects are
            // serialized by dispute and driver for legacy callers as well.
            $lockedDispute = Dispute::query()->lockForUpdate()->findOrFail($dispute->id);
            if ((int) $lockedDispute->delivery_incident_driver_id !== (int) $driver->id
                || ! $lockedDispute->status?->isTerminal()) {
                return;
            }
            $lockedDriver = DeliveryDriver::query()->lockForUpdate()->findOrFail($driver->id);
            $this->syncOpenDisputesCount($lockedDriver);

            if ($lockedDispute->resolution === DisputeResolution::WorkerPenalty
                && DeliveryDisputeService::hasVerifiedParticipant($lockedDispute)
                && ! $this->hasPenaltyBeenApplied($lockedDriver, $lockedDispute)) {
                $this->applyDisputePenalty($lockedDriver, $lockedDispute);
                $this->recordDisputeFinancialPenalty($order, $lockedDispute);
            }
        }, 3);
    }

    private function syncOpenDisputesCount(DeliveryDriver $driver): void
    {
        $openDisputes = Dispute::query()
            ->where('booking_type', 'delivery_order')
            ->where('delivery_incident_driver_id', $driver->id)
            ->whereIn('status', [DisputeStatus::Open->value, DisputeStatus::UnderReview->value])
            ->count();

        // Do not silently erase a legacy open count if an unattributed case
        // could relate to this driver's current or historical assignment.
        $legacyOrders = DeliveryOrder::query()->where(fn ($q) => $q->where('driver_id', $driver->id)
            ->orWhereHas('assignmentAttempts', fn ($attempts) => $attempts->where('driver_id', $driver->id)->where('status', 'accepted')))->select('id');
        $hasLegacy = Dispute::query()->where('booking_type', 'delivery_order')
            ->whereNull('delivery_incident_company_id')
            ->whereIn('booking_id', $legacyOrders)
            ->whereIn('status', [DisputeStatus::Open->value, DisputeStatus::UnderReview->value])->exists();
        if ($hasLegacy) {
            $openDisputes = max($openDisputes, (int) $driver->open_disputes_count - 1);
        }

        DeliveryDriver::query()->whereKey($driver->id)->update(['open_disputes_count' => $openDisputes]);
    }

    private function hasPenaltyBeenApplied(DeliveryDriver $driver, Dispute $dispute): bool
    {
        return DeliveryDriverTrustLog::query()
            ->where('driver_id', $driver->id)
            ->where('related_dispute_id', $dispute->id)
            ->where('reason', 'dispute_penalty')
            ->exists();
    }

    private function recordDisputeFinancialPenalty(DeliveryOrder $order, Dispute $dispute): void
    {
        $amount = (float) config('delivery.financial.dispute_penalty_amount', 0);

        if ($amount <= 0) {
            return;
        }

        $order->loadMissing('company');
        $company = $order->company;

        if ($company === null) {
            return;
        }

        $transaction = $this->ledgerService->recordDisputePenaltyDebit($company, $dispute, $amount, auth()->id());

        if ($transaction !== null) {
            $account = $this->ledgerService->accountForCompany($company);
            $this->suspensionService->evaluateCompanyAccount($account->fresh(), $company);
        }
    }

    private function adjustScore(
        DeliveryDriver $driver,
        int $delta,
        string $reason,
        ?int $relatedDisputeId = null,
    ): void {
        DB::transaction(function () use ($driver, $delta, $reason, $relatedDisputeId): void {
            $lockedDriver = DeliveryDriver::query()->lockForUpdate()->find($driver->id);

            if (! $lockedDriver instanceof DeliveryDriver) {
                return;
            }

            $maxScore = (int) config('delivery.trust.max_score', 100);
            $scoreAfter = max(0, min($maxScore, (int) $lockedDriver->trust_score + $delta));

            if ($relatedDisputeId !== null && DeliveryDriverTrustLog::query()
                ->where('driver_id', $lockedDriver->id)->where('related_dispute_id', $relatedDisputeId)
                ->where('reason', $reason)->exists()) {
                return;
            }
            $actualDelta = $scoreAfter - (int) $lockedDriver->trust_score;
            if ($actualDelta === 0 && $relatedDisputeId === null) {
                return;
            }

            DeliveryDriverTrustLog::query()->create([
                'driver_id' => $lockedDriver->id,
                'reason' => $reason,
                'score_delta' => $actualDelta,
                'score_after' => $scoreAfter,
                'related_dispute_id' => $relatedDisputeId,
            ]);

            $lockedDriver->forceFill(['trust_score' => $scoreAfter])->save();

            if ($actualDelta !== 0) {
                DB::afterCommit(fn () => $this->notifications->notifyTrustScoreChanged($lockedDriver->fresh(), $actualDelta, $scoreAfter, $reason));
            }
        });
    }
}
