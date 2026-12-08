<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Models\BookingStatusLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Delivery\Enums\DeliveryOrderStatus;
use Modules\Delivery\Exceptions\MerchantNotReadyException;
use Modules\Delivery\Jobs\DispatchDeliveryOrderJob;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Models\DeliveryOrderEvent;
use Modules\Delivery\Support\DeliveryWorkEligibility;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Enums\SmOrderStatus;
use Modules\Supermarket\Models\SmOrder;

final class DeliveryOrderService
{
    public function __construct(
        private readonly DeliveryPricingService $pricingService,
        private readonly FinancialLedgerService $ledgerService,
        private readonly FinancialSuspensionService $suspensionService,
        private readonly DeliveryNotificationService $notifications,
        private readonly DeliverySourceOrderSyncService $sourceSync,
        private readonly DeliveryUserNotificationService $userNotifications,
    ) {}

    /**
     * @param  array{
     *     customerName: string,
     *     customerPhone?: string|null,
     *     customerNotes?: string|null,
     *     pickupAddress: string,
     *     pickupLatitude: float,
     *     pickupLongitude: float,
     *     dropoffAddress: string,
     *     dropoffLatitude: float,
     *     dropoffLongitude: float,
     *     currency?: string|null,
     *     sourceType: string,
     *     sourceId: int,
     *     dispatchImmediately?: bool|null,
     * }  $payload
     */
    public function create(DeliveryCompany $company, array $payload, ?int $createdByUserId = null): DeliveryOrder
    {
        $sourceType = $payload['sourceType'] ?? null;
        $sourceId = $payload['sourceId'] ?? null;
        if (! in_array($sourceType, ['restaurant_order', 'supermarket_order'], true)
            || ! is_int($sourceId) || $sourceId <= 0) {
            throw new InvalidArgumentException('A valid merchant order is required for delivery.');
        }
        $pricing = $this->pricingService->calculate(
            pickupLatitude: (float) $payload['pickupLatitude'],
            pickupLongitude: (float) $payload['pickupLongitude'],
            dropoffLatitude: (float) $payload['dropoffLatitude'],
            dropoffLongitude: (float) $payload['dropoffLongitude'],
            currency: $payload['currency'] ?? null,
        );

        $dispatchImmediately = (bool) ($payload['dispatchImmediately'] ?? true);
        $initialStatus = $dispatchImmediately
            ? DeliveryOrderStatus::SearchingForDriver
            : DeliveryOrderStatus::WaitingMerchantReady;

        $created = false;
        $order = DB::transaction(function () use ($company, $payload, $createdByUserId, $pricing, $initialStatus, $sourceType, $sourceId, &$created): DeliveryOrder {
            // Serialize on the merchant order, including concurrent attempts to
            // select different delivery companies for the same source.
            $source = match ($sourceType) {
                'restaurant_order' => Order::query()->lockForUpdate()->find($sourceId),
                'supermarket_order' => SmOrder::query()->lockForUpdate()->find($sourceId),
            };
            if ($source === null || $createdByUserId === null
                || (int) ($source instanceof Order ? $source->user_id : $source->customer_id) !== $createdByUserId) {
                throw new InvalidArgumentException('Delivery source does not belong to the customer.');
            }
            $existing = DeliveryOrder::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->lockForUpdate()->first();
            if ($existing !== null) {
                return $existing;
            }
            if ($source instanceof Order && $source->order_type !== \Modules\Resturants\Enums\OrderType::Delivery) {
                throw new InvalidArgumentException('The restaurant order is not a delivery order.');
            }
            $status = $source->status?->value ?? (string) $source->status;
            if (! in_array($status, ['pending', 'accepted', 'preparing', 'ready_for_pickup'], true)
                || ($initialStatus === DeliveryOrderStatus::SearchingForDriver && $status === 'pending')) {
                throw new InvalidArgumentException('The merchant order is not eligible for delivery.');
            }
            $section = $source instanceof Order ? 'restaurant' : 'supermarket';
            if (\Modules\User\Services\CommercePaymentAdmission::required() || $source->payment_checkout_id !== null) {
                // The existing paid finalizer writes the merchant order before
                // its receipt/allocation. Do not require a completed projection
                // until that transaction has finished.
                if (! app(\Modules\User\Services\CommercePaymentAdmission::class)->finalizingSection($section)
                    && ! in_array(\App\Services\Payments\OperationalCustomerPayment::merchant($source)['status'], ['paid', 'no_charge'], true)) {
                    throw new InvalidArgumentException('Verified merchant checkout is required for delivery.');
                }
            }
            if (DeliveryWorkEligibility::lockCompanyForNewWork((int) $company->id) === null) {
                throw new InvalidArgumentException(__('delivery_company.workspace.retry_unavailable'));
            }
            $order = DeliveryOrder::query()->create([
                'company_id' => $company->id,
                'order_number' => $this->generateOrderNumber(),
                'customer_name' => $payload['customerName'],
                'customer_phone' => $payload['customerPhone'] ?? null,
                'customer_notes' => $payload['customerNotes'] ?? null,
                'pickup_address' => $payload['pickupAddress'],
                'pickup_latitude' => $payload['pickupLatitude'],
                'pickup_longitude' => $payload['pickupLongitude'],
                'dropoff_address' => $payload['dropoffAddress'],
                'dropoff_latitude' => $payload['dropoffLatitude'],
                'dropoff_longitude' => $payload['dropoffLongitude'],
                'distance_km' => $pricing['distanceKm'],
                'delivery_fee' => $pricing['deliveryFee'],
                'currency' => $pricing['currency'],
                'status' => DeliveryOrderStatus::New->value,
                'created_by_user_id' => $createdByUserId,
                'source_type' => $payload['sourceType'],
                'source_id' => $payload['sourceId'],
            ]);

            $this->recordStatusChange(
                order: $order,
                from: null,
                to: DeliveryOrderStatus::New,
                note: 'تم إنشاء الطلب',
            );

            $this->applyStatus($order, $initialStatus, [
                'note' => $initialStatus === DeliveryOrderStatus::WaitingMerchantReady
                    ? 'تم إنشاء طلب التوصيل بانتظار جاهزية المتجر'
                    : 'تم احتساب السعر وبدأ البحث عن مندوب',
            ]);

            $created = true;
            return $order->fresh();
        });

        if ($created && $dispatchImmediately) {
            DispatchDeliveryOrderJob::dispatch($order->id)->afterCommit();
        }

        return $order;
    }

