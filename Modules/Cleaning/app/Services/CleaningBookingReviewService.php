<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Enums\WorkerCustomerRatingType;
use App\Models\BookingReview;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;

/** A group review belongs to the booking, never to an individual worker. */
final class CleaningBookingReviewService
{
    public function isGroup(CleaningBooking $booking): bool
    {
        return $booking->isSupervisedTeam() || (int) $booking->number_of_workers > 1
            || $booking->sessions()->where('status', '!=', CleaningBookingSessionStatus::Superseded->value)
                ->where(fn ($q) => $q->where('required_workers', '>', 1)
                    ->orWhere('supervision_mode', CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR))->exists();
    }

    public function participated(CleaningBooking $booking, Worker $worker, ?CleaningBookingSession $session = null): bool
    {
        if ($booking->contract_version === 'v3' && ! $booking->isEventAssistanceBooking()) {
            $execution = app(CleaningV3DailyBookingProjection::class)->execution($booking);
            if ($execution === null || ($session !== null && (int) $session->id !== (int) $execution->id)) {
                return false;
            }
            $session = $execution;
        }
        if ($session !== null && (int) $session->cleaning_booking_id !== (int) $booking->id) {
            return false;
        }
        if ($booking->sessions()->exists()) {
            return $booking->sessions()->where('status', CleaningBookingSessionStatus::Completed->value)
                ->when($session !== null, fn ($q) => $q->whereKey($session->id))
                ->whereHas('workerAssignments', fn ($q) => $q->where('worker_id', $worker->id)
                    ->where(fn ($worked) => $worked
                        ->where('status', CleaningBookingWorkerAssignmentStatus::Completed->value)
                        ->orWhere(fn ($actual) => $actual->whereNotNull('work_started_at')->whereNotNull('work_finished_at'))))
                ->exists();
        }
        return $booking->status === CleaningBookingStatus::Completed
            && ($booking->workerAssignments()->where('worker_id', $worker->id)
                ->where('status', CleaningBookingWorkerAssignmentStatus::Completed->value)->exists()
                || ((int) $booking->worker_id === (int) $worker->id && (int) $booking->number_of_workers <= 1));
    }

    public function canReview(CleaningBooking $booking): bool
    {
        if (! $this->isGroup($booking) || $booking->status !== CleaningBookingStatus::Completed) {
            return false;
        }
        if ($booking->contract_version === 'v3' && ! $booking->isEventAssistanceBooking()
            && app(CleaningV3DailyBookingProjection::class)->execution($booking) === null) {
            return false;
        }
        if ($booking->sessions()->exists()) {
            $sessions = $booking->sessions()->where('status', '!=', CleaningBookingSessionStatus::Superseded->value);
            if ((clone $sessions)->where('status', '!=', CleaningBookingSessionStatus::Completed->value)->exists()) {
                return false;
            }
            return $sessions->where('status', CleaningBookingSessionStatus::Completed->value)
                ->whereHas('workerAssignments', fn ($q) => $q->where('status', CleaningBookingWorkerAssignmentStatus::Completed->value))->exists();
        }
        return $booking->workerAssignments()->where('status', CleaningBookingWorkerAssignmentStatus::Completed->value)->exists();
    }

    public function bookingReview(CleaningBooking $booking): ?array
    {
        if ($booking->status !== CleaningBookingStatus::Completed || ! $this->isGroup($booking)
            || ($booking->contract_version === 'v3' && ! $booking->isEventAssistanceBooking()
                && app(CleaningV3DailyBookingProjection::class)->execution($booking) === null)) {
            return null;
        }
        $review = $booking->reviews()->where('customer_id', $booking->customer_id)->first();
        return $review === null ? null : [
            'scope' => 'booking', 'rating' => (int) $review->rating, 'comment' => $review->comment,
        ];
    }

    public function workerReview(CleaningBooking $booking, Worker $worker, ?CleaningBookingSession $session = null): ?array
    {
        if (! $this->participated($booking, $worker, $session)) {
            return null;
        }
        if ($this->isGroup($booking)) {
            return $this->bookingReview($booking);
        }
        $review = $booking->ratings()->where('worker_id', $worker->id)->where('customer_id', $booking->customer_id)
            ->where('rating_type', WorkerCustomerRatingType::CustomerToWorker->value)
            ->when($session !== null, fn ($q) => $q->where('cleaning_booking_session_id', $session->id))
            ->latest('id')->first();
        return $review === null ? null : ['scope' => 'worker', 'rating' => (int) $review->rating, 'comment' => $review->comment];
    }

    /** Shared response contract. Supervisor callers use the already scoped supervisor summary. */
    public function forActor(CleaningBooking $booking, ?User $actor): array
    {
        if ($actor === null) {
            return [];
        }
        if ((int) $actor->id === (int) $booking->customer_id) {
            if (! $this->isGroup($booking)) {
                return ['reviewScope' => 'worker'];
            }
            $review = $this->bookingReview($booking);
            return ['reviewScope' => 'booking', 'bookingReview' => $review, 'hasReview' => $review !== null,
                'canReview' => $review === null && $this->canReview($booking)];
        }
        $worker = $actor->worker;
        if ($worker instanceof Worker && $this->participated($booking, $worker)) {
            return ['bookingReview' => $this->workerReview($booking, $worker)];
        }
        return [];
    }

    public function submit(CleaningBooking $booking, int $customerId, array $data): BookingReview
    {
        abort_unless((int) $booking->customer_id === $customerId, 403);
        if (isset($data['workerId']) || isset($data['reviews']) || ! isset($data['rating'])
            || filter_var($data['rating'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]) === false
            || (isset($data['comment']) && (! is_string($data['comment']) || mb_strlen($data['comment']) > 1000))) {
            throw ValidationException::withMessages(['rating' => ['Submit one rating for the group booking.']]);
        }
        return DB::transaction(function () use ($booking, $customerId, $data): BookingReview {
            $locked = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->customer_id === $customerId, 403);
            if (! $this->canReview($locked)) {
                throw ValidationException::withMessages(['status' => ['The group booking must be completed before review.']]);
            }
            // A repeated request cannot create a second review or overwrite it.
            return $locked->reviews()->firstOrCreate(
                ['customer_id' => $customerId],
                ['rating' => (int) $data['rating'], 'comment' => $data['comment'] ?? null],
            );
        });
    }
}
