<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;

final class SupervisedTeamService
{
    public const KIND = 'supervised_team';

    public const ROLE = 'Cleaning Supervisor';

    public function assertSupervisor(?User $user): User
    {
        if (! $user instanceof User || ! $user->is_active || ! $user->hasRole(self::ROLE)) {
            throw new HttpResponseException(response()->json([
                'code' => 'SUPERVISOR_FORBIDDEN', 'message' => 'هذا الحساب غير مخول لتطبيق المشرف.',
            ], 403));
        }

        return $user;
    }

    public function assignedQuery(User $user): Builder
    {
        $this->assertSupervisor($user);

        return CleaningBooking::query()->operationallyAdmitted()->where(function (Builder $bookings): void {
            $bookings->where(function (Builder $legacy): void {
                $legacy->where(fn ($contract) => $contract->whereNull('contract_version')->orWhere('contract_version', '!=', 'v3'))
                    ->where(function (Builder $kind): void {
                        $kind->where('booking_kind', self::KIND)
                            ->orWhere(fn ($group) => $group->whereIn('booking_kind', ['standard', 'open_time'])
                                ->where('number_of_workers', '>', 1));
                    });
            })->orWhere(function (Builder $v3): void {
                $v3->where('contract_version', 'v3')
                    ->whereHas('sessions', fn ($visit) => $visit
                        ->where(fn ($group) => $group
                            ->where('supervision_mode', \Modules\Cleaning\Models\CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR)
                            ->orWhere('required_workers', '>', 1))
                        ->where('status', '!=', 'superseded'));
            });
        })
            ->whereExists(function ($query) use ($user): void {
                $query->selectRaw('1')->from('cleaning_supervisor_assignments as sa')
                    ->whereColumn('sa.cleaning_booking_id', 'cleaning_bookings.id')
                    ->where('sa.supervisor_user_id', $user->id)
                    ->whereNull('sa.released_at')->where('sa.active_slot', 1);
            });
    }

    public function assignedBooking(User $user, int $bookingId, bool $forUpdate = false): CleaningBooking
    {
        $query = $this->assignedQuery($user);
        $booking = ($forUpdate ? $query->lockForUpdate() : $query)->find($bookingId);
        if (! $booking || ! app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking)) {
            throw new HttpResponseException(response()->json([
                'code' => 'BOOKING_NOT_FOUND', 'message' => 'الطلب غير موجود.',
            ], 404));
        }