    public function canRetryDispatch(DeliveryOrder $order): bool
    {
        return $order->driver_id === null && DeliveryWorkEligibility::mayReceiveWork($order->company) && in_array(DeliveryOrderStatus::tryFrom((string) $order->status), [
            DeliveryOrderStatus::Stopped, DeliveryOrderStatus::WaitingMerchantReady,
            DeliveryOrderStatus::SearchingForDriver, DeliveryOrderStatus::Dispatching, DeliveryOrderStatus::Offered,
        ], true) && $this->canDispatchSource($order);
    }

    public function canDispatchSource(DeliveryOrder $order): bool
    {
        $source = $this->matchingMerchantSource($order);
        if ($source === null) {
            return false;
        }
        return ! $this->hasCustodyEvidence($order)
            && in_array($source->status?->value ?? (string) $source->status, ['accepted', 'preparing', 'ready_for_pickup'], true);
    }

    private function matchingMerchantSource(DeliveryOrder $order): Order|SmOrder|null
    {
        if (! in_array($order->source_type, ['restaurant_order', 'supermarket_order'], true)) {
            return null;
        }
        $source = $order->source;
        if (! ($source instanceof Order || $source instanceof SmOrder)
            || ($source instanceof Order && $source->order_type !== \Modules\Resturants\Enums\OrderType::Delivery)
            || ($order->created_by_user_id !== null && (int) $order->created_by_user_id !== (int) ($source instanceof Order ? $source->user_id : $source->customer_id))) {
            return null;
        }
        return $source;
    }

    /** Pickup can follow a confirmed merchant handover, unlike new dispatch. */
    public function canPickupSource(DeliveryOrder $order): bool
    {
        $source = $this->matchingMerchantSource($order);
        return $source !== null
            && in_array($source->status?->value ?? (string) $source->status, ['ready_for_pickup', 'picked_up', 'completed'], true);
    }

    private function hasCustodyEvidence(DeliveryOrder $order): bool
    {
        $source = in_array($order->source_type, ['restaurant_order', 'supermarket_order'], true) ? $order->source : null;
        return $order->picked_up_at !== null
            || data_get($source, 'picked_up_at') !== null
            || data_get($source, 'store_handover_confirmed_at') !== null;
    }

