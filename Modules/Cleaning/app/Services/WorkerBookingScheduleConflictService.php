<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\Cleaning\Support\CleaningScheduledCivilTime;

final class WorkerBookingScheduleConflictService
{
    public function hasConflict(Worker $worker, CleaningBooking $candidate): bool
    {
        return $this->conflictsForBooking($worker, $candidate) !== [];
    }

    /**
     * @return array<int, array{sessionId:?int,date:string,start:string,end:string,conflictingBookingId:int,conflictingSessionId:?int}>
     */
    public function conflictsForBooking(Worker $worker, CleaningBooking $candidate): array
    {
        return $this->conflictsForIntervals(
            $worker,
            $this->intervalsForBooking($candidate),
            (int) ($candidate->id ?? 0),
            null,
        );
    }

    public function hasConflictForSession(Worker $worker, CleaningBookingSession $candidate): bool
    {
        return $this->conflictsForSession($worker, $candidate) !== [];
    }

    /**
     * A resumed V3 visit uses the actual prospective remaining-work window,
     * not its stale original appointment interval. Other visits of the same
     * booking are deliberately NOT excluded from the conflict check.
     */
    public function hasConflictForV3ResumeWindow(
        Worker $worker,
        CleaningBookingSession $visit,
        CarbonImmutable $from,
        CarbonImmutable $until,
    ): bool {
        if ($until <= $from) {
            return true;
        }

        return $this->conflictsForIntervals(
            $worker,
            [[
                'bookingId' => (int) $visit->cleaning_booking_id,
                'sessionId' => (int) $visit->id,
                'start' => $from,
                'end' => $until,
            ]],
            (int) $visit->cleaning_booking_id,
            (int) $visit->id,
        ) !== [];
    }

    /**
     * @return array<int, array{sessionId:?int,date:string,start:string,end:string,conflictingBookingId:int,conflictingSessionId:?int}>
     */
    public function conflictsForSession(Worker $worker, CleaningBookingSession $candidate): array
    {
        $interval = $this->intervalForSession($candidate);

        if ($interval === null) {
            return [];
        }

        return $this->conflictsForIntervals(
            $worker,
            [$interval],
            (int) $candidate->cleaning_booking_id,
            (int) $candidate->id,
        );
    }

    /**
     * @param  array<int, array{date:string,time:string,hours:float|int}>  $definitions
     */
    public function hasConflictForDefinitions(Worker $worker, array $definitions, ?int $excludeBookingId = null): bool
    {
        return $this->conflictsForDefinitions($worker, $definitions, $excludeBookingId) !== [];
    }

    /**
     * Schedule-only availability for a customer's previous worker. No booking
     * identifiers or other customers' information are returned. For a clash,
     * find the next uninterrupted window of the requested duration.
     */
    public function availabilityForDefinitions(Worker $worker, array $definitions): array
    {
        $busy = $this->busyIntervalsFor($worker);
        usort($busy, static fn (array $a, array $b): int => $a['start']->getTimestamp() <=> $b['start']->getTimestamp());
        $conflicts = [];
        foreach ($definitions as $definition) {
            $candidate = $this->intervalFromParts(
                (string) $definition['date'],
                (string) $definition['time'],
                (float) $definition['hours'],
                0,
                null,
            );
            if ($candidate === null) {
                throw new \InvalidArgumentException('Invalid requested visit');
            }
            $seconds = $candidate['end']->getTimestamp() - $candidate['start']->getTimestamp();
            $next = $candidate['start'];
            foreach ($busy as $interval) {
                if ($next->lt($interval['end']) && $next->addSeconds($seconds)->gt($interval['start'])) {
                    $next = $interval['end'];
                }
            }
            if ($next->gt($candidate['start'])) {
                $conflicts[] = [
                    'requestedDate' => $candidate['start']->toDateString(),
                    'nextStartAt' => $next->toIso8601String(),
                ];
            }
        }
        return ['available' => $conflicts === [], 'conflicts' => $conflicts];
    }