        return $booking;
    }

    public function attendance(CleaningBooking $booking): array
    {
        if ($booking->contract_version === 'v3') {
            // Never interpret a V3 arrival or customer code as a legacy
            // supervisor attendance proof, nor combine sibling visit crews.
            $visits = app(CleaningV3SupervisorVisitRoster::class)->project($booking);
            $current = count($visits) === 1 ? $visits[0] : null;
            $verified = $current['customerVerifiedWorkers'] ?? null;
            $arrived = $current['physicallyArrivedWorkers'] ?? null;
            return ['bookingId' => (int) $booking->id, 'bookingNumber' => $booking->booking_number,
                'requiredWorkers' => $current['requiredWorkers'] ?? null,
                'acceptedWorkers' => $current['acceptedWorkers'] ?? null,
                'physicallyArrivedWorkers' => $arrived,
                'arrivedWorkers' => $verified,
                'teamReady' => $current !== null && $verified >= $current['requiredWorkers'],
                'pendingAttendanceWorkers' => $current === null ? null : max(0, $arrived - $verified),
                'workers' => $current['workers'] ?? [],
                'v3Visits' => $visits];
        }
        $assignments = $booking->workerAssignments()->with('worker.user')->orderBy('id')->get();
        $accepted = $assignments->filter(fn ($assignment): bool => in_array(
            $assignment->status?->value ?? (string) $assignment->status,
            CleaningBookingWorkerAssignmentStatus::acceptedValues(), true
        ));
        $arrived = $accepted->filter(fn ($assignment): bool => $assignment->arrived_at !== null);
        $required = max(1, (int) $booking->number_of_workers);
        $confirmedIds = in_array((string) $booking->booking_kind, ['standard', self::KIND], true) && $required > 1
            ? DB::table('cleaning_worker_attendance_proofs')->where('cleaning_booking_id', $booking->id)
                ->whereNotNull('confirmed_at')->pluck('worker_assignment_id')->all()
            : null;
        $verifiedArrivals = $confirmedIds === null ? $arrived : $arrived->filter(
            fn ($assignment): bool => in_array($assignment->id, $confirmedIds, true)
        );

        return [
            'bookingId' => (int) $booking->id,
            'bookingNumber' => (string) $booking->booking_number,
            'requiredWorkers' => $required,
            'acceptedWorkers' => $accepted->count(),
            // Physical arrival is not the same as supervisor-verified attendance.
            // Keep both counts so a worker who has just arrived remains visible
            // even before the supervisor enters their six-digit code.
            'physicallyArrivedWorkers' => $arrived->count(),
            'arrivedWorkers' => $verifiedArrivals->count(),
            'teamReady' => $verifiedArrivals->count() >= $required,
            'pendingAttendanceWorkers' => $arrived->count() - $verifiedArrivals->count(),
            // Only disclose workers who have accepted this booking to its
            // currently assigned supervisor. Pending candidates must not leak
            // contact information or appear as accepted team members.
            'workers' => $accepted->map(fn ($assignment): array => [
                'assignmentId' => $assignment->id,
                'workerId' => $assignment->worker_id,
                'name' => $assignment->worker?->user?->name,
                'phone' => $assignment->worker?->user?->phone,
                'status' => $assignment->status?->value ?? (string) $assignment->status,
                'acceptedAt' => $assignment->accepted_at?->toIso8601String(),
                'startedTravelAt' => $assignment->started_travel_at?->toIso8601String(),
                'arrivedAt' => $assignment->arrived_at?->toIso8601String(),
                'attendanceConfirmed' => $confirmedIds === null ? $assignment->arrived_at !== null
                    : in_array($assignment->id, $confirmedIds, true),
            ])->values()->all(),
        ];
    }

    public function summary(CleaningBooking $booking): array
    {
        $attendance = $this->attendance($booking);
        $daily = $booking->contract_version === 'v3'
            ? app(CleaningV3DailyBookingProjection::class)->present($booking, auth()->user()) : null;
        $state = (string) ($booking->supervised_state ?: 'staffing');
        $terminal = in_array($booking->status, [
            \Modules\Cleaning\Enums\CleaningBookingStatus::Completed,
            \Modules\Cleaning\Enums\CleaningBookingStatus::Cancelled,
        ], true);
        $actions = $terminal ? [] : ['report_incident', 'request_replacement'];
        if (! $terminal && $attendance['teamReady']) {
            if (in_array($state, ['staffing', 'verification_pending'], true)
                && in_array($booking->status, [
                    \Modules\Cleaning\Enums\CleaningBookingStatus::WorkerAssigned,
                    \Modules\Cleaning\Enums\CleaningBookingStatus::AwaitingStartVerification,
                ], true)) {
                $actions[] = 'request_verification';
                if ($state === 'verification_pending') {
                    $actions[] = 'confirm_verification';
                }
            }
            if ($state === 'verified') {
                $actions[] = 'start';
            }
        }
        if ($booking->status === \Modules\Cleaning\Enums\CleaningBookingStatus::InProgress
            && $state === 'in_progress') {
            $actions = array_merge($actions, ['request_extension', 'request_handover', 'add_media']);
        }
        if (in_array($state, ['handover_pending', 'handover_confirmed'], true) && ! $terminal) {
            $actions[] = 'add_media';
        }
        if ($state === 'handover_confirmed' && ! $terminal) {
            $actions[] = 'submit_report';
        }
        $minutes = $daily['durationMinutes'] ?? max(1, (int) ($booking->supervised_duration_minutes ?: ceil(
            ((float) $booking->estimated_hours * 60) / max(1, (int) $booking->number_of_workers)
        )));
        $scheduledEnd = $booking->supervised_scheduled_end_at;
        $scheduledStart = null;
        if ($booking->scheduled_date && $booking->scheduled_time) {
            $scheduledStart = \Carbon\Carbon::parse(
                $booking->scheduled_date->format('Y-m-d').' '.$booking->scheduled_time,
                config('app.timezone')
            );
            $scheduledEnd ??= $scheduledStart->copy()->addMinutes($minutes);
        }
        if ($daily !== null) {
            $execution = app(CleaningV3DailyBookingProjection::class)->execution($booking);
            $scheduledStart = $execution?->startsAt();
            $scheduledEnd = $execution?->endsAt();
            $state = $daily['state'];
            $actions = $daily['allowedActions'];
        }

        return [
            'id' => $booking->id,
            'customerPayment' => \App\Services\Payments\OperationalCustomerPayment::cleaning($booking),
            // Expose visit identities only to the currently assigned supervisor
            // through the already authorization-scoped summary endpoint.
            'contractVersion' => (string) ($booking->contract_version ?? '') === 'v3' ? 3 : 2,
            'v3VisitIds' => array_column($attendance['v3Visits'] ?? [], 'visitId'),
            'v3Visits' => $attendance['v3Visits'] ?? [],
            'bookingNumber' => $booking->booking_number,
            'bookingReview' => app(CleaningBookingReviewService::class)->bookingReview($booking),
            ...app(CleaningBookingReviewService::class)->forActor($booking, auth()->user()),
            'serviceType' => (string) $booking->booking_kind,
            'status' => $booking->status?->value ?? (string) $booking->status,
            'teamState' => $state,
            'scheduledDate' => $daily['scheduledDate'] ?? $booking->scheduled_date?->format('Y-m-d'),
            'scheduledTime' => $daily['scheduledTime'] ?? mb_substr((string) $booking->scheduled_time, 0, 5),
            'scheduledStartAt' => $scheduledStart?->toIso8601String(),
            'scheduledEndAt' => $scheduledEnd?->toIso8601String(),
            'originalScheduledEndAt' => $booking->supervised_original_end_at?->toIso8601String(),
            'workStartedAt' => isset($execution) ? $execution->work_started_at?->toIso8601String() : $booking->work_started_at?->toIso8601String(),
            'workFinishedAt' => isset($execution) ? $execution->work_finished_at?->toIso8601String() : $booking->work_finished_at?->toIso8601String(),
            'durationMinutes' => $minutes,
            'requiredWorkers' => $attendance['requiredWorkers'],
            'acceptedWorkers' => $attendance['acceptedWorkers'],
            'physicallyArrivedWorkers' => $attendance['physicallyArrivedWorkers'],
            'arrivedWorkers' => $attendance['arrivedWorkers'],
            'teamReady' => $attendance['teamReady'],
            'pendingAttendanceWorkers' => $attendance['pendingAttendanceWorkers'],
            'serverNow' => now()->toIso8601String(),
            'timezone' => config('app.timezone'),
            'allowedActions' => $booking->contract_version === 'v3' ? ($daily['allowedActions'] ?? []) : array_values(array_unique($actions)),
            ...($daily !== null ? ['dailyBooking' => $daily] : []),
        ];
    }

    public function activity(int $bookingId, int $userId, string $action, array $metadata = []): void
    {
        DB::table('cleaning_supervisor_activity')->insert([
            'cleaning_booking_id' => $bookingId,
            'actor_user_id' => $userId,
            'action' => $action,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
