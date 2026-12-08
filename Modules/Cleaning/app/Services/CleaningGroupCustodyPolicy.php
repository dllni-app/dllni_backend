<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\User;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;

final class CleaningGroupCustodyPolicy
{
    public function usesSupervisorCustody(CleaningBooking $booking): bool
    {
        if ($booking->contract_version === 'v3') {
            // Classification is independent of whether a supervisor has been assigned.
            return $booking->isSupervisedTeam() || (int) $booking->number_of_workers > 1
                || ($booking->relationLoaded('sessions')
                    ? $booking->sessions->contains(fn (CleaningBookingSession $visit): bool =>
                        $visit->status->value !== 'superseded' && $this->visitRequiresSupervisor($visit))
                    : $booking->sessions()->where('status', '!=', 'superseded')
                        ->where(fn ($query) => $query
                            ->where('supervision_mode', CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR)
                            ->orWhere('required_workers', '>', 1))->exists());
        }
        return $booking->isSupervisedTeam()
            || $booking->isV2OperationalGroup()
            || ((int) $booking->number_of_workers > 1 && $booking->supervisorAssignments()
                ->whereNull('released_at')->exists());
    }

    public function visitRequiresSupervisor(CleaningBookingSession $visit): bool
    {
        return $visit->supervision_mode === CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR
            || $visit->requiredWorkerCount() > 1;
    }

    public function assertActiveSupervisor(CleaningBooking $booking, User $supervisor, bool $materialCustody = false): void
    {
        app(SupervisedTeamService::class)->assertSupervisor($supervisor);
        if ($booking->contract_version === 'v3') {
            abort_unless($this->usesSupervisorCustody($booking)
                && app(CleaningSupervisorAssignmentService::class)->activeSupervisorId($booking) === (int) $supervisor->id,
                404, 'Booking inventory not found.');
            return;
        }
        if (! ($materialCustody ? $this->usesSupervisorMaterialCustody($booking) : $this->usesSupervisorCustody($booking)) || ! $booking->supervisorAssignments()
            ->where('supervisor_user_id', $supervisor->id)->whereNull('released_at')->exists()) {
            abort(404, 'Booking inventory not found.');
        }
    }

    /** Materials and reusable equipment share the same booking responsibility. */
    public function usesSupervisorMaterialCustody(CleaningBooking $booking): bool
    {
        return $this->usesSupervisorCustody($booking);
    }

    public function individualWorkerId(CleaningBooking $booking, CleaningBookingSession $visit): ?int
    {
        if ((int) $visit->cleaning_booking_id !== (int) $booking->id || $this->usesSupervisorCustody($booking)) {
            return null;
        }
        $workers = $visit->workerAssignments()->whereNull('released_at')
            ->whereIn('status', \Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->pluck('worker_id')->map(fn ($id): int => (int) $id)->unique()->values();
        return $workers->count() === 1 ? $workers->first() : null;
    }
}
