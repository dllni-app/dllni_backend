<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;

/** Read-only team progress for UI; never drives booking lifecycle decisions. */
final class CleaningBookingTeamPresentation
{
    public function currentSession(CleaningBooking $booking): ?CleaningBookingSession
    {
        // Historical task bookings can have real execution sessions without
        // the V2 open-time marker. Prefer their persisted roster as well.
        return $booking->sessions()
            ->whereNotIn('status', CleaningBookingSessionStatus::terminalValues())
            ->orderBy('sequence')
            ->orderBy('id')
            ->first();
    }

    /**
     * Retain the final visit for historical display after all sessions become
     * terminal. CurrentSession() intentionally excludes terminal visits and
     * must continue to do so for operational dispatch decisions.
     */
    public function displaySession(CleaningBooking $booking, bool $preferLoaded = false): ?CleaningBookingSession
    {
        if ($preferLoaded && $booking->relationLoaded('sessions')) {
            $sessions = $booking->sessions->sortBy([
                ['sequence', 'asc'], ['id', 'asc'],
            ]);
            $current = $sessions->first(fn (CleaningBookingSession $session): bool => ! in_array(
                $session->status->value, CleaningBookingSessionStatus::terminalValues(), true,
            ));
            if ($current !== null) {
                return $current;
            }
            if (($booking->getAttributes()['contract_version'] ?? null) === 'v3') {
                return $sessions->last(fn (CleaningBookingSession $session): bool => $session->status->value !== 'superseded');
            }
            return $booking->status === CleaningBookingStatus::Completed
                ? $sessions->last(fn (CleaningBookingSession $session): bool => $session->status === CleaningBookingSessionStatus::Completed)
                : null;
        }

        $current = $this->currentSession($booking);
        if ($current !== null) {
            return $current;
        }

        if (($booking->getAttributes()['contract_version'] ?? null) === 'v3') {
            return $booking->sessions()->where('status', '!=', 'superseded')
                ->orderByDesc('sequence')->orderByDesc('id')->first();
        }

        $status = $booking->status instanceof CleaningBookingStatus
            ? $booking->status->value : (string) $booking->status;
        if ($status !== CleaningBookingStatus::Completed->value) {
            return null;
        }

        return $booking->sessions()
            ->where('status', CleaningBookingSessionStatus::Completed->value)
            ->orderByDesc('sequence')->orderByDesc('id')->first();
    }

    /** @return array{required:int,accepted:int,remaining:int,startApproved:int} */
    public function counts(CleaningBooking $booking, bool $preferLoaded = false): array
    {
        $session = $this->displaySession($booking, $preferLoaded);
        if ($session === null) {
            $required = max(1, (int) ($booking->number_of_workers ?? 1));
            $accepted = $booking->acceptedWorkerCount();
            $approved = $booking->startApprovedWorkerCount();
        } else {
            $required = max(1, (int) ($session->required_workers ?? $booking->number_of_workers ?? 1));
            $status = $session->status instanceof CleaningBookingSessionStatus
                ? $session->status->value : (string) $session->status;
            $acceptedStatuses = $status === CleaningBookingSessionStatus::Completed->value
                ? [CleaningBookingWorkerAssignmentStatus::Completed->value]
                : CleaningBookingWorkerAssignmentStatus::acceptedValues();
            if ($preferLoaded && $session->relationLoaded('workerAssignments')) {
                $assignments = $session->workerAssignments->filter(fn ($assignment): bool => $assignment->released_at === null
                    && in_array($assignment->status->value, $acceptedStatuses, true));
                $accepted = $assignments->unique('worker_id')->count();
                $approved = $assignments->whereNotNull('start_approved_at')->unique('worker_id')->count();
            } else {
                $assignments = $session->workerAssignments()->whereNull('released_at')->whereIn('status', $acceptedStatuses);
                $accepted = (clone $assignments)->distinct()->count('worker_id');
                $approved = (clone $assignments)->whereNotNull('start_approved_at')->distinct()->count('worker_id');
            }
        }

        return [
            'required' => $required,
            'accepted' => $accepted,
            'remaining' => max(0, $required - $accepted),
            'startApproved' => $approved,
        ];
    }
}
