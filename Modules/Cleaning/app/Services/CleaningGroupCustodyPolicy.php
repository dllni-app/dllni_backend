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
        return $booking->isSupervisedTeam()
            || $booking->isV2OperationalGroup()
            || ((int) $booking->number_of_workers > 1 && $booking->supervisorAssignments()
                ->whereNull('released_at')->exists());
    }

    public function assertActiveSupervisor(CleaningBooking $booking, User $supervisor, bool $materialCustody = false): void
    {
        app(SupervisedTeamService::class)->assertSupervisor($supervisor);
        if (! ($materialCustody ? $this->usesSupervisorMaterialCustody($booking) : $this->usesSupervisorCustody($booking)) || ! $booking->supervisorAssignments()
            ->where('supervisor_user_id', $supervisor->id)->whereNull('released_at')->exists()) {
            abort(404, 'Booking inventory not found.');
        }
    }

    /** Material custody follows V3 execution supervision, even before assignment. */
    public function usesSupervisorMaterialCustody(CleaningBooking $booking): bool
    {
        if ($booking->contract_version === 'v3' && $booking->sessions()
            ->where('status', '!=', 'superseded')
            ->where('supervision_mode', CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR)->exists()) {
            return true;
        }

        return $this->usesSupervisorCustody($booking);
    }
}
