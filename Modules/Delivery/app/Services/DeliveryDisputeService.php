<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Enums\DisputeStatus;
use App\Models\Dispute;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Support\ResolvesDisputeStatus;

final class DeliveryDisputeService
{
    use ResolvesDisputeStatus;

    public function __construct(
        private readonly DeliveryNotificationService $notifications,
        private readonly DriverTrustService $trustService,
    ) {}

    /**
     * Capture the recorded assignment at opening, not a later mutable driver ID.
     * A prior recovery or conflicting accepted assignment needs incident review.
     * No automatic backfill or assumption of fault.
     */
    public function captureAttribution(Dispute $dispute): void
    {
        $order = DeliveryOrder::query()->find($dispute->booking_id);
        $companyId = $order?->company_id;
        $driverId = null;
        $attemptId = null;
        if ($order?->driver_id !== null && $companyId !== null
            && DeliveryDriver::query()->whereKey($order->driver_id)->where('company_id', $companyId)->exists()
            && ! $order->events()->where('payload->action', 'RECOVER_ASSIGNMENT')->exists()
            && ! $order->assignmentAttempts()->where('status', 'accepted')->where('driver_id', '!=', $order->driver_id)->exists()) {
            $driverId = $order->driver_id;
            $attemptId = $order->assignmentAttempts()->where('status', 'accepted')->where('driver_id', $driverId)
                ->latest('id')->value('id');
        }

        $dispute->forceFill([
            'delivery_incident_company_id' => $companyId,
            'delivery_incident_driver_id' => $driverId,
            'delivery_incident_assignment_id' => $attemptId,
        ]);
    }

    /** Only persisted, coherent incident evidence can identify a penalty recipient. */
    public static function hasVerifiedParticipant(Dispute $dispute): bool
    {
        if ($dispute->booking_type !== 'delivery_order' || $dispute->delivery_incident_company_id === null
            || $dispute->delivery_incident_driver_id === null) {
            return false;
        }
        $companyId = (int) $dispute->delivery_incident_company_id;
        $driverId = (int) $dispute->delivery_incident_driver_id;
        if (! DeliveryCompany::query()->whereKey($companyId)->exists()
            || ! DeliveryDriver::query()->whereKey($driverId)->where('company_id', $companyId)->exists()
            || ! DeliveryOrder::query()->whereKey($dispute->booking_id)->where('company_id', $companyId)->exists()) {
            return false;
        }
        // Older captured snapshots may have no accepted-attempt ID; do not
        // invent one or substitute the order's current driver after recovery.
        return $dispute->delivery_incident_assignment_id === null
            || \Modules\Delivery\Models\DeliveryAssignmentAttempt::query()
                ->whereKey($dispute->delivery_incident_assignment_id)
                ->where('order_id', $dispute->booking_id)->where('driver_id', $driverId)->where('status', 'accepted')->exists();
    }

    public function handleCreated(Dispute $dispute): void
    {
        $order = $this->resolveOrder($dispute);

        if (! $order instanceof DeliveryOrder) {
            return;
        }

        $this->trustService->handleDisputeOpened($order, $dispute);
        DB::afterCommit(fn () => $this->notifications->notifyDisputeOpened($order, $dispute));
    }

    public function handleStatusChanged(Dispute $dispute): void
    {
        $order = $this->resolveOrder($dispute);

        if (! $order instanceof DeliveryOrder) {
            return;
        }

        $previous = $this->resolvePreviousDisputeStatus($dispute);
        $current = $this->resolveDisputeStatus($dispute->status);

        if ($current === null) {
            return;
        }

        if ($previous?->isTerminal() || ! $current->isTerminal()) {
            return;
        }

        $this->trustService->handleDisputeStatusChanged($order, $dispute);

        DB::afterCommit(function () use ($current, $order, $dispute): void {
            if ($current === DisputeStatus::Rejected) {
                $this->notifications->notifyDisputeRejected($order, $dispute);
            } else {
                $this->notifications->notifyDisputeResolved($order, $dispute);
            }
        });
    }

    public function notifyMessage(Dispute $dispute): void
    {
        $order = $this->resolveOrder($dispute);
        if ($order !== null) {
            DB::afterCommit(fn () => $this->notifications->notifyDisputeMessage($order, $dispute));
        }
    }

    private function resolveOrder(Dispute $dispute): ?DeliveryOrder
    {
        if ($dispute->booking_type !== 'delivery_order') {
            return null;
        }

        $order = DeliveryOrder::query()->find($dispute->booking_id);
        if ($order === null || $dispute->delivery_incident_company_id === null) {
            // Legacy/ambiguous records remain readable but cannot trigger effects
            // against whichever driver happens to hold this order now.
            return null;
        }

        $company = DeliveryCompany::query()->with(['owner', 'staff.user'])->find($dispute->delivery_incident_company_id);
        if ($company === null) {
            return null;
        }
        $driver = DeliveryDriver::query()->with('user')->find($dispute->delivery_incident_driver_id);
        $order->setRelation('company', $company);
        $order->setRelation('driver', $driver);

        return $order;
    }
}
