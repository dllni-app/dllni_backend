<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Events\CleaningBookingTrackingUpdated;
use Modules\Cleaning\Models\CleaningBooking;

final class CleaningSpecificWorkerExpiryService
{
    public function expireDue(): int
    {
        $count = 0;
        CleaningBooking::query()
            ->whereNotNull('specific_worker_ids')
            ->where('status', CleaningBookingStatus::Pending)
            ->where('specific_worker_offer_expires_at', '<=', now())
            ->chunkById(100, function ($bookings) use (&$count): void {
                foreach ($bookings as $booking) {
                    $count += (int) $this->expire((int) $booking->id);
                }
            });

        return $count;
    }

    public function expire(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $booking = CleaningBooking::query()->lockForUpdate()->find($id);
            if (! $booking instanceof CleaningBooking
                || $booking->status !== CleaningBookingStatus::Pending
                || ! $booking->isSpecificWorkerOfferExpired()
                || $booking->isTeamFulfilled()) {
                return false;
            }

            $reason = 'تم إلغاء طلب التنظيف لعدم اكتمال قبول العمال المختارين خلال 6 ساعات.';
            $booking->forceFill([
                'status' => CleaningBookingStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by_role' => 'system',
                'cancelled_by_worker_id' => null,
                'cancellation_reason' => $reason,
            ])->save();

            app(CleaningNewOrderNotificationStateService::class)->closeForFulfilledBooking($booking);

            app(CleaningLifecycleNotificationService::class)->notifyCustomer(
                booking: $booking,
                canonicalType: 'cleaning.booking.order_cancelled',
                action: 'selected_workers_timeout',
                actorRole: 'system',
                fromStatus: CleaningBookingStatus::Pending->value,
                extraData: ['cancellationReason' => $reason, 'cancellation_reason' => $reason],
            );

            DB::afterCommit(function () use ($booking): void {
                try {
                    event(new CleaningBookingTrackingUpdated((int) $booking->id, [
                        'status' => CleaningBookingStatus::Cancelled->value,
                        'cleaningBookingId' => (int) $booking->id,
                        'bookingId' => (int) $booking->id,
                        'workerId' => $booking->worker_id,
                        'assignmentMode' => $booking->resolvedAssignmentMode(),
                        'requiredWorkers' => max(1, (int) $booking->number_of_workers),
                        'acceptedWorkers' => $booking->acceptedWorkerCount(),
                        'remainingWorkers' => $booking->remainingWorkerCount(),
                        'isTeamFulfilled' => false,
                        'cancelledAt' => $booking->cancelled_at?->toIso8601String(),
                        'updatedAt' => now()->toIso8601String(),
                    ]));
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });

            return true;
        });
    }
}