    /**
     * @param  array<int, array{date:string,time:string,hours:float|int}>  $definitions
     * @return array<int, array{sessionId:?int,date:string,start:string,end:string,conflictingBookingId:int,conflictingSessionId:?int}>
     */
    public function conflictsForDefinitions(Worker $worker, array $definitions, ?int $excludeBookingId = null): array
    {
        $intervals = [];

        foreach ($definitions as $definition) {
            $interval = $this->intervalFromParts(
                (string) ($definition['date'] ?? ''),
                (string) ($definition['time'] ?? ''),
                (float) ($definition['hours'] ?? 0),
                $excludeBookingId ?? 0,
                null,
            );

            if ($interval !== null) {
                $intervals[] = $interval;
            }
        }

        return $this->conflictsForIntervals($worker, $intervals, $excludeBookingId ?? 0, null);
    }

    public function forgetWorker(Worker|int $worker): void
    {
        // Kept for source compatibility. Conflict intervals are intentionally
        // read fresh so schedule changes, extension approvals and transaction
        // rollbacks cannot leave stale worker availability in long-lived
        // controller/container instances.
    }

    /**
     * @param  array<int, array{bookingId:int,sessionId:?int,start:CarbonImmutable,end:CarbonImmutable}>  $candidateIntervals
     * @return array<int, array{sessionId:?int,date:string,start:string,end:string,conflictingBookingId:int,conflictingSessionId:?int}>
     */
    private function conflictsForIntervals(
        Worker $worker,
        array $candidateIntervals,
        int $excludeBookingId,
        ?int $excludeSessionId,
    ): array {
        $conflicts = [];

        foreach ($candidateIntervals as $candidate) {
            foreach ($this->busyIntervalsFor($worker) as $busy) {
                if ($excludeSessionId !== null && $busy['sessionId'] === $excludeSessionId) {
                    continue;
                }

                // Preserve the existing one-booking exclusion behavior for normal
                // booking edits. Session acceptance must exclude only the current
                // session so another session of the same parent can still conflict.
                if ($excludeSessionId === null && $excludeBookingId > 0 && $busy['bookingId'] === $excludeBookingId) {
                    continue;
                }

                if ($candidate['start']->lt($busy['end']) && $candidate['end']->gt($busy['start'])) {
                    $conflicts[] = [
                        'sessionId' => $candidate['sessionId'],
                        'date' => $candidate['start']->toDateString(),
                        'start' => $candidate['start']->toIso8601String(),
                        'end' => $candidate['end']->toIso8601String(),
                        'conflictingBookingId' => $busy['bookingId'],
                        'conflictingSessionId' => $busy['sessionId'],
                    ];
                    break;
                }
            }
        }

        return $conflicts;
    }

    /**
     * @return array<int, array{bookingId:int,sessionId:?int,start:CarbonImmutable,end:CarbonImmutable}>
     */
    private function busyIntervalsFor(Worker $worker): array
    {
        $workerId = (int) $worker->id;
        $intervals = [];
        $sessionAssignedBookingIds = [];

        if (Schema::hasTable('cleaning_booking_session_worker_assignments')) {
            $sessionAssignments = CleaningBookingSessionWorkerAssignment::query()
                ->with('session:id,cleaning_booking_id,session_type,scheduled_date,scheduled_time,duration_hours,open_time_expected_max_minutes,status')
                ->where('worker_id', $workerId)
                ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues())
                ->get();

            foreach ($sessionAssignments as $assignment) {
                $session = $assignment->session;
                if (! $session instanceof CleaningBookingSession) {
                    continue;
                }

                $sessionAssignedBookingIds[(int) $session->cleaning_booking_id] = true;

                if (in_array(
                    (string) ($session->status?->value ?? $session->status),
                    CleaningBookingSessionStatus::terminalValues(),
                    true,
                )) {
                    continue;
                }

                $interval = $this->intervalForSession($session);
                if ($interval !== null) {
                    $intervals[] = $interval;
                }
            }
        }