    /** Read-side eligibility; cancel() still checks locked custody and state. */
    public function canCancel(DeliveryOrder $order): bool
    {
        return DeliveryOrderStatus::tryFrom((string) $order->status) !== null
            && ! in_array($order->status, ['picked_up', 'returning_to_merchant', 'returned_to_merchant', 'delivered', 'completed', 'cancelled'], true)
            && ! $this->hasCustodyEvidence($order);
    }

    public function canRecoverAssignment(DeliveryOrder $order): bool
    {
        return $order->driver_id !== null && $order->accepted_at !== null && $order->picked_up_at === null
            && in_array($order->status, ['accepted', 'in_progress'], true)
            && DeliveryWorkEligibility::mayReceiveWork($order->company)
            && $this->canDispatchSource($order);
    }

    public function recoverAssignment(DeliveryOrder $order, int $actorUserId, int $expectedDriverId, string $expectedAcceptedAt, string $reason): DeliveryOrder
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException(__('validation.required', ['attribute' => 'reason']));
        }
        return DB::transaction(function () use ($order, $actorUserId, $expectedDriverId, $expectedAcceptedAt, $reason): DeliveryOrder {
            $locked = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (in_array($locked->source_type, ['restaurant_order', 'supermarket_order'], true)) {
                $locked->setRelation('source', $locked->source()->lockForUpdate()->first());
            }
            $actor = \App\Models\User::query()->findOrFail($actorUserId);
            if (! $actor->is_active || ! $actor->can('recoverAssignment', $locked)) {
                throw new \Illuminate\Auth\Access\AuthorizationException();
            }
            if (! $this->canRecoverAssignment($locked) || (int) $locked->driver_id !== $expectedDriverId
                || $locked->accepted_at?->toIso8601String() !== $expectedAcceptedAt) {
                throw new InvalidArgumentException(__('delivery_company.workspace.recovery_unavailable'));
            }
            if ($locked->source?->payment_checkout_id !== null && in_array(\App\Services\Payments\OperationalCustomerPayment::delivery($locked)['status'], ['review_required', 'refund_pending', 'refunded', 'partially_refunded'], true)) {
                throw new InvalidArgumentException(__('delivery_company.workspace.payment_review_required'));
            }
            $oldDriver = DeliveryDriver::query()->lockForUpdate()->findOrFail($expectedDriverId);
            if (DeliveryWorkEligibility::lockCompanyForNewWork((int) $locked->company_id) === null) {
                throw new InvalidArgumentException(__('delivery_company.workspace.recovery_unavailable'));
            }
            $from = DeliveryOrderStatus::from($locked->status);
            $closedOffers = $locked->assignmentAttempts()->where('status', 'open')->update(['status' => 'cancelled', 'responded_at' => now()]);
            // Accepted attempt is historical evidence; never delete it. The
            // recovered driver is excluded from this order's next dispatch.
            $locked->forceFill([
                'driver_id' => null, 'accepted_at' => null, 'started_at' => null,
                'status' => DeliveryOrderStatus::SearchingForDriver->value,
                'dispatch_wave' => 0, 'dispatch_phase' => 'radius', 'search_radius_km' => null,
                'stop_reason' => null, 'stopped_at' => null,
            ])->save();
            $this->recordStatusChange($locked, $from, DeliveryOrderStatus::SearchingForDriver, $reason, 'user', $actorUserId, [
                'action' => 'RECOVER_ASSIGNMENT', 'formerDriverId' => $expectedDriverId,
                'formerAcceptedAt' => $expectedAcceptedAt, 'cancelledOffers' => $closedOffers,
            ]);
            app(DriverManagementService::class)->releaseAfterDelivery($expectedDriverId);
            $this->notifications->notifyAssignmentRecovered($locked, $oldDriver);
            $this->userNotifications->notifyAssignmentRecovered($locked);
            DispatchDeliveryOrderJob::dispatch($locked->id)->afterCommit();
            return $locked->fresh();
        }, 3);
    }

    public function retryDispatch(DeliveryOrder $order, ?int $actorUserId = null): DeliveryOrder
    {
        $order = DB::transaction(function () use ($order, $actorUserId): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (! $this->canRetryDispatch($order) || DeliveryWorkEligibility::lockCompanyForNewWork((int) $order->company_id) === null) {
                throw new InvalidArgumentException(__('delivery_company.workspace.retry_unavailable'));
            }
            if ($order->source?->payment_checkout_id !== null) {
                $payment = \App\Services\Payments\OperationalCustomerPayment::delivery($order);
                if (in_array($payment['status'], ['review_required', 'refund_pending', 'refunded', 'partially_refunded'], true)) {
                    throw new InvalidArgumentException(__('delivery_company.workspace.payment_review_required'));
                }
            }

            // Preserve the complete dispatch history for audit and operational review.
            // Only open offers are invalidated before starting a fresh dispatch cycle.
            $order->assignmentAttempts()
                ->where('status', 'open')
                ->update([
                    'status' => 'cancelled',
                    'responded_at' => now(),
                ]);

            $from = DeliveryOrderStatus::tryFrom((string) $order->status);
            $order->forceFill([
                'status' => DeliveryOrderStatus::SearchingForDriver->value,
                'stopped_at' => null,
                'stop_reason' => null,
                'dispatch_wave' => 0,
                'search_radius_km' => null,
                'dispatch_phase' => 'radius',
            ])->save();

            $this->recordStatusChange(
                order: $order,
                from: $from,
                to: DeliveryOrderStatus::SearchingForDriver,
                actorType: $actorUserId !== null ? 'user' : null,
                actorId: $actorUserId,
                payload: ['action' => 'RETRY_DISPATCH', 'previousStatus' => $from?->value],
                note: 'تم طلب إعادة البحث عن مندوب',
            );

            return $order->fresh();
        });

        DispatchDeliveryOrderJob::dispatch($order->id)->afterCommit();

        return $order;
    }

    public function startDispatch(DeliveryOrder $order, string $note = 'بدأ البحث عن مندوب'): DeliveryOrder
    {
        $started = false;
        $order = DB::transaction(function () use ($order, $note, &$started): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            $currentStatus = DeliveryOrderStatus::tryFrom((string) $order->status);

            if ($order->driver_id !== null || ! in_array($currentStatus, [DeliveryOrderStatus::New, DeliveryOrderStatus::WaitingMerchantReady, DeliveryOrderStatus::Stopped], true) || ! $this->canDispatchSource($order)) {
                return $order->fresh();
            }

            if (DeliveryWorkEligibility::lockCompanyForNewWork((int) $order->company_id) === null) {
                return $this->markStopped($order, 'Company is restricted from new dispatch.');
            }

            $order->assignmentAttempts()
                ->where('status', 'open')
                ->update(['status' => 'cancelled']);

            $this->applyStatus($order, DeliveryOrderStatus::SearchingForDriver, [
                'note' => $note,
                'extraAttributes' => [
                    'stopped_at' => null,
                    'stop_reason' => null,
                    'dispatch_wave' => 0,
                    'search_radius_km' => null,
                    'dispatch_phase' => 'radius',
                ],
            ]);
            $started = true;

            return $order->fresh();
        });

        if ($started) {
            DispatchDeliveryOrderJob::dispatch($order->id)->afterCommit();
        }

        return $order;
    }

    public function cancelLinkedSource(string $sourceType, int $sourceId, string $reason, ?int $cancelledByUserId = null): ?DeliveryOrder
    {
        $order = DeliveryOrder::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->first();

        if (! $order instanceof DeliveryOrder) {
            return null;
        }

        $status = DeliveryOrderStatus::tryFrom((string) $order->status);

        if (in_array($status, [DeliveryOrderStatus::ReturnedToMerchant, DeliveryOrderStatus::Delivered, DeliveryOrderStatus::Completed, DeliveryOrderStatus::Cancelled], true)) {
            return $order;
        }

        return $this->cancel($order, $reason, $cancelledByUserId);
    }

    public function start(DeliveryOrder $order, int $driverId): DeliveryOrder
    {
        return DB::transaction(function () use ($order, $driverId): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertAssignedDriver($order, $driverId);
            $this->assertCurrentStatus($order, DeliveryOrderStatus::Accepted);
            if (! $this->canDispatchSource($order)) {
                throw new InvalidArgumentException(__('delivery_company.workspace.recovery_unavailable'));
            }

            $this->applyStatus($order, DeliveryOrderStatus::InProgress, [
                'timestampColumn' => 'started_at',
                'note' => 'بدأ السائق عملية التوصيل',
                'actorType' => 'delivery_driver',
                'actorId' => $driverId,
            ]);

            $order = $order->fresh(['company', 'driver.user', 'createdBy']);
            $this->notifications->notifyOrderStarted($order);
            $this->userNotifications->notifyStarted($order);

            return $order;
        });
    }

    public function pickup(DeliveryOrder $order, int $driverId): DeliveryOrder
    {
        return DB::transaction(function () use ($order, $driverId): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertAssignedDriver($order, $driverId);
            $this->assertCurrentStatus($order, DeliveryOrderStatus::InProgress);
            $this->assertSourceReadyForPickup($order);

            $this->applyStatus($order, DeliveryOrderStatus::PickedUp, [
                'timestampColumn' => 'picked_up_at',
                'note' => 'تم استلام الطلب من المرسل',
                'actorType' => 'delivery_driver',
                'actorId' => $driverId,
            ]);

            $order = $order->fresh(['company', 'driver.user', 'createdBy']);
            $this->notifications->notifyOrderPickedUp($order);
            $this->userNotifications->notifyPickedUp($order);

            return $order;
        });
    }

    public function reportDeliveryFailure(
        DeliveryOrder $order,
        int $driverId,
        string $reasonCode,
        ?string $reason = null,
    ): DeliveryOrder {
        return DB::transaction(function () use ($order, $driverId, $reasonCode, $reason): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertAssignedDriver($order, $driverId);

            if ($order->status === DeliveryOrderStatus::ReturningToMerchant->value) {
                return $order->fresh(['company', 'driver.user', 'createdBy']);
            }

            $this->assertCurrentStatus($order, DeliveryOrderStatus::PickedUp);
            $note = filled($reason) ? (string) $reason : $reasonCode;

            $this->applyStatus($order, DeliveryOrderStatus::ReturningToMerchant, [
                'timestampColumn' => 'delivery_failed_at',
                'note' => 'تعذر تسليم الطلب: '.$note,
                'actorType' => 'delivery_driver',
                'actorId' => $driverId,
                'extraAttributes' => [
                    'delivery_failure_code' => $reasonCode,
                    'delivery_failure_reason' => $reason,
                ],
                'payload' => [
                    'action' => 'DELIVERY_FAILED',
                    'reasonCode' => $reasonCode,
                    'reason' => $reason,
                ],
            ]);

            $order = $order->fresh(['company', 'driver.user', 'createdBy']);
            $this->notifications->notifyOrderDeliveryFailed($order);
            $this->userNotifications->notifyDeliveryFailed($order, $note);

            return $order;
        });
    }

    public function confirmReturnedToMerchant(DeliveryOrder $order, int $driverId): DeliveryOrder
    {
        return DB::transaction(function () use ($order, $driverId): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status === DeliveryOrderStatus::ReturnedToMerchant->value && (int) $order->driver_id === $driverId) {
                return $order->fresh(['company', 'driver.user', 'createdBy']);
            }

            $this->assertAssignedDriver($order, $driverId);
            $this->assertCurrentStatus($order, DeliveryOrderStatus::ReturningToMerchant);

            $this->applyStatus($order, DeliveryOrderStatus::ReturnedToMerchant, [
                'timestampColumn' => 'returned_to_merchant_at',
                'note' => 'تمت إعادة الطلب إلى المتجر بعد تعذر التسليم',
                'actorType' => 'delivery_driver',
                'actorId' => $driverId,
                'payload' => ['action' => 'RETURNED_TO_MERCHANT'],
            ]);

            app(DriverManagementService::class)->releaseAfterDelivery($driverId);

            $order = $order->fresh(['company', 'driver.user', 'createdBy']);
            $this->notifications->notifyOrderReturnedToMerchant($order);
            $this->userNotifications->notifyReturnedToMerchant($order);

            return $order;
        });
    }

    public function deliver(DeliveryOrder $order, int $driverId): DeliveryOrder
    {
        return DB::transaction(function () use ($order, $driverId): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertAssignedDriver($order, $driverId);
            $this->assertCurrentStatus($order, DeliveryOrderStatus::PickedUp);

            $this->applyStatus($order, DeliveryOrderStatus::Delivered, [
                'timestampColumn' => 'delivered_at',
                'note' => 'تم تسليم الطلب إلى المستلم',
                'actorType' => 'delivery_driver',
                'actorId' => $driverId,
            ]);

            $order = $order->fresh(['company', 'driver.user', 'createdBy']);
            $this->notifications->notifyOrderDelivered($order);
            $this->userNotifications->notifyDelivered($order);

            $this->complete($order, $driverId);
            app(DriverManagementService::class)->releaseAfterDelivery($driverId);

            return $order->fresh();
        });
    }

    public function complete(DeliveryOrder $order, ?int $driverId = null): DeliveryOrder
    {
        if ($order->status === DeliveryOrderStatus::Completed->value) {
            return $order;
        }

        if ($order->status !== DeliveryOrderStatus::Delivered->value) {
            throw new InvalidArgumentException('يجب تسليم الطلب قبل إكماله.');
        }

        return DB::transaction(function () use ($order, $driverId): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);

            if ($driverId !== null && (int) $order->driver_id !== $driverId) {
                throw new InvalidArgumentException('Driver does not own this delivery.');
            }

            if ($order->status === DeliveryOrderStatus::Completed->value) {
                return $order;
            }

            $this->assertCurrentStatus($order, DeliveryOrderStatus::Delivered);

            $this->applyStatus($order, DeliveryOrderStatus::Completed, [
                'timestampColumn' => 'completed_at',
                'note' => 'تم إكمال الطلب',
                'actorType' => $driverId !== null ? 'delivery_driver' : null,
                'actorId' => $driverId,
            ]);

            $order = $order->fresh(['company', 'createdBy']);
            $transaction = $this->ledgerService->recordOrderFeeDebit($order);

            if ($transaction !== null) {
                $account = $this->ledgerService->accountForCompany($order->company, $order->currency);
                $this->suspensionService->evaluateCompanyAccount($account->fresh(), $order->company);
            }

            $this->notifications->notifyOrderCompleted($order);
            $this->userNotifications->notifyCompleted($order);

            return $order->fresh();
        });
    }

    public function cancel(DeliveryOrder $order, string $reason, ?int $cancelledByUserId = null): DeliveryOrder
    {
        return DB::transaction(function () use ($order, $reason, $cancelledByUserId): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            $currentStatus = DeliveryOrderStatus::tryFrom((string) $order->status);

            if (in_array($currentStatus, [
                DeliveryOrderStatus::PickedUp,
                DeliveryOrderStatus::ReturningToMerchant,
            ], true)) {
                throw new InvalidArgumentException('لا يمكن إلغاء طلب بعد استلامه من المتجر. استخدم مسار الإرجاع.');
            }

            if (in_array($currentStatus, [
                DeliveryOrderStatus::ReturnedToMerchant,
                DeliveryOrderStatus::Delivered,
                DeliveryOrderStatus::Completed,
                DeliveryOrderStatus::Cancelled,
            ], true)) {
                return $order;
            }

            if (in_array($order->source_type, ['restaurant_order', 'supermarket_order'], true)) {
                $order->setRelation('source', $order->source()->lockForUpdate()->first());
            }
            if ($this->hasCustodyEvidence($order)) {
                throw new InvalidArgumentException(__('delivery_company.workspace.recovery_unavailable'));
            }

            $order->assignmentAttempts()
                ->where('status', 'open')
                ->update(['status' => 'cancelled', 'responded_at' => now()]);

            $this->applyStatus($order, DeliveryOrderStatus::Cancelled, [
                'timestampColumn' => 'cancelled_at',
                'note' => $reason,
                'extraAttributes' => ['cancel_reason' => $reason],
                'actorType' => 'user',
                'actorId' => $cancelledByUserId,
            ]);

            if ($order->driver_id !== null) {
                app(DriverManagementService::class)->releaseAfterDelivery((int) $order->driver_id);
            }

            $order = $order->fresh(['createdBy']);
            $this->userNotifications->notifyCancelled($order, $reason);

            return $order;
        }, 3);
    }

    public function markStopped(DeliveryOrder $order, string $reason): DeliveryOrder
    {
        $wasStopped = false;

        $order = DB::transaction(function () use ($order, $reason, &$wasStopped): DeliveryOrder {
            $order = DeliveryOrder::query()->lockForUpdate()->findOrFail($order->id);
            $currentStatus = DeliveryOrderStatus::tryFrom((string) $order->status);

            if ($order->driver_id !== null || in_array($currentStatus, [
                DeliveryOrderStatus::ReturningToMerchant,
                DeliveryOrderStatus::ReturnedToMerchant,
                DeliveryOrderStatus::Delivered,
                DeliveryOrderStatus::Completed,
                DeliveryOrderStatus::Cancelled,
                DeliveryOrderStatus::Stopped,
            ], true)) {
                return $order;
            }

            $order->assignmentAttempts()
                ->where('status', 'open')
                ->update(['status' => 'cancelled', 'responded_at' => now()]);

            $this->applyStatus($order, DeliveryOrderStatus::Stopped, [
                'timestampColumn' => 'stopped_at',
                'note' => $reason,
                'extraAttributes' => ['stop_reason' => $reason],
            ]);

            $wasStopped = true;

            return $order->fresh(['company', 'createdBy']);
        });

        if ($wasStopped) {
            $this->notifications->notifyOrderStopped($order, $reason);
            $this->userNotifications->notifyStopped($order, $reason);
        }

        return $order;
    }

    public function recordStatusChange(
        DeliveryOrder $order,
        ?DeliveryOrderStatus $from,
        DeliveryOrderStatus $to,
        ?string $note = null,
        ?string $actorType = null,
        ?int $actorId = null,
        ?array $payload = null,
    ): void {
        DeliveryOrderEvent::query()->create([
            'order_id' => $order->id,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'note' => $note,
            'payload' => $payload,
        ]);

        BookingStatusLog::query()->create([
            'booking_id' => $order->id,
            'booking_type' => 'delivery_order',
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'note' => $note,
        ]);
    }

    /**
     * @param  array{
     *     note?: string|null,
     *     timestampColumn?: string|null,
     *     actorType?: string|null,
     *     actorId?: int|null,
     *     extraAttributes?: array<string, mixed>|null,
     *     payload?: array<string, mixed>|null,
     * }  $context
     */
    private function applyStatus(DeliveryOrder $order, DeliveryOrderStatus $to, array $context = []): void
    {
        $from = DeliveryOrderStatus::tryFrom((string) $order->status);

        $attributes = ['status' => $to->value];

        if (! empty($context['timestampColumn'])) {
            $attributes[(string) $context['timestampColumn']] = now();
        }

        if (! empty($context['extraAttributes']) && is_array($context['extraAttributes'])) {
            $attributes = array_merge($attributes, $context['extraAttributes']);
        }

        $order->forceFill($attributes)->save();

        $this->recordStatusChange(
            order: $order,
            from: $from,
            to: $to,
            note: $context['note'] ?? null,
            actorType: $context['actorType'] ?? null,
            actorId: $context['actorId'] ?? null,
            payload: $context['payload'] ?? null,
        );

        $actorId = $context['actorId'] ?? null;
        $changedByUserId = match ($context['actorType'] ?? null) {
            'user' => $actorId,
            'delivery_driver' => $actorId !== null ? DeliveryDriver::query()->whereKey($actorId)->value('user_id') : null,
            default => null,
        };
        $this->sourceSync->sync($order->fresh('source'), $to, $context['note'] ?? null, $changedByUserId !== null ? (int) $changedByUserId : null);
    }

    private function assertAssignedDriver(DeliveryOrder $order, int $driverId): void
    {
        $driver = DeliveryDriver::query()->with(['user', 'company'])->lockForUpdate()->find($driverId);
        if (! $driver || ! DeliveryWorkEligibility::mayOperate($driver, $order)) {
            throw new InvalidArgumentException('هذا الطلب غير مسند إلى السائق الحالي.');
        }
    }

    private function assertCurrentStatus(DeliveryOrder $order, DeliveryOrderStatus $expected): void
    {
        if ($order->status !== $expected->value) {
            throw new InvalidArgumentException("انتقال حالة غير صالح من {$order->status} إلى {$expected->value}.");
        }
    }

    private function assertSourceReadyForPickup(DeliveryOrder $order): void
    {
        if (! $this->canPickupSource($order)) {
            throw new MerchantNotReadyException();
        }
    }

    private function generateOrderNumber(): string
    {
        do {
            $value = 'DEL-'.mb_strtoupper(Str::random(8)).'-'.random_int(1000, 9999);
        } while (DeliveryOrder::query()->where('order_number', $value)->exists());

        return $value;
    }
}
