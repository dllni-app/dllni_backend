<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Enums\GenderPreference;
use App\Models\Worker;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;

final class CleaningBookingSessionWorkerEligibilityService
{
    public function __construct(
        private readonly CleaningBookingSessionSolvencyService $solvencyService,
    ) {}

    /** @return array{eligible:bool,reasonCode:string,message:string} */
    public function check(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        Worker $worker,
    ): array {
        if (
            (string) $session->session_type === CleaningBookingSession::TYPE_RECURRING_CLEANING
            && $booking->resolvedWorkerScope() === CleaningBooking::WORKER_SCOPE_SPECIFIC
            && ! in_array((int) $worker->id, $booking->specificWorkerIds(), true)
        ) {
            return $this->blocked(
                'worker_not_in_scope',
                'This recurring booking is limited to workers selected by the customer.',
            );
        }

        if ($booking->excludesWorker((int) $worker->id)) {
            return $this->blocked('worker_excluded_by_customer', 'Worker is not eligible for this booking.');
        }
        if ($booking->contract_version === 'v3'
            && ! app(CleaningV3PreferredWorkerDispatchService::class)->allows($session, $worker)) {
            return $this->blocked('preferred_worker_window', 'The remaining seat is temporarily reserved for the customer preference.');
        }

        if (! $worker->acceptsBookingType($booking)) {
            return $this->blocked(
                'work_type_not_selected',
                'نوع الطلب غير مفعّل ضمن تفضيلات العمل الخاصة بك.',
            );
        }

        $worker->loadMissing(['user', 'deposit']);

        if (! (bool) $worker->is_active) {
            return $this->blocked('worker_inactive', 'Worker account is inactive.');
        }

        if ((bool) $worker->is_suspended) {
            return $this->blocked('worker_suspended', 'Worker account is suspended.');
        }

        if ($worker->user === null || ! (bool) $worker->user->is_active) {
            return $this->blocked('worker_user_inactive', 'Worker user account is inactive.');
        }

        $genderPreference = $booking->gender_preference instanceof GenderPreference
            ? $booking->gender_preference
            : GenderPreference::tryFrom((string) ($booking->gender_preference ?? 'any'));

        if (
            $genderPreference instanceof GenderPreference
            && $genderPreference !== GenderPreference::Any
            && (string) $worker->gender !== $genderPreference->value
        ) {
            return $this->blocked('gender_mismatch', 'Worker gender does not match the booking requirement.');
        }

        $explicitlySelected = (int) $booking->preferred_worker_id === (int) $worker->id
            || ($booking->resolvedWorkerScope() === CleaningBooking::WORKER_SCOPE_SPECIFIC
                && in_array((int) $worker->id, $booking->specificWorkerIds(), true));
        if (! $explicitlySelected
            && ! app(CleaningGeographicDispatchService::class)->isWithinRadius($worker, $booking)) {
            return $this->blocked('worker_outside_dispatch_radius', 'Worker is outside the current dispatch radius.');
        }

        $startsAt = $session->startsAt();
        if ($startsAt === null) {
            return $this->blocked('invalid_schedule', 'Session schedule is invalid.');
        }

        $capacity = $this->solvencyService->capacitySummary($worker);
        if (! (bool) ($capacity['isEligibleForNewSessionRequests'] ?? false)) {
            return $this->blocked(
                (string) ($capacity['financialWarningCode'] ?? 'worker_not_financially_eligible'),
                (string) ($capacity['financialWarningMessage'] ?? 'Worker is not financially eligible for new requests.'),
            );
        }

        return [
            'eligible' => true,
            'reasonCode' => 'eligible',
            'message' => 'Worker is eligible for this session.',
        ];
    }

    /** @return array{eligible:bool,reasonCode:string,message:string} */
    private function blocked(string $reasonCode, string $message): array
    {
        return [
            'eligible' => false,
            'reasonCode' => $reasonCode,
            'message' => $message,
        ];
    }
}