        $bookings = CleaningBooking::query()
            ->with('sessions')
            ->whereNotIn('status', [
                CleaningBookingStatus::Completed->value,
                CleaningBookingStatus::Cancelled->value,
            ])
            ->where(function (Builder $assigned) use ($workerId): void {
                $assigned
                    ->where(function (Builder $directAssignment) use ($workerId): void {
                        $directAssignment
                            ->where('worker_id', $workerId)
                            ->where('status', '!=', CleaningBookingStatus::Pending->value);
                    })
                    ->orWhereHas('workerAssignments', function (Builder $workerAssignments) use ($workerId): void {
                        $workerAssignments
                            ->where('worker_id', $workerId)
                            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues());
                    });
            })
            ->get();

        foreach ($bookings as $booking) {
            if (isset($sessionAssignedBookingIds[(int) $booking->id])) {
                continue;
            }

            if ($booking->sessions->isNotEmpty()) {
                foreach ($booking->sessions as $session) {
                    if (in_array(
                        (string) ($session->status?->value ?? $session->status),
                        CleaningBookingSessionStatus::terminalValues(),
                        true,
                    )) {
                        continue;
                    }

                    $interval = $this->intervalForSession($session);
                    if ($interval !== null) {
                        $intervals[] = $interval;
                    }
                }

                continue;
            }

            $interval = $this->intervalForBookingParent($booking);
            if ($interval !== null) {
                $intervals[] = $interval;
            }
        }

        return $intervals;
    }

    /**
     * @return array<int, array{bookingId:int,sessionId:?int,start:CarbonImmutable,end:CarbonImmutable}>
     */
    private function intervalsForBooking(CleaningBooking $booking): array
    {
        if ((int) ($booking->id ?? 0) > 0 && Schema::hasTable('cleaning_booking_sessions')) {
            $sessions = CleaningBookingSession::query()
                ->where('cleaning_booking_id', (int) $booking->id)
                ->whereNotIn('status', CleaningBookingSessionStatus::terminalValues())
                ->orderBy('sequence')
                ->get();

            if ($sessions->isNotEmpty()) {
                return $sessions
                    ->map(fn (CleaningBookingSession $session): ?array => $this->intervalForSession($session))
                    ->filter()
                    ->values()
                    ->all();
            }
        }

        $interval = $this->intervalForBookingParent($booking);

        return $interval !== null ? [$interval] : [];
    }

    /** @return array{bookingId:int,sessionId:?int,start:CarbonImmutable,end:CarbonImmutable}|null */
    private function intervalForSession(CleaningBookingSession $session): ?array
    {
        $date = $session->scheduled_date instanceof CarbonInterface
            ? $session->scheduled_date->toDateString()
            : mb_trim((string) $session->scheduled_date);

        $durationHours = $session->session_type === 'open_time'
            ? max(0.25, (float) ($session->open_time_expected_max_minutes ?? 480) / 60)
            : (float) $session->duration_hours;

        return $this->intervalFromParts(
            $date,
            (string) $session->scheduled_time,
            $durationHours,
            (int) $session->cleaning_booking_id,
            (int) $session->id,
        );
    }

    /** @return array{bookingId:int,sessionId:?int,start:CarbonImmutable,end:CarbonImmutable}|null */
    private function intervalForBookingParent(CleaningBooking $booking): ?array
    {
        $date = $booking->scheduled_date instanceof CarbonInterface
            ? $booking->scheduled_date->toDateString()
            : mb_trim((string) $booking->scheduled_date);
        $durationHours = $booking->booking_kind === 'open_time'
            ? max(0.25, (float) ($booking->open_time_expected_max_minutes ?? 480) / 60)
            : (float) ($booking->total_hours ?? 0);

        if ($durationHours <= 0) {
            $durationHours = (float) ($booking->estimated_hours ?? 0);
        }

        return $this->intervalFromParts(
            $date,
            (string) $booking->scheduled_time,
            $durationHours,
            (int) ($booking->id ?? 0),
            null,
        );
    }

    /** @return array{bookingId:int,sessionId:?int,start:CarbonImmutable,end:CarbonImmutable}|null */
    private function intervalFromParts(
        string $date,
        string $time,
        float $durationHours,
        int $bookingId,
        ?int $sessionId,
    ): ?array {
        $date = mb_trim($date);
        $time = mb_trim($time);

        if ($date === '' || $time === '') {
            return null;
        }

        $start = CleaningScheduledCivilTime::parse($date, $time);
        if ($start === null) {
            return null;
        }

        $durationMinutes = max(1, (int) ceil(max($durationHours, 1.0) * 60));

        return [
            'bookingId' => $bookingId,
            'sessionId' => $sessionId,
            'start' => $start,
            'end' => $start->addMinutes($durationMinutes),
        ];
    }
}
