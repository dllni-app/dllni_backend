<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use App\Models\CleaningFinancialSetting;
use App\Support\Broadcast\BroadcastAfterResponse;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Events\CleaningBookingTrackingUpdated;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningBookingSessionLifecycleService;
use Modules\Cleaning\Services\CleaningLifecycleNotificationService;
use Modules\User\Http\Requests\UserCleaningOrderCancelRequest;
use Modules\User\Http\Resources\UserCleaningBookingResource;
use Modules\User\Services\UserCleaningOrderService;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class UserCleaningOrderCancelController
{
    private const ARRIVAL_CANCEL_STATUSES = [
        CleaningBookingStatus::AwaitingStartVerification,
        CleaningBookingStatus::AwaitingWorkerStartConfirmation,
    ];

    public function __invoke(
        UserCleaningOrderCancelRequest $request,
        int $order,
        UserCleaningOrderService $service,
        CleaningLifecycleNotificationService $lifecycleNotifications,
        CleaningBookingSessionLifecycleService $sessionLifecycle,
    ): JsonResponse {
        $model = CleaningBooking::query()
            ->where('customer_id', $request->user()->id)
            ->with('sessions')
            ->findOrFail($order);

        $reason = $request->validated('reason');
        if ($model->contract_version === 'v3') {
            try {
                $cancelled = DB::transaction(function () use ($model, $reason) {
                    $booking = CleaningBooking::query()->whereKey($model->id)->lockForUpdate()->firstOrFail();
                    abort_if($booking->payment_change_hold_id !== null, 409, 'PAYMENT_ALREADY_PENDING');
                    if ($booking->status === CleaningBookingStatus::Cancelled) {
                        return $booking;
                    }
                    $visits = $booking->sessions()->lockForUpdate()->get();
                    $cancellation = app(\Modules\Cleaning\Services\CleaningV3DailyBookingProjection::class);
                    abort_if($visits->isEmpty() || $visits->contains(fn ($visit) =>
                        ! $cancellation->canCancelBeforeWork($booking, $visit)), 409, 'V3_CANCELLATION_REVIEW_REQUIRED');
                    $ids = $visits->pluck('id');
                    abort_if(DB::table('cleaning_v3_cash_movements')->whereIn('cleaning_booking_session_id', $ids)->exists()
                        || DB::table('cleaning_work_intervals')->whereIn('cleaning_booking_session_id', $ids)->exists()
                        || DB::table('cleaning_visit_funding_reservations')->whereIn('active_visit_id', $ids)->exists(),
                        409, 'V3_CANCELLATION_REVIEW_REQUIRED');
                    app(\Modules\Cleaning\Services\CleaningCustomerPayment::class)->reserveHeldCancellation($booking);
                    if ($booking->payment_checkout_id !== null) {
                        \Modules\Cleaning\Services\CleaningCustomerPayment::beginWritePhase($booking->payment_checkout_id, 'cancelling');
                    }
                    try {
                        DB::table('cleaning_equipment_reservations')->where('cleaning_booking_id', $booking->id)
                            ->where('status', 'reserved')->update(['status' => 'released', 'updated_at' => now()]);
                        app(\Modules\Cleaning\Services\CleaningMaterialInventoryService::class)->releaseForBooking($booking);
                        $booking->materialKit()->whereIn('status', ['preparing', 'ready'])
                            ->update(['status' => 'cancelled']);
                        foreach ($visits as $visit) {
                            $visit->forceFill(['status' => 'cancelled'])->saveQuietly();
                            app(\Modules\Cleaning\Services\CleaningV3VisitDispatchService::class)->reconcileCoverage($visit);
                        }
                        $booking->forceFill(['status' => CleaningBookingStatus::Cancelled, 'cancelled_at' => now(),
                            'cancelled_by_role' => 'customer', 'cancellation_reason' => $reason, 'cancellation_fee' => 0,
                            'total_price' => 0])->saveQuietly();
                        try {
                            app(\Modules\Cleaning\Services\CleaningV3DailyCouponCancellation::class)->reverseIfEligible($booking);
                        } catch (DomainException $exception) {
                            abort(409, $exception->getMessage());
                        }
                        DB::table('booking_status_logs')->insert(['booking_id' => $booking->id, 'booking_type' => CleaningBooking::class,
                            'from_status' => 'pending', 'to_status' => 'cancelled', 'created_at' => now(), 'updated_at' => now()]);
                    } finally {
                        if ($booking->payment_checkout_id !== null) {
                            \Modules\Cleaning\Services\CleaningCustomerPayment::endWritePhase($booking->payment_checkout_id);
                        }
                    }

                    return $booking;
                }, 3);
            } catch (HttpExceptionInterface $exception) {
                $code = $exception->getMessage();
                if ($exception->getStatusCode() !== 409 || ! preg_match('/\A(?:V3|PAYMENT)_[A-Z0-9_]{1,72}\z/D', $code)) {
                    throw $exception;
                }

                return response()->json(['code' => $code, 'message' => $code], 409);
            }

            return response()->json(['order' => UserCleaningBookingResource::make($cancelled->fresh())]);
        }
        // If the worker search expired without any acceptance, cancellation
        // is a no-worker decision, not a late cancellation of accepted work.
        // All bookings with accepted workers keep the existing fee policy.
        $fee = $model->searchWindowExpired()
            ? 0.0
            : CleaningFinancialSetting::currentUserCancellationFee();

        if ($model->isEventAssistanceBooking() && $model->sessions->isNotEmpty()) {
            $cancelled = $sessionLifecycle->cancelRemainingSessions(
                $model,
                'customer',
                $reason,
                $fee,
            );

            $cancelled->forceFill([
                'cancelled_by_role' => $cancelled->status === CleaningBookingStatus::Cancelled ? 'customer' : null,
                'cancellation_reason' => $cancelled->status === CleaningBookingStatus::Cancelled ? $reason : null,
                'cancelled_at' => $cancelled->status === CleaningBookingStatus::Cancelled ? ($cancelled->cancelled_at ?? now()) : null,
            ])->saveQuietly();

            foreach ($cancelled->acceptedWorkerAssignments()->with('worker.user')->get() as $assignment) {
                $lifecycleNotifications->notifyWorkerById(
                    booking: $cancelled,
                    workerId: (int) $assignment->worker_id,
                    canonicalType: 'cleaning.booking.order_cancelled',
                    action: 'customer_cancelled_remaining_sessions',
                    actorRole: 'customer',
                    occurredAt: now()->toIso8601String(),
                    extraData: [
                        'remainingSessionsCancelled' => true,
                        'completedSessionsCount' => $cancelled->completedSessionsCount(),
                        'remainingSessionsCount' => $cancelled->remainingSessionsCount(),
                    ],
                );
            }
        } else {
            $cancelled = in_array($model->status, self::ARRIVAL_CANCEL_STATUSES, true)
                ? $this->cancelAfterWorkerArrival($model, $reason, $lifecycleNotifications)
                : $service->cancel($model, $reason);

            $cancelled->forceFill([
                'cancelled_by_role' => 'customer',
                'cancellation_fee' => $fee,
            ])->save();
        }

        $cancelled = $cancelled->fresh();
        $cancelled->load([
            'worker.user',
            'workerAssignments.worker.user',
            'sessions.workerAssignments.worker.user',
            'timeWarnings',
            'disputes',
            'addons',
            'billingPolicy',
        ]);

        return response()->json([
            'order' => UserCleaningBookingResource::make($cancelled),
        ]);
    }

    private function cancelAfterWorkerArrival(
        CleaningBooking $booking,
        ?string $reason,
        CleaningLifecycleNotificationService $lifecycleNotifications,
    ): CleaningBooking {
        $fromStatus = (string) ($booking->status?->value ?? $booking->status);

        $updated = DB::transaction(function () use ($booking, $reason): CleaningBooking {
            $booking = CleaningBooking::query()
                ->whereKey($booking->id)
                ->lockForUpdate()
                ->firstOrFail();

            $booking->update([
                'status' => CleaningBookingStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'cancelled_by_role' => 'customer',
            ]);

            return $booking->fresh();
        });

        $this->dispatchTrackingUpdate($updated);
        $lifecycleNotifications->notifyWorker(
            booking: $updated,
            canonicalType: 'cleaning.booking.order_cancelled',
            action: 'customer_cancelled',
            actorRole: 'customer',
            fromStatus: $fromStatus,
            occurredAt: $updated->cancelled_at?->toIso8601String() ?? $updated->updated_at?->toIso8601String(),
        );

        return $updated;
    }

    private function dispatchTrackingUpdate(CleaningBooking $booking): void
    {
        BroadcastAfterResponse::send(new CleaningBookingTrackingUpdated($booking->id, [
            'cleaningBookingId' => $booking->id,
            'status' => $booking->status?->value,
            'workerId' => $booking->worker_id,
            'assignmentMode' => $booking->resolvedAssignmentMode(),
            'requiredWorkers' => max(1, (int) ($booking->number_of_workers ?? 1)),
            'acceptedWorkers' => $booking->acceptedWorkerCount(),
            'remainingWorkers' => $booking->remainingWorkerCount(),
            'startApprovedWorkers' => $booking->startApprovedWorkerCount(),
            'notStartApprovedWorkers' => $booking->notStartApprovedWorkerCount(),
            'isTeamFulfilled' => $booking->isTeamFulfilled(),
            'startedTravelAt' => $booking->started_travel_at?->toIso8601String(),
            'arrivedAt' => $booking->arrived_at?->toIso8601String(),
            'workStartedAt' => $booking->work_started_at?->toIso8601String(),
            'workFinishedAt' => $booking->work_finished_at?->toIso8601String(),
            'customerConfirmedAt' => $booking->customer_confirmed_at?->toIso8601String(),
            'cancelledAt' => $booking->cancelled_at?->toIso8601String(),
            'updatedAt' => now()->toIso8601String(),
        ]));
    }
}
