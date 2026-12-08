<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use App\Support\Broadcast\BroadcastAfterResponse;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Enums\CleaningTimeWarningResponse;
use Modules\Cleaning\Events\ArrivalVerified;
use Modules\Cleaning\Events\CleaningBookingTrackingUpdated;
use Modules\Cleaning\Events\CompletionDecisionMade;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\Cleaning\Models\CleaningTimeWarning;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CleaningBookingSessionLifecycleService
{
    private const SECURITY_CODE_TTL_MINUTES = 10;

    private const SECURITY_CODE_LENGTH = 4;

    private const MAX_SECURITY_CODE_ATTEMPTS = 5;

    public function __construct(
        private readonly DepositService $depositService,
        private readonly CleaningBookingSessionWorkerPricingService $pricingService,
        private readonly CleaningExtendedTimePricingService $extensionPricingService,
        private readonly CleaningLifecycleNotificationService $lifecycleNotifications,
        private readonly CleaningLocalQaClock $qaClock,
    ) {}

    public function startTravel(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        Worker $worker,
    ): CleaningBookingSession {
        return DB::transaction(function () use ($booking, $session, $worker): CleaningBookingSession {
            $locked = $this->lockSession($booking, $session);
            $this->assertSessionNotTerminal($locked);
            $assignment = $this->activeAssignment($locked, $worker, true);

            // Require a complete crew and active supervisor before travel, while the booking is locked.
            if ($booking->contract_version === 'v3' && app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking, $locked)) {
                if ($locked->acceptedWorkerCount() < $locked->requiredWorkerCount()) {
                    throw new InvalidArgumentException('V3_TEAM_NOT_READY');
                }
                if (app(CleaningGroupCustodyPolicy::class)->visitRequiresSupervisor($locked)
                    && app(CleaningSupervisorAssignmentService::class)->activeSupervisorId($booking) === null) {
                    throw new InvalidArgumentException('V3_SUPERVISOR_REQUIRED');
                }
            }

            if ($assignment->started_travel_at === null) {
                $this->qaClock->forScheduling($locked, auth()->user() instanceof \App\Models\User ? auth()->user() : null, 'worker_start_travel');
                $startedAt = now();
                $attendanceResolvedAt = ($assignment->late_reported_at !== null || $assignment->no_travel_reported_at !== null)
                    ? ($assignment->attendance_resolved_at ?? $startedAt)
                    : $assignment->attendance_resolved_at;
                $assignment->forceFill([
                    'started_travel_at' => $startedAt,
                    'attendance_resolved_at' => $attendanceResolvedAt,
                ])->save();
                if ($locked->started_travel_at === null) {
                    $locked->forceFill(['started_travel_at' => $startedAt])->save();
                }
            }

            $this->syncParentStatus($booking);

            return $this->freshSession($locked);
        });
    }

    public function arrive(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        Worker $worker,
    ): CleaningBookingSession {
        return DB::transaction(function () use ($booking, $session, $worker): CleaningBookingSession {
            $locked = $this->lockSession($booking, $session);
            $this->assertSessionNotTerminal($locked);
            $assignment = $this->activeAssignment($locked, $worker, true);

            if ($assignment->started_travel_at === null) {
                throw new InvalidArgumentException('Worker must start travel before marking session arrival.');
            }

            if ($assignment->arrived_at === null) {
                $arrivedAt = now();
                $assignment->forceFill([
                    'status' => CleaningBookingWorkerAssignmentStatus::AwaitingStartVerification,
                    'arrived_at' => $arrivedAt,
                    'start_approved_at' => null,
                ])->save();

                $locked->forceFill([
                    'status' => CleaningBookingSessionStatus::AwaitingStartVerification,
                    'arrived_at' => $locked->arrived_at ?? $arrivedAt,
                ])->save();
            }

            $this->syncParentStatus($booking);

            return $this->freshSession($locked);
        });
    }

    /** @return array{securityCode:string,expiresAt:string} */
    public function issueSecurityCode(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        Worker $worker,
    ): array {
        return DB::transaction(function () use ($booking, $session, $worker): array {
            $locked = $this->lockSession($booking, $session);
            $this->assertSessionNotTerminal($locked);
            if ($booking->contract_version === 'v3'
                && $locked->supervision_mode === CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR) {
                throw new InvalidArgumentException('Supervisor-managed V3 verification must use the supervisor workflow.');
            }
            $assignment = $this->activeAssignment($locked, $worker, true);

            if ($assignment->arrived_at === null) {
                throw new InvalidArgumentException('Worker must arrive before requesting a session security code.');
            }
            if ($assignment->start_approved_at !== null || $assignment->work_started_at !== null) {
                throw new InvalidArgumentException('Session work has already been approved for this worker.');
            }

            if (CleaningV3OperationalAdmissionService::admitted($booking)
                && $locked->supervision_mode === CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR) {
                throw new InvalidArgumentException('V3_SUPERVISOR_ACTION_REQUIRED');
            }
            $generated = $this->uniqueSecurityCode($locked);
            $expiresAt = now()->addMinutes(self::SECURITY_CODE_TTL_MINUTES);

            DB::table('booking_security_codes')->updateOrInsert(
                [
                    'booking_id' => $locked->id,
                    'booking_type' => $locked->getMorphClass(),
                    'worker_id' => $worker->id,
                ],
                [
                    'code' => $generated['hash'],
                    'code_hash' => $generated['hash'],
                    'attempts' => 0,
                    'expires_at' => $expiresAt,
                    'consumed_at' => null,
                    'last_attempt_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );

            return [
                'securityCode' => $generated['code'],
                'expiresAt' => $expiresAt->toIso8601String(),
            ];
        });
    }

    public function confirmMatchingSecurityCodeForBooking(
        CleaningBooking $booking,
        int $customerId,
        string $code,
    ): ?CleaningBookingSession {
        $this->assertCustomerOwnsBooking($booking, $customerId);

        $sessionIds = CleaningBookingSession::query()
            ->where('cleaning_booking_id', $booking->id)
            ->where('status', '!=', CleaningBookingSessionStatus::Superseded->value)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->values();

        if ($sessionIds->isEmpty()) {
            return null;
        }

        $providedHash = $this->securityCodeHash($code);
        $sessionMorph = (new CleaningBookingSession())->getMorphClass();
        $record = DB::table('booking_security_codes')
            ->whereIn('booking_id', $sessionIds->all())
            ->where('booking_type', $sessionMorph)
            ->where(function ($query) use ($providedHash, $code): void {
                $query->where('code_hash', $providedHash)
                    ->orWhere(function ($legacy) use ($code): void {
                        $legacy->whereNull('code_hash')->where('code', $code);
                    });
            })
            ->orderByRaw('consumed_at is null desc')
            ->orderByDesc('id')
            ->first();

        if (! $record) {
            return null;
        }

        $session = CleaningBookingSession::query()
            ->where('cleaning_booking_id', $booking->id)
            ->find((int) $record->booking_id);

        if (! $session instanceof CleaningBookingSession) {
            return null;
        }

        return $this->confirmSecurityCode($booking, $session, $customerId, $code);
    }

    public function confirmSecurityCode(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        int $customerId,
        string $code,
    ): CleaningBookingSession {
        $this->assertCustomerOwnsBooking($booking, $customerId);

        $verifiedWorkerId = null;
        $verifiedNow = false;
        $updatedSession = DB::transaction(function () use (
            $booking,
            $session,
            $code,
            &$verifiedWorkerId,
            &$verifiedNow,
        ): ?CleaningBookingSession {
            $locked = $this->lockSession($booking, $session);
            abort_if($booking->contract_version === 'v3'
                && $locked->supervision_mode === CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR,
                409, 'V3_SUPERVISOR_EXECUTION_REQUIRED');
            $this->assertSessionNotTerminal($locked);
            $providedHash = $this->securityCodeHash($code);

            $record = DB::table('booking_security_codes')
                ->where('booking_id', $locked->id)
                ->where('booking_type', $locked->getMorphClass())
                ->where(function ($query) use ($providedHash, $code): void {
                    $query->where('code_hash', $providedHash)
                        ->orWhere(function ($legacy) use ($code): void {
                            $legacy->whereNull('code_hash')->where('code', $code);
                        });
                })
                ->orderByRaw('consumed_at is null desc')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $record) {
                $this->incrementActiveSecurityCodeAttempts($locked);
                return null;
            }

            if (($record->consumed_at ?? null) !== null) {
                return $this->freshSession($locked);
            }

            if ((int) ($record->attempts ?? 0) >= self::MAX_SECURITY_CODE_ATTEMPTS) {
                throw new HttpException(429, 'Too many failed verification attempts. Please try again later.');
            }

            if (now()->greaterThan(Carbon::parse((string) $record->expires_at))) {
                throw ValidationException::withMessages(['code' => ['Security code has expired.']]);
            }

            $workerId = (int) ($record->worker_id ?? 0);
            $verifiedWorkerId = $workerId > 0 ? $workerId : null;
            $assignment = CleaningBookingSessionWorkerAssignment::query()
                ->where('cleaning_booking_session_id', $locked->id)
                ->where('worker_id', $workerId)
                ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues())
                ->lockForUpdate()
                ->first();

            if (! $assignment instanceof CleaningBookingSessionWorkerAssignment || $assignment->arrived_at === null) {
                throw ValidationException::withMessages([
                    'code' => ['Worker must arrive before this session security code can be verified.'],
                ]);
            }

            $verifiedAt = now();
            $verifiedNow = true;
            $assignment->forceFill([
                'status' => CleaningBookingWorkerAssignmentStatus::StartApproved,
                'start_approved_at' => $assignment->start_approved_at ?? $verifiedAt,
            ])->save();

            DB::table('booking_security_codes')->where('id', $record->id)->update([
                'attempts' => ((int) ($record->attempts ?? 0)) + 1,
                'consumed_at' => $verifiedAt,
                'last_attempt_at' => $verifiedAt,
                'updated_at' => $verifiedAt,
            ]);

            $approvedCount = CleaningBookingSessionWorkerAssignment::query()
                ->where('cleaning_booking_session_id', $locked->id)
                ->whereIn('status', [
                    CleaningBookingWorkerAssignmentStatus::StartApproved->value,
                    CleaningBookingWorkerAssignmentStatus::InProgress->value,
                    CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value,
                    CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested->value,
                    CleaningBookingWorkerAssignmentStatus::Completed->value,
                ])
                ->count();

            $locked->forceFill([
                'status' => $approvedCount >= $locked->requiredWorkerCount()
                    ? CleaningBookingSessionStatus::AwaitingWorkerStartConfirmation
                    : CleaningBookingSessionStatus::AwaitingStartVerification,
                'customer_confirmed_at' => $verifiedAt,
            ])->save();

            $this->syncParentStatus($booking);

            return $this->freshSession($locked);
        });

        if ($updatedSession === null) {
            // Return the validation error after committing the failed attempt.
            throw ValidationException::withMessages(['code' => ['Invalid security code.']]);
        }

        if ($verifiedNow && $verifiedWorkerId !== null) {
            $this->broadcastStartVerified(
                $booking,
                $updatedSession,
                $verifiedWorkerId,
            );
        }

        return $updatedSession;
    }

    private function broadcastStartVerified(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        int $workerId,
    ): void {
        $freshBooking = $booking->fresh() ?? $booking;
        $parentStatus = $freshBooking->status instanceof CleaningBookingStatus
            ? $freshBooking->status->value
            : (string) $freshBooking->status;
        $sessionStatus = $session->status instanceof CleaningBookingSessionStatus
            ? $session->status->value
            : (string) $session->status;
        $assignment = CleaningBookingSessionWorkerAssignment::query()
            ->where('cleaning_booking_session_id', $session->id)
            ->where('worker_id', $workerId)
            ->first();
        $arrivedAt = $assignment?->arrived_at?->toIso8601String()
            ?? $session->arrived_at?->toIso8601String()
            ?? now()->toIso8601String();

        BroadcastAfterResponse::send(new ArrivalVerified(
            (int) $freshBooking->id,
            $workerId,
            $arrivedAt,
            $parentStatus,
            (int) $session->id,
        ));
        BroadcastAfterResponse::send(new CleaningBookingTrackingUpdated(
            (int) $freshBooking->id,
            [
                'cleaningBookingId' => (int) $freshBooking->id,
                'bookingId' => (int) $freshBooking->id,
                'status' => $parentStatus,
                'sessionId' => (int) $session->id,
                'sessionStatus' => $sessionStatus,
                'workerId' => $workerId,
                'startApprovedAt' => $assignment?->start_approved_at?->toIso8601String(),
                'updatedAt' => now()->toIso8601String(),
            ],
        ));
    }

    public function startWork(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        Worker $worker,
        bool $supervisorVerified = false,
    ): CleaningBookingSession {
        return DB::transaction(function () use ($booking, $session, $worker, $supervisorVerified): CleaningBookingSession {
            if ((string) ($booking->contract_version ?? '') === 'v3') {
                // V3 clock commands lock parent before visit. Keep the same
                // order in the approved work-start path to avoid deadlocks.
                CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            }
            $locked = $this->lockSession($booking, $session);
            $this->assertSessionNotTerminal($locked);
            if ((string) ($booking->contract_version ?? '') === 'v3'
                && $locked->status === CleaningBookingSessionStatus::Paused) {
                throw new InvalidArgumentException('Paused V3 visits can only restart through the authorized resume command.');
            }
            $assignment = $this->activeAssignment($locked, $worker, true);

            if (CleaningV3OperationalAdmissionService::admitted($booking)) {
                if (app(CleaningGroupCustodyPolicy::class)->visitRequiresSupervisor($locked)
                    && app(CleaningSupervisorAssignmentService::class)->activeSupervisorId($booking) === null) {
                    throw new InvalidArgumentException('V3_SUPERVISOR_REQUIRED');
                }
                if ($locked->supervision_mode === CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR && ! $supervisorVerified) {
                    throw new InvalidArgumentException('V3_SUPERVISOR_ACTION_REQUIRED');
                }
                try {
                    app(CleaningV3OperationalAdmissionService::class)->assertVisitPayable($booking, $locked);
                    app(CleaningV3MaterialPreparation::class)->assertReceived($booking, $locked);
                    app(CleaningV3EquipmentResumeGuard::class)->assertReceived($locked);
                } catch (\DomainException $e) {
                    throw new InvalidArgumentException($e->getMessage());
                }
            }
            if ($assignment->arrived_at === null) {
                throw new InvalidArgumentException('Worker must arrive before starting session work.');
            }
            if ($assignment->start_approved_at === null) {
                throw new InvalidArgumentException('Customer must verify the session security code before work can start.');
            }

            if ($assignment->work_started_at === null) {
                $startedAt = now();
                $assignment->forceFill([
                    'status' => CleaningBookingWorkerAssignmentStatus::InProgress,
                    'work_started_at' => $startedAt,
                ])->save();

                if ($locked->work_started_at === null) {
                    $updates = ['work_started_at' => $startedAt];
                    if ((string) $locked->session_type === CleaningBookingSession::TYPE_OPEN_TIME) {
                        $updates['open_time_ceiling_ends_at'] = $startedAt->copy()->addMinutes(
                            max(15, (int) ($locked->open_time_expected_max_minutes ?? 480)),
                        );
                    }
                    $locked->forceFill($updates)->save();
                }
            }

            $startedCount = CleaningBookingSessionWorkerAssignment::query()
                ->where('cleaning_booking_session_id', $locked->id)
                ->whereNotNull('work_started_at')
                ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
                ->count();

            $locked->forceFill([
                'status' => $startedCount >= $locked->requiredWorkerCount()
                    ? CleaningBookingSessionStatus::InProgress
                    : CleaningBookingSessionStatus::AwaitingWorkerStartConfirmation,
            ])->save();

            if ((string) ($booking->contract_version ?? '') === 'v3'
                && $locked->status === CleaningBookingSessionStatus::InProgress) {
                // The verified session start, not an untrusted timer button,
                // opens exactly one authoritative interval for V3.
                app(CleaningV3WorkClockCommandService::class)
                    ->initializeApprovedVisit((int) $booking->id, (int) $locked->id);
            }

            $this->syncParentStatus($booking);

            return $this->freshSession($locked);
        });
    }

    public function requestCompletion(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        Worker $worker,
        ?string $message = null,
        bool $supervisorVerified = false,
    ): CleaningBookingSession {
        return DB::transaction(function () use ($booking, $session, $worker, $message, $supervisorVerified): CleaningBookingSession {
            if ((string) ($booking->contract_version ?? '') === 'v3') {
                CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            }
            $locked = $this->lockSession($booking, $session);
            $this->assertSessionNotTerminal($locked);
            $assignment = $this->activeAssignment($locked, $worker, true);

            if (CleaningV3OperationalAdmissionService::admitted($booking)
                && $locked->supervision_mode === CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR && ! $supervisorVerified) {
                throw new InvalidArgumentException('V3_SUPERVISOR_ACTION_REQUIRED');
            }
            if ($assignment->work_started_at === null) {
                throw new InvalidArgumentException('Session work must start before requesting completion.');
            }

            if ($assignment->work_finished_at === null) {
                $finishedAt = now();
                $assignment->forceFill([
                    'status' => CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion,
                    'work_finished_at' => $finishedAt,
                    'worker_completion_message' => $this->nullableTrimmed($message),
                ])->save();
            }

            $readyCount = CleaningBookingSessionWorkerAssignment::query()
                ->where('cleaning_booking_session_id', $locked->id)
                ->whereIn('status', [
                    CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value,
                    CleaningBookingWorkerAssignmentStatus::Completed->value,
                ])
                ->count();

            $readyForCustomer = $readyCount >= $locked->requiredWorkerCount();
            if ($readyForCustomer && (string) ($booking->contract_version ?? '') === 'v3') {
                // Finish the entire visit's clock exactly once when the last
                // assigned worker finishes; partial team work keeps running.
                app(CleaningV3WorkClockCommandService::class)
                    ->stopForApprovedCompletion((int) $booking->id, (int) $locked->id);
            }
            $locked->forceFill([
                'status' => $readyForCustomer
                    ? CleaningBookingSessionStatus::AwaitingCustomerCompletion
                    : CleaningBookingSessionStatus::InProgress,
                'work_finished_at' => $readyForCustomer
                    ? ($locked->work_finished_at ?? now())
                    : null,
                'payment_status' => $readyForCustomer
                    ? ((string) ($booking->contract_version ?? '') === 'v3' ? 'pending' : 'ready')
                    : ($locked->payment_status ?: 'pending'),
            ])->save();

            $this->syncParentStatus($booking);

            return $this->freshSession($locked);
        });
    }

    /**
     * @return array{booking:CleaningBooking,session:CleaningBookingSession,extensionPricing:array<string,mixed>,warning:CleaningTimeWarning}
     */
    public function requestExtension(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        int $customerId,
        int $additionalMinutes,
        ?string $customerMessage = null,
        ?int $workerId = null,
    ): array {
        $this->assertCustomerOwnsBooking($booking, $customerId);

        $fromStatus = $booking->status instanceof CleaningBookingStatus
            ? $booking->status->value
            : (string) $booking->status;
        if ($booking->contract_version === 'v3') {
            throw \Illuminate\Validation\ValidationException::withMessages(['extension' => ['V3_EXTENSION_APPROVAL_REQUIRED']]);
        }
        \App\Services\Payments\OperationalCustomerPayment::assertLegacyCleaningMutationAllowed($booking);
        $extensionPricing = $this->extensionPricingService->quoteForBooking(
            $booking,
            $additionalMinutes,
        );
        $decisionWorkerId = null;

        $result = DB::transaction(function () use (
            $booking,
            $session,
            $additionalMinutes,
            $customerMessage,
            $workerId,
            $extensionPricing,
            &$decisionWorkerId,
        ): array {
            $locked = $this->lockSession($booking, $session);

            if ($locked->status !== CleaningBookingSessionStatus::AwaitingCustomerCompletion) {
                throw ValidationException::withMessages([
                    'status' => ['Session is not waiting for completion confirmation.'],
                ]);
            }

            $assignmentQuery = CleaningBookingSessionWorkerAssignment::query()
                ->where('cleaning_booking_session_id', $locked->id)
                ->where(
                    'status',
                    CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value,
                );

            if ($workerId !== null) {
                $assignmentQuery->where('worker_id', $workerId);
            }

            $assignment = $assignmentQuery
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $assignment instanceof CleaningBookingSessionWorkerAssignment) {
                throw ValidationException::withMessages([
                    'workerId' => ['No worker is waiting for completion confirmation for this session.'],
                ]);
            }

            $decisionWorkerId = (int) $assignment->worker_id;

            $warning = CleaningTimeWarning::query()->create([
                'booking_id' => $booking->id,
                'booking_type' => $booking->getMorphClass(),
                'cleaning_booking_session_id' => $locked->id,
                'worker_id' => $decisionWorkerId,
                'customer_response' => CleaningTimeWarningResponse::ExtendTime->value,
                'customer_message' => $customerMessage,
                'worker_response' => null,
                'sent_at' => now(),
                'customer_responded_at' => now(),
                'worker_responded_at' => null,
                'additional_minutes' => $additionalMinutes,
                'quoted_base_amount' => $extensionPricing['baseAmount'],
                'quoted_admin_margin_amount' => $extensionPricing['adminMargin'],
                'quoted_amount' => $extensionPricing['calculatedExtensionPrice'],
                'quoted_currency' => $extensionPricing['currency'],
                'price_applied_at' => null,
                'worker_reject_message' => null,
            ]);

            $assignment->forceFill([
                'status' => CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested,
            ])->save();

            $locked->forceFill([
                'status' => CleaningBookingSessionStatus::TimeExtensionRequested,
            ])->save();

            $this->syncParentStatus($booking);

            return [
                'session' => $this->freshSession($locked),
                'warning' => $warning->fresh(['booking', 'session']),
            ];
        });

        $updatedBooking = $booking->fresh() ?? $booking;
        $updatedSession = $result['session'];
        $warning = $result['warning'];
        $parentStatus = $updatedBooking->status instanceof CleaningBookingStatus
            ? $updatedBooking->status->value
            : (string) $updatedBooking->status;
        $sessionStatus = $updatedSession->status instanceof CleaningBookingSessionStatus
            ? $updatedSession->status->value
            : (string) $updatedSession->status;
        $occurredAt = now()->toIso8601String();

        BroadcastAfterResponse::send(new CleaningBookingTrackingUpdated(
            (int) $updatedBooking->id,
            [
                'cleaningBookingId' => (int) $updatedBooking->id,
                'bookingId' => (int) $updatedBooking->id,
                'status' => $parentStatus,
                'sessionId' => (int) $updatedSession->id,
                'sessionStatus' => $sessionStatus,
                'workerId' => $decisionWorkerId,
                'warningId' => (int) $warning->id,
                'decision' => 'extension_requested',
                'updatedAt' => $occurredAt,
            ],
        ));

        BroadcastAfterResponse::send(new CompletionDecisionMade(
            (int) $updatedBooking->id,
            $decisionWorkerId,
            'extension_requested',
            $customerMessage,
            $occurredAt,
            $parentStatus,
            (int) $warning->id,
            (int) $updatedSession->id,
        ));

        if ($decisionWorkerId !== null) {
            $this->lifecycleNotifications->notifyWorkerById(
                booking: $updatedBooking,
                workerId: $decisionWorkerId,
                canonicalType: 'cleaning.booking.time_extension_requested',
                action: 'time_extension_requested',
                actorRole: 'customer',
                fromStatus: $fromStatus,
                occurredAt: $occurredAt,
                extraData: [
                    'warningId' => (int) $warning->id,
                    'sessionId' => (int) $updatedSession->id,
                    'sessionStatus' => $sessionStatus,
                ],
                templateContext: [
                    'warningId' => (int) $warning->id,
                    'session_number' => (int) $updatedSession->sequence,
                ],
            );
        }

        return [
            'booking' => $updatedBooking,
            'session' => $updatedSession,
            'extensionPricing' => $extensionPricing,
            'warning' => $warning,
        ];
    }

    public function rejectCompletion(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        int $customerId,
        ?string $message = null,
    ): CleaningBookingSession {
        $this->assertCustomerOwnsBooking($booking, $customerId);

        $workerIds = [];
        $updatedSession = DB::transaction(function () use (
            $booking,
            $session,
            $message,
            &$workerIds,
        ): CleaningBookingSession {
            if ((string) ($booking->contract_version ?? '') === 'v3') {
                CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            }
            $locked = $this->lockSession($booking, $session);
            $this->assertSessionNotTerminal($locked);

            if ($locked->status !== CleaningBookingSessionStatus::AwaitingCustomerCompletion) {
                throw new InvalidArgumentException(
                    'Session must be awaiting customer completion confirmation.',
                );
            }

            $assignments = CleaningBookingSessionWorkerAssignment::query()
                ->where('cleaning_booking_session_id', $locked->id)
                ->whereIn('status', [
                    CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value,
                    CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested->value,
                ])
                ->lockForUpdate()
                ->get();

            $workerIds = $assignments
                ->pluck('worker_id')
                ->map(static fn (mixed $workerId): int => (int) $workerId)
                ->filter(static fn (int $workerId): bool => $workerId > 0)
                ->unique()
                ->values()
                ->all();

            foreach ($assignments as $assignment) {
                $assignment->forceFill([
                    'status' => CleaningBookingWorkerAssignmentStatus::InProgress,
                    'work_finished_at' => null,
                    'worker_completion_message' => null,
                ])->save();
            }

            if ((string) ($booking->contract_version ?? '') === 'v3') {
                app(CleaningV3WorkClockCommandService::class)
                    ->resumeAfterRejectedCompletion((int) $booking->id, (int) $locked->id);
            }

            $locked->forceFill([
                'status' => CleaningBookingSessionStatus::InProgress,
                'work_finished_at' => null,
                'payment_status' => 'pending',
                'payment_settled_at' => null,
            ])->save();

            $booking->forceFill([
                'customer_completion_rejection_message' => $this->nullableTrimmed($message),
                'completion_rejected_at' => now(),
                'work_finished_at' => null,
            ])->saveQuietly();

            $this->syncParentStatus($booking);

            return $this->freshSession($locked);
        });

        $this->broadcastCompletionRejected(
            $booking,
            $updatedSession,
            $workerIds,
            $this->nullableTrimmed($message),
        );

        return $updatedSession;
    }

    /**
     * @param  array<int,int>  $workerIds
     */
    private function broadcastCompletionRejected(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        array $workerIds,
        ?string $message,
    ): void {
        $freshBooking = $booking->fresh() ?? $booking;
        $parentStatus = $freshBooking->status instanceof CleaningBookingStatus
            ? $freshBooking->status->value
            : (string) $freshBooking->status;
        $sessionStatus = $session->status instanceof CleaningBookingSessionStatus
            ? $session->status->value
            : (string) $session->status;
        $decidedAt = now()->toIso8601String();

        BroadcastAfterResponse::send(new CleaningBookingTrackingUpdated(
            (int) $freshBooking->id,
            [
                'cleaningBookingId' => (int) $freshBooking->id,
                'bookingId' => (int) $freshBooking->id,
                'status' => $parentStatus,
                'sessionId' => (int) $session->id,
                'sessionStatus' => $sessionStatus,
                'decision' => 'rejected',
                'message' => $message,
                'updatedAt' => $decidedAt,
            ],
        ));

        if ($workerIds === []) {
            BroadcastAfterResponse::send(new CompletionDecisionMade(
                (int) $freshBooking->id,
                null,
                'rejected',
                $message,
                $decidedAt,
                $parentStatus,
                null,
                (int) $session->id,
            ));

            return;
        }

        foreach ($workerIds as $workerId) {
            BroadcastAfterResponse::send(new CompletionDecisionMade(
                (int) $freshBooking->id,
                $workerId,
                'rejected',
                $message,
                $decidedAt,
                $parentStatus,
                null,
                (int) $session->id,
            ));

            $this->lifecycleNotifications->notifyWorkerById(
                booking: $freshBooking,
                workerId: $workerId,
                canonicalType: 'cleaning.booking.completion_rejected',
                action: 'completion_rejected',
                actorRole: 'customer',
                fromStatus: CleaningBookingStatus::AwaitingCustomerCompletion->value,
                occurredAt: $decidedAt,
                extraData: [
                    'sessionId' => (int) $session->id,
                    'sessionStatus' => $sessionStatus,
                    'message' => $message,
                ],
                templateContext: [
                    'session_number' => (int) $session->sequence,
                ],
            );
        }
    }

    public function cancelRemainingSessions(
        CleaningBooking $booking,
        string $actorRole,
        ?string $reason,
        float $cancellationFee = 0.0,
    ): CleaningBooking {
        return DB::transaction(function () use ($booking, $actorRole, $reason, $cancellationFee): CleaningBooking {
            $lockedBooking = CleaningBooking::query()
                ->whereKey($booking->id)
                ->lockForUpdate()
                ->firstOrFail();

            $cancelledAt = now();
            $sessions = CleaningBookingSession::query()
                ->where('cleaning_booking_id', $lockedBooking->id)
                ->lockForUpdate()
                ->get();

            foreach ($sessions as $session) {
                if ($session->isTerminal()) {
                    continue;
                }

                CleaningBookingSessionWorkerAssignment::query()
                    ->where('cleaning_booking_session_id', $session->id)
                    ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues())
                    ->update([
                        'status' => CleaningBookingWorkerAssignmentStatus::Cancelled->value,
                        'updated_at' => $cancelledAt,
                    ]);

                $session->forceFill([
                    'status' => CleaningBookingSessionStatus::Cancelled,
                    'cancelled_at' => $cancelledAt,
                    'cancellation_reason' => $reason,
                    'cancelled_by_role' => $actorRole,
                    'cancellation_fee' => max(0.0, $cancellationFee),
                ])->save();
            }

            $lockedBooking->forceFill([
                'cancellation_fee' => max(0.0, $cancellationFee),
            ])->saveQuietly();

            $this->syncParentStatus($lockedBooking);

            return $lockedBooking->fresh() ?? $lockedBooking;
        });
    }

    public function confirmCompletion(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        int $customerId,
        bool $administrative = false,
    ): CleaningBookingSession {
        if (! $administrative) {
            $this->assertCustomerOwnsBooking($booking, $customerId);
        }

        $updatedSession = DB::transaction(function () use ($booking, $session, $administrative): CleaningBookingSession {
            if ((string) ($booking->contract_version ?? '') === 'v3') {
                CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            }
            $locked = $this->lockSession($booking, $session);
            if ($locked->status === CleaningBookingSessionStatus::Completed) {
                return $this->freshSession($locked);
            }
            $this->assertSessionNotTerminal($locked);

            if ($locked->status !== CleaningBookingSessionStatus::AwaitingCustomerCompletion) {
                throw new InvalidArgumentException('Session must be awaiting customer completion confirmation.');
            }

            // V2 operational groups require visit-level certified task segments,
            // an approved supervisor liability and conserved funding. No
            // booking-wide or administrative completion shortcut may settle
            // such a visit, including while its quote is still provisional.
            if ($booking->isV2OperationalGroup()) {
                throw ValidationException::withMessages([
                    'execution' => ['V2 group settlement is unavailable until the visit-level funded execution contract is enabled.'],
                ]);
            }

            $completedAt = now();
            $isV3 = (string) ($booking->contract_version ?? '') === 'v3';
            if ($isV3 && ($locked->payment_settled_at !== null || $locked->payment_status === 'settled')) {
                throw ValidationException::withMessages([
                    'funding' => ['V3 payment state requires an independently verified funding reconciliation.'],
                ]);
            }
            if (! $isV3) {
                $this->finalizeOpenTimeSession($booking, $locked, $completedAt);
            }
            CleaningBookingSessionWorkerAssignment::query()
                ->where('cleaning_booking_session_id', $locked->id)
                ->whereIn('status', [
                    CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value,
                    CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested->value,
                ])
                ->update([
                    'status' => CleaningBookingWorkerAssignmentStatus::Completed->value,
                    'work_finished_at' => DB::raw('COALESCE(work_finished_at, CURRENT_TIMESTAMP)'),
                    'updated_at' => $completedAt,
                ]);

            $assignments = CleaningBookingSessionWorkerAssignment::query()
                ->with('worker.deposit')
                ->where('cleaning_booking_session_id', $locked->id)
                ->where('status', CleaningBookingWorkerAssignmentStatus::Completed->value)
                ->get();

            $legacySettlementEligible = false;
            if (! $isV3 && $locked->is_pricing_final) {
                // A frozen customer quote is not an external funding source.
                // Existing sessions may settle only inside that quote; V2
                // supervised visits require configured supervisor liability.
                $conservation = app(CleaningSessionFundingConservationService::class)->assess(
                    $locked->getRawOriginal('total_price'),
                    $assignments->map(static fn (CleaningBookingSessionWorkerAssignment $assignment): array => [
                        'workerAmount' => $assignment->getRawOriginal('worker_amount'),
                        'travelFee' => $assignment->getRawOriginal('travel_fee'),
                    ])->all(),
                    $locked->requiredWorkerCount(),
                    $booking->isV2OperationalGroup() ? null : '0.00',
                );
                if (! in_array($conservation['status'], ['within_quote', 'balanced'], true)) {
                    throw ValidationException::withMessages([
                        'funding' => ['Session funding conservation could not be verified; settlement is blocked.'],
                    ]);
                }

                $legacySettlementEligible = true;
            }

            // A payable session cannot be declared settled without any
            // completed assignment carrying a positive commission.
            if ($legacySettlementEligible
                && (float) $locked->admin_margin_amount > 0
                && $assignments->sum(static fn (CleaningBookingSessionWorkerAssignment $assignment): float => max(0.0, (float) $assignment->admin_margin_amount)) <= 0) {
                throw ValidationException::withMessages([
                    'worker' => ['A payable session requires at least one completed worker commission.'],
                ]);
            }

            // For finalized event days, session pricing explicitly derives the
            // margin from accepted workers' fee allocations. A stale/incomplete
            // allocation must not be marked settled by the presence of 0.01.
            // Do not apply this rule to provisional or Open-Time pricing.
            if (! $isV3 && $locked->session_type === 'event_day' && $locked->is_pricing_final) {
                $sessionFeeCents = (int) round(max(0.0, (float) $locked->admin_margin_amount) * 100);
                $workerFeeCents = $assignments->sum(
                    static fn (CleaningBookingSessionWorkerAssignment $assignment): int => (int) round(max(0.0, (float) $assignment->admin_margin_amount) * 100),
                );
                if ($sessionFeeCents !== $workerFeeCents) {
                    throw ValidationException::withMessages([
                        'worker' => ['Finalized event session commissions do not match the payable worker allocations.'],
                    ]);
                }
            }

            foreach ($assignments as $assignment) {
                if (! $legacySettlementEligible) {
                    continue;
                }

                $worker = $assignment->worker;
                $adminFee = (float) $assignment->admin_margin_amount;
                if ($adminFee > 0 && ! $worker instanceof Worker) {
                    throw ValidationException::withMessages([
                        'worker' => ['A completed commission-bearing session assignment requires a worker.'],
                    ]);
                }
                if ($worker instanceof Worker && $adminFee > 0) {
                    $this->depositService->recordSessionAdminFeeDebit(
                        $worker,
                        $booking,
                        $locked,
                        $adminFee,
                    );
                }
            }

            $completionAttributes = [
                'status' => CleaningBookingSessionStatus::Completed,
                'work_finished_at' => $locked->work_finished_at ?? $completedAt,
                'customer_completed_at' => $administrative ? $locked->customer_completed_at : ($locked->customer_completed_at ?? $completedAt),
            ];

            if ($legacySettlementEligible) {
                $completionAttributes['payment_status'] = 'settled';
                $completionAttributes['payment_settled_at'] = $locked->payment_settled_at ?? $completedAt;
            } elseif ($isV3) {
                // Work completion does not prove collection or funding.
                // The V3 settlement ledger is intentionally a separate gate.
                $completionAttributes['payment_status'] = 'pending';
                $completionAttributes['payment_settled_at'] = null;
            }

            $locked->forceFill($completionAttributes)->save();

            if (! $isV3) {
                $this->refreshOpenTimeParentPricing($booking, $completedAt);
            }

            $this->syncParentStatus($booking);

            $bookingId = (int) $booking->id;
            $sessionId = (int) $locked->id;
            DB::afterCommit(static function () use ($bookingId, $sessionId): void {
                $freshBooking = CleaningBooking::query()->with('customer')->find($bookingId);
                $freshSession = CleaningBookingSession::query()->find($sessionId);

                if ($freshBooking instanceof CleaningBooking && $freshSession instanceof CleaningBookingSession) {
                    app(CleaningEventSessionNotificationService::class)
                        ->notifyCompleted($freshBooking, $freshSession);
                }
            });

            return $this->freshSession($locked);
        });

        $this->broadcastCompletionConfirmed($booking, $updatedSession);

        return $updatedSession;
    }

    private function broadcastCompletionConfirmed(
        CleaningBooking $booking,
        CleaningBookingSession $session,
    ): void {
        $freshBooking = $booking->fresh() ?? $booking;
        $status = $freshBooking->status instanceof CleaningBookingStatus
            ? $freshBooking->status->value
            : (string) $freshBooking->status;
        $sessionStatus = $session->status instanceof CleaningBookingSessionStatus
            ? $session->status->value
            : (string) $session->status;
        $workerId = CleaningBookingSessionWorkerAssignment::query()
            ->where('cleaning_booking_session_id', $session->id)
            ->where('status', CleaningBookingWorkerAssignmentStatus::Completed->value)
            ->orderBy('id')
            ->value('worker_id');

        BroadcastAfterResponse::send(new CleaningBookingTrackingUpdated(
            (int) $freshBooking->id,
            [
                'cleaningBookingId' => (int) $freshBooking->id,
                'bookingId' => (int) $freshBooking->id,
                'status' => $status,
                'sessionId' => (int) $session->id,
                'sessionStatus' => $sessionStatus,
                'decision' => 'approved',
                'updatedAt' => now()->toIso8601String(),
            ],
        ));
        BroadcastAfterResponse::send(new CompletionDecisionMade(
            (int) $freshBooking->id,
            is_numeric($workerId) ? (int) $workerId : null,
            'approved',
            null,
            now()->toIso8601String(),
            $status,
            null,
            (int) $session->id,
        ));
    }

    private function finalizeOpenTimeSession(
        CleaningBooking $booking,
        CleaningBookingSession $session,
        CarbonInterface $completedAt,
    ): void {
        if ((string) $session->session_type !== CleaningBookingSession::TYPE_OPEN_TIME) {
            return;
        }
        if ($session->work_started_at === null) {
            throw new InvalidArgumentException('Open-Time session billing requires an authoritative work start time.');
        }

        $snapshot = is_array($session->pricing_snapshot) ? $session->pricing_snapshot : [];
        if (isset($snapshot['finalizedAt'])) {
            return;
        }

        $finishedAt = $session->work_finished_at ?? $completedAt;
        // Carbon 3 returns fractional units. Bill every started minute before
        // applying the session minimum and configured rounding interval.
        $actualMinutes = max(0, (int) ceil(
            $session->work_started_at->diffInSeconds($finishedAt) / 60
        ));
        $minimumMinutes = max(1, (int) ($snapshot['minimumBillableMinutes'] ?? 60));
        $roundingMinutes = max(1, (int) ($snapshot['roundingMinutes'] ?? 15));
        $billableMinutes = (int) (ceil(max($actualMinutes, $minimumMinutes) / $roundingMinutes) * $roundingMinutes);
        $hourlyRate = max(0.0, (float) ($snapshot['hourlyRate'] ?? 0));
        $workerCount = max(1, (int) ($snapshot['workerCount'] ?? $session->requiredWorkerCount()));
        $finalAmount = round($hourlyRate * $workerCount * ($billableMinutes / 60), 2);

        $session->forceFill([
            'base_price' => $finalAmount,
            'is_pricing_final' => true,
        ])->save();

        $travelFee = 0.0;
        $adminMargin = 0.0;
        $assignments = CleaningBookingSessionWorkerAssignment::query()
            ->where('cleaning_booking_session_id', $session->id)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->with('worker')
            ->orderBy('accepted_at')
            ->orderBy('id')
            ->get();

        foreach ($assignments as $index => $assignment) {
            if (! $assignment->worker instanceof Worker) {
                continue;
            }
            $quote = $this->pricingService->quoteForNextSeat($session->fresh() ?? $session, $assignment->worker, $index);
            $assignment->forceFill([
                'service_share_amount' => $quote['serviceShareAmount'],
                'travel_fee' => $quote['travelFee'],
                'admin_margin_amount' => $quote['adminMarginAmount'],
                'worker_amount' => $quote['workerAmount'],
                'currency' => $quote['currency'],
            ])->save();
            $travelFee += (float) $quote['travelFee'];
            $adminMargin += (float) $quote['adminMarginAmount'];
        }

        $snapshot['actualDurationMinutes'] = $actualMinutes;
        $snapshot['billableDurationMinutes'] = $billableMinutes;
        $snapshot['finalAmount'] = $finalAmount;
        $snapshot['finalizedAt'] = $finishedAt->toIso8601String();
        $session->forceFill([
            'travel_fee' => round($travelFee, 2),
            'admin_margin_amount' => round($adminMargin, 2),
            'total_price' => round($finalAmount + (float) $session->addons_total + $travelFee + $adminMargin, 2),
            'pricing_snapshot' => $snapshot,
        ])->save();
    }

    private function refreshOpenTimeParentPricing(CleaningBooking $booking, CarbonInterface $completedAt): void
    {
        if ((string) $booking->booking_kind !== 'open_time') {
            return;
        }

        $sessions = CleaningBookingSession::query()
            ->where('cleaning_booking_id', $booking->id)
            ->where('session_type', CleaningBookingSession::TYPE_OPEN_TIME)
            ->get();
        if ($sessions->isEmpty()) {
            return;
        }

        $actualMinutes = 0;
        $billableMinutes = 0;
        $allTerminal = true;
        foreach ($sessions as $session) {
            $snapshot = is_array($session->pricing_snapshot) ? $session->pricing_snapshot : [];
            $actualMinutes += (int) ($snapshot['actualDurationMinutes'] ?? 0);
            $billableMinutes += (int) ($snapshot['billableDurationMinutes'] ?? 0);
            $allTerminal = $allTerminal && $session->isTerminal();
        }

        $booking->forceFill([
            'base_price' => round((float) $sessions->sum('base_price'), 2),
            'travel_fee' => round((float) $sessions->sum('travel_fee'), 2),
            'admin_margin_amount' => round((float) $sessions->sum('admin_margin_amount'), 2),
            'total_price' => round((float) $sessions->sum('total_price'), 2),
            'total_hours' => round($actualMinutes / 60, 2),
            'open_time_actual_minutes' => $allTerminal ? $actualMinutes : null,
            'open_time_billable_minutes' => $allTerminal ? $billableMinutes : null,
            'open_time_final_amount' => $allTerminal ? round((float) $sessions->sum('base_price'), 2) : null,
            'open_time_finalized_at' => $allTerminal ? $completedAt : null,
            'is_pricing_final' => $allTerminal,
        ])->saveQuietly();
    }

    private function lockSession(
        CleaningBooking $booking,
        CleaningBookingSession $session,
    ): CleaningBookingSession {
        // Match the supervisor assignment and V3 acceptance lock order.
        // Execution and a supervisor change must never race past one another.
        if ($booking->contract_version === 'v3') {
            CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
        }

        $locked = CleaningBookingSession::query()
            ->whereKey($session->id)
            ->where('cleaning_booking_id', $booking->id)
            ->lockForUpdate()
            ->first();

        if (! $locked instanceof CleaningBookingSession) {
            throw new InvalidArgumentException('Session does not belong to this booking.');
        }

        return $locked;
    }

    private function activeAssignment(
        CleaningBookingSession $session,
        Worker $worker,
        bool $lock = false,
    ): CleaningBookingSessionWorkerAssignment {
        $query = CleaningBookingSessionWorkerAssignment::query()
            ->where('cleaning_booking_session_id', $session->id)
            ->where('worker_id', $worker->id)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues());

        if ($lock) {
            $query->lockForUpdate();
        }

        $assignment = $query->first();
        if (! $assignment instanceof CleaningBookingSessionWorkerAssignment) {
            throw new InvalidArgumentException('Worker is not assigned to this session.');
        }

        return $assignment;
    }

    private function assertCustomerOwnsBooking(CleaningBooking $booking, int $customerId): void
    {
        if ((int) $booking->customer_id !== $customerId) {
            abort(403, 'Booking belongs to another customer.');
        }
    }

    private function assertSessionNotTerminal(CleaningBookingSession $session): void
    {
        if ($session->isTerminal()) {
            throw new InvalidArgumentException('Session is already closed.');
        }
    }

    public function syncParentStatus(CleaningBooking $booking): void
    {
        $sessions = CleaningBookingSession::query()
            ->where('cleaning_booking_id', $booking->id)
            ->where('status', '!=', CleaningBookingSessionStatus::Superseded->value)
            ->lockForUpdate()
            ->get();

        if ($sessions->isEmpty()) {
            return;
        }

        $statuses = $sessions->map(
            static fn (CleaningBookingSession $session): string => $session->status instanceof CleaningBookingSessionStatus
                ? $session->status->value
                : (string) $session->status,
        );

        if ($booking->contract_version === 'v3') {
            $projection = app(CleaningV3VisitStatusProjector::class)->project($statuses->values()->all());
            $status = CleaningBookingStatus::from($projection['status']);
        } elseif ($statuses->every(static fn (string $status): bool => in_array($status, CleaningBookingSessionStatus::terminalValues(), true))) {
            $status = $statuses->contains(CleaningBookingSessionStatus::Completed->value)
                ? CleaningBookingStatus::Completed
                : CleaningBookingStatus::Cancelled;
        } elseif ($statuses->contains(CleaningBookingSessionStatus::UnderDispute->value)) {
            $status = CleaningBookingStatus::UnderDispute;
        } elseif ($statuses->contains(CleaningBookingSessionStatus::TimeExtensionRequested->value)) {
            $status = CleaningBookingStatus::TimeExtensionRequested;
        } elseif ($statuses->contains(CleaningBookingSessionStatus::AwaitingCustomerCompletion->value)) {
            $status = CleaningBookingStatus::AwaitingCustomerCompletion;
        } elseif ($statuses->contains(CleaningBookingSessionStatus::InProgress->value)
            || ((string) ($booking->contract_version ?? '') === 'v3'
                && $statuses->contains(CleaningBookingSessionStatus::Paused->value))) {
            // A paused V3 work clock is still an active commercial visit.
            $status = CleaningBookingStatus::InProgress;
        } elseif ($statuses->contains(CleaningBookingSessionStatus::AwaitingStartVerification->value)) {
            $status = CleaningBookingStatus::AwaitingStartVerification;
        } elseif ($statuses->contains(CleaningBookingSessionStatus::AwaitingWorkerStartConfirmation->value)) {
            $status = CleaningBookingStatus::AwaitingWorkerStartConfirmation;
        } elseif ($statuses->contains(CleaningBookingSessionStatus::WorkerAssigned->value)) {
            $status = CleaningBookingStatus::WorkerAssigned;
        } else {
            $status = CleaningBookingStatus::Pending;
        }

        $lockedBooking = CleaningBooking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
        $updates = ['status' => $status];
        if ($lockedBooking->contract_version === 'v3' && $status === CleaningBookingStatus::InProgress
            && $lockedBooking->materialKit()->where('status', 'received')->whereNotNull('received_at')->exists()) {
            app(CleaningMaterialInventoryService::class)->consumeForBooking($lockedBooking);
        }
        if ($status === CleaningBookingStatus::Completed && $lockedBooking->work_finished_at === null) {
            $updates['work_finished_at'] = now();
        }
        // The observer preserves the status log and administrative notification;
        // its commission handler explicitly excludes all V3 bookings.
        $lockedBooking->forceFill($updates)->save();
    }

    /** @return array{code:string,hash:string} */
    private function uniqueSecurityCode(CleaningBookingSession $session): array
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = mb_str_pad((string) random_int(0, 9999), self::SECURITY_CODE_LENGTH, '0', STR_PAD_LEFT);
            $hash = $this->securityCodeHash($code);

            $siblingSessionIds = CleaningBookingSession::query()
                ->where('cleaning_booking_id', $session->cleaning_booking_id)
                ->where('status', '!=', CleaningBookingSessionStatus::Superseded->value)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $exists = DB::table('booking_security_codes')
                ->whereIn('booking_id', $siblingSessionIds)
                ->where('booking_type', $session->getMorphClass())
                ->where('code_hash', $hash)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->exists();

            if (! $exists) {
                return ['code' => $code, 'hash' => $hash];
            }
        }

        throw new InvalidArgumentException('Unable to generate a unique session security code. Please try again.');
    }

    private function incrementActiveSecurityCodeAttempts(CleaningBookingSession $session): void
    {
        DB::table('booking_security_codes')
            ->where('booking_id', $session->id)
            ->where('booking_type', $session->getMorphClass())
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', self::MAX_SECURITY_CODE_ATTEMPTS)
            ->update([
                'attempts' => DB::raw('attempts + 1'),
                'last_attempt_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function securityCodeHash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function freshSession(CleaningBookingSession $session): CleaningBookingSession
    {
        return $session->fresh(['workerAssignments.worker.user']);
    }

    private function nullableTrimmed(?string $value): ?string
    {
        $trimmed = mb_trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
