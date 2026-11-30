<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use App\Models\CleaningDepositTransaction;
use App\Support\Broadcast\BroadcastAfterResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Enums\CleaningTimeWarningResponse;
use Modules\Cleaning\Events\CleaningBookingTrackingUpdated;
use Modules\Cleaning\Events\CompletionDecisionMade;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Modules\Cleaning\Models\CleaningTimeWarning;

final class CleaningBookingWorkerCompletionService
{
    public function __construct(
        private readonly CleaningExtendedTimePricingService $extendedTimePricing,
        private readonly CleaningLifecycleNotificationService $lifecycleNotifications,
        private readonly DepositService $depositService,
    ) {}

    public function confirm(CleaningBooking $booking, ?int $workerId = null, ?int $assignmentId = null): CleaningBooking
    {
        abort_if(app(CleaningGroupCustodyPolicy::class)->usesSupervisorCustody($booking), 403, 'استخدم تسليم طلب فريق المشرف.');
        $fromStatus = (string) $booking->status->value;
        $decisionWorkerId = null;
        $decisionAssignmentId = null;

        $updated = DB::transaction(function () use ($booking, $workerId, $assignmentId, &$decisionWorkerId, &$decisionAssignmentId): CleaningBooking {
            $lockedBooking = $this->lockBooking($booking);
            $this->assertLegacyCompletionAllowed($lockedBooking);
            $assignment = $this->resolvePendingCompletionAssignment($lockedBooking, $workerId, $assignmentId, true);

            if (! $assignment instanceof CleaningBookingWorkerAssignment) {
                if ($lockedBooking->status !== CleaningBookingStatus::AwaitingCustomerCompletion) {
                    throw ValidationException::withMessages([
                        'status' => ['Order is not waiting for completion confirmation.'],
                    ]);
                }

                $lockedBooking->forceFill([
                    'status' => CleaningBookingStatus::Completed,
                    'customer_confirmed_at' => now(),
                ])->save();

                $completed = $this->freshBooking($lockedBooking);
                $this->recordAdminFees($completed);

                return $completed;
            }

            $decisionWorkerId = (int) $assignment->worker_id;
            $decisionAssignmentId = (int) $assignment->id;
            $assignment->forceFill([
                'status' => CleaningBookingWorkerAssignmentStatus::Completed,
            ])->save();

            $status = $this->resolveBookingStatus($lockedBooking);
            $updates = [
                'status' => $status,
                'customer_confirmed_at' => now(),
            ];

            if ($status === CleaningBookingStatus::Completed) {
                $updates['work_finished_at'] = $this->latestAssignmentFinishAt($lockedBooking) ?? now();
            } else {
                $updates['work_finished_at'] = null;
            }

            $lockedBooking->forceFill($updates)->save();

            $updated = $this->freshBooking($lockedBooking);
            if ($updated->status === CleaningBookingStatus::Completed) {
                // Keep the completed status and mandatory fee in one transaction.
                $this->recordAdminFees($updated);
            }

            return $updated;
        });

        $this->dispatchTrackingUpdate($updated, $decisionWorkerId, $decisionAssignmentId);
        BroadcastAfterResponse::send(new CompletionDecisionMade(
            $updated->id,
            $decisionWorkerId ?? $updated->worker_id,
            'approved',
            null,
            now()->toIso8601String(),
            $updated->status?->value,
            null,
        ));
        $this->notifyWorkerDecision(
            booking: $updated,
            workerId: $decisionWorkerId,
            assignmentId: $decisionAssignmentId,
            canonicalType: 'cleaning.booking.completion_approved',
            action: 'completion_approved',
            actorRole: 'customer',
            fromStatus: $fromStatus,
            occurredAt: $updated->customer_confirmed_at?->toIso8601String() ?? $updated->updated_at?->toIso8601String(),
        );

        return $updated;
    }

    public function reject(CleaningBooking $booking, ?string $message = null, ?int $workerId = null, ?int $assignmentId = null): CleaningBooking
    {
        abort_if(app(CleaningGroupCustodyPolicy::class)->usesSupervisorCustody($booking), 403, 'استخدم اعتراض طلب فريق المشرف.');
        $fromStatus = (string) $booking->status->value;
        $decisionWorkerId = null;
        $decisionAssignmentId = null;

        $updated = DB::transaction(function () use ($booking, $message, $workerId, $assignmentId, &$decisionWorkerId, &$decisionAssignmentId): CleaningBooking {
            $lockedBooking = $this->lockBooking($booking);
            $this->assertLegacyCompletionAllowed($lockedBooking);
            $assignment = $this->resolvePendingCompletionAssignment($lockedBooking, $workerId, $assignmentId, true);

            if (! $assignment instanceof CleaningBookingWorkerAssignment) {
                if ($lockedBooking->status !== CleaningBookingStatus::AwaitingCustomerCompletion) {
                    throw ValidationException::withMessages([
                        'status' => ['Order is not waiting for completion confirmation.'],
                    ]);
                }

                $lockedBooking->forceFill([
                    'status' => CleaningBookingStatus::InProgress,
                    'work_finished_at' => null,
                    'customer_completion_rejection_message' => $message,
                    'completion_rejected_at' => now(),
                ])->save();

                return $this->freshBooking($lockedBooking);
            }

            $decisionWorkerId = (int) $assignment->worker_id;
            $decisionAssignmentId = (int) $assignment->id;
            $assignment->forceFill([
                'status' => CleaningBookingWorkerAssignmentStatus::InProgress,
                'work_finished_at' => null,
                'worker_completion_message' => null,
                'worker_finished_cleaning_services' => null,
                'worker_finished_property_rooms' => null,
            ])->save();

            $lockedBooking->forceFill([
                'status' => $this->resolveBookingStatus($lockedBooking),
                'work_finished_at' => null,
                'customer_completion_rejection_message' => $message,
                'completion_rejected_at' => now(),
            ])->save();

            return $this->freshBooking($lockedBooking);
        });

        $this->dispatchTrackingUpdate($updated, $decisionWorkerId, $decisionAssignmentId);
        BroadcastAfterResponse::send(new CompletionDecisionMade(
            $updated->id,
            $decisionWorkerId ?? $updated->worker_id,
            'rejected',
            $message,
            now()->toIso8601String(),
            $updated->status?->value,
            null,
        ));
        $this->notifyWorkerDecision(
            booking: $updated,
            workerId: $decisionWorkerId,
            assignmentId: $decisionAssignmentId,
            canonicalType: 'cleaning.booking.completion_rejected',
            action: 'completion_rejected',
            actorRole: 'customer',
            fromStatus: $fromStatus,
            occurredAt: $updated->updated_at?->toIso8601String(),
        );

        return $updated;
    }

    /**
     * @return array{booking:CleaningBooking,extensionPricing:array<string,mixed>,warning:CleaningTimeWarning}
     */
    public function requestExtension(CleaningBooking $booking, int $additionalMinutes, ?string $customerMessage = null, ?int $workerId = null, ?int $assignmentId = null): array
    {
        $fromStatus = (string) $booking->status->value;
        $decisionWorkerId = null;
        $decisionAssignmentId = null;

        $result = DB::transaction(function () use ($booking, $additionalMinutes, $customerMessage, $workerId, $assignmentId, &$fromStatus, &$decisionWorkerId, &$decisionAssignmentId): array {
            $lockedBooking = $this->lockBooking($booking);
            $this->assertLegacyCompletionAllowed($lockedBooking);
            \App\Services\Payments\OperationalCustomerPayment::assertLegacyCleaningMutationAllowed($lockedBooking);
            $fromStatus = (string) $lockedBooking->status->value;
            $assignment = $this->resolvePendingCompletionAssignment($lockedBooking, $workerId, $assignmentId, true);

            if (! $assignment instanceof CleaningBookingWorkerAssignment) {
                if ($lockedBooking->status !== CleaningBookingStatus::AwaitingCustomerCompletion) {
                    throw ValidationException::withMessages([
                        'status' => ['Order is not waiting for completion confirmation.'],
                    ]);
                }
            }

            // Derive the signed quote from the locked, current booking snapshot.
            // Quoting before this transaction could use an outdated margin or
            // subtotal and then persist that stale amount in a new warning.
            $extensionPricing = $this->extendedTimePricing->quoteForBooking($lockedBooking, $additionalMinutes);

            $decisionWorkerId = $assignment instanceof CleaningBookingWorkerAssignment ? (int) $assignment->worker_id : $lockedBooking->worker_id;
            $decisionAssignmentId = $assignment instanceof CleaningBookingWorkerAssignment ? (int) $assignment->id : null;

            $warning = CleaningTimeWarning::query()->create([
                'booking_id' => $lockedBooking->id,
                'booking_type' => $lockedBooking->getMorphClass(),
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

            if ($assignment instanceof CleaningBookingWorkerAssignment) {
                $assignment->forceFill([
                    'status' => CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested,
                ])->save();
            }

            $lockedBooking->forceFill([
                'status' => CleaningBookingStatus::TimeExtensionRequested,
            ])->save();

            return [
                'booking' => $this->freshBooking($lockedBooking),
                'warning' => $warning->fresh(['booking']),
                'extensionPricing' => $extensionPricing,
            ];
        });

        $updated = $result['booking'];
        $warning = $result['warning'];

        $this->dispatchTrackingUpdate($updated, $decisionWorkerId, $decisionAssignmentId);
        BroadcastAfterResponse::send(new CompletionDecisionMade(
            $updated->id,
            $decisionWorkerId ?? $updated->worker_id,
            'extension_requested',
            $customerMessage,
            now()->toIso8601String(),
            $updated->status?->value,
            $warning->id,
        ));
        $this->notifyWorkerDecision(
            booking: $updated,
            workerId: $decisionWorkerId,
            assignmentId: $decisionAssignmentId,
            canonicalType: 'cleaning.booking.time_extension_requested',
            action: 'time_extension_requested',
            actorRole: 'customer',
            fromStatus: $fromStatus,
            occurredAt: $updated->updated_at?->toIso8601String(),
            extraData: ['warningId' => $warning->id],
            templateContext: ['warningId' => $warning->id],
        );

        return [
            'booking' => $updated,
            'extensionPricing' => $result['extensionPricing'],
            'warning' => $warning,
        ];
    }

    public function resolveBookingStatus(CleaningBooking $booking): CleaningBookingStatus
    {
        $assignments = CleaningBookingWorkerAssignment::query()
            ->where('cleaning_booking_id', $booking->id)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->lockForUpdate()
            ->get();

        $requiredWorkers = max(1, (int) ($booking->number_of_workers ?? 1));

        if ($assignments->isEmpty()) {
            return $booking->status instanceof CleaningBookingStatus
                ? $booking->status
                : CleaningBookingStatus::tryFrom((string) $booking->status) ?? CleaningBookingStatus::Pending;
        }

        $hasExtension = $assignments->contains(fn (CleaningBookingWorkerAssignment $assignment): bool => $this->assignmentStatus($assignment) === CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested->value);
        if ($hasExtension) {
            return CleaningBookingStatus::TimeExtensionRequested;
        }

        $completed = $assignments->filter(fn (CleaningBookingWorkerAssignment $assignment): bool => $this->assignmentStatus($assignment) === CleaningBookingWorkerAssignmentStatus::Completed->value)->count();
        if ($completed >= $requiredWorkers) {
            return CleaningBookingStatus::Completed;
        }

        $awaitingCustomer = $assignments->filter(
            fn (CleaningBookingWorkerAssignment $assignment): bool => $this->assignmentStatus($assignment) === CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value,
        )->count();
        if ($completed + $awaitingCustomer >= $requiredWorkers) {
            return CleaningBookingStatus::AwaitingCustomerCompletion;
        }

        $inProgress = $assignments->contains(fn (CleaningBookingWorkerAssignment $assignment): bool => $this->assignmentStatus($assignment) === CleaningBookingWorkerAssignmentStatus::InProgress->value && $assignment->work_started_at !== null);
        if ($inProgress) {
            return CleaningBookingStatus::InProgress;
        }

        // A team remains operational while at least one worker has finished and
        // another accepted assignment is still pending completion.
        if ($awaitingCustomer > 0) {
            return CleaningBookingStatus::InProgress;
        }

        $startApproved = $assignments->contains(fn (CleaningBookingWorkerAssignment $assignment): bool => $this->assignmentStatus($assignment) === CleaningBookingWorkerAssignmentStatus::StartApproved->value || $assignment->start_approved_at !== null);
        if ($startApproved) {
            return CleaningBookingStatus::AwaitingWorkerStartConfirmation;
        }

        $awaitingStartVerification = $assignments->contains(fn (CleaningBookingWorkerAssignment $assignment): bool => $this->assignmentStatus($assignment) === CleaningBookingWorkerAssignmentStatus::AwaitingStartVerification->value);
        if ($awaitingStartVerification) {
            return CleaningBookingStatus::AwaitingStartVerification;
        }

        return CleaningBookingStatus::WorkerAssigned;
    }

    /**
     * Enforce legacy booking fee settlement while the caller still owns the
     * booking transaction. Other completion entrypoints must not treat the
     * observer's catch-and-report debit as mandatory fee confirmation.
     */
    public function enforceAdminFeesInCompletionTransaction(CleaningBooking $booking): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Automatic completion fees require an active booking transaction.');
        }

        $this->recordAdminFees($booking);
    }

    private function resolvePendingCompletionAssignment(CleaningBooking $booking, ?int $workerId = null, ?int $assignmentId = null, bool $lock = false): ?CleaningBookingWorkerAssignment
    {
        $query = CleaningBookingWorkerAssignment::query()
            ->where('cleaning_booking_id', $booking->id)
            ->where('status', CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value);

        if ($assignmentId !== null) {
            $query->whereKey($assignmentId);
        }

        if ($workerId !== null) {
            $query->where('worker_id', $workerId);
        }

        $query->orderBy('work_finished_at')->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $assignment = $query->first();

        if (! $assignment instanceof CleaningBookingWorkerAssignment && ($workerId !== null || $assignmentId !== null)) {
            throw ValidationException::withMessages([
                'status' => ['Selected worker completion request is not waiting for customer confirmation.'],
            ]);
        }

        return $assignment;
    }

    private function latestAssignmentFinishAt(CleaningBooking $booking): mixed
    {
        return CleaningBookingWorkerAssignment::query()
            ->where('cleaning_booking_id', $booking->id)
            ->whereNotNull('work_finished_at')
            ->orderByDesc('work_finished_at')
            ->value('work_finished_at');
    }

    private function recordAdminFees(CleaningBooking $booking): void
    {
        if (is_array(data_get($booking->property_details, '_time_period_v2'))
            && ((int) $booking->number_of_workers > 1
                || (float) data_get($booking->property_details, '_supervisor_pricing.compensationAmount', 0) > 0)) {
            $this->settleIndependentBooking($booking);
            return;
        }

        // Sessions own their own commission identities; never charge the
        // booking-level reference in addition to session fees.
        if ($booking->sessions()->exists()) {
            return;
        }

        $booking->loadMissing(['workerAssignments.worker']);

        $hasAcceptedAssignments = false;
        foreach ($booking->workerAssignments as $assignment) {
            $status = $this->assignmentStatus($assignment);

            if (! in_array($status, CleaningBookingWorkerAssignmentStatus::acceptedValues(), true)) {
                continue;
            }

            $hasAcceptedAssignments = true;
            $worker = $assignment->worker;
            $adminFee = (float) $assignment->admin_margin_amount;

            if ($adminFee > 0 && ! $worker instanceof Worker) {
                throw ValidationException::withMessages([
                    'worker' => ['Cannot finalize a commission-bearing assignment without a worker.'],
                ]);
            }
            if ($worker instanceof Worker && $adminFee > 0) {
                $this->depositService->recordAdminFeeDebit($worker, $booking, $adminFee);
            }
        }
        if (! $hasAcceptedAssignments) {
            $worker = $booking->worker;
            $adminFee = (float) ($booking->admin_margin_amount ?? 0);
            if ($adminFee > 0 && ! $worker instanceof Worker) {
                throw ValidationException::withMessages([
                    'worker' => ['Cannot finalize a commission-bearing booking without a worker.'],
                ]);
            }
            if ($worker instanceof Worker && $adminFee > 0) {
                $this->depositService->recordAdminFeeDebit($worker, $booking, $adminFee);
            }
        }
    }

    private function settleIndependentBooking(CleaningBooking $booking): void
    {
        $assignments = CleaningBookingWorkerAssignment::query()
            ->where('cleaning_booking_id', $booking->id)->lockForUpdate()->orderBy('id')->get();
        $confirmed = DB::table('cleaning_worker_attendance_proofs')
            ->where('cleaning_booking_id', $booking->id)->whereNotNull('confirmed_at')
            ->whereNotNull('confirmed_by_user_id')->lockForUpdate()->pluck('worker_assignment_id')->map(fn ($id): int => (int) $id)->all();
        $participants = $assignments->filter(fn (CleaningBookingWorkerAssignment $assignment): bool =>
            in_array((int) $assignment->id, $confirmed, true)
            && $assignment->status === CleaningBookingWorkerAssignmentStatus::Completed
            && $assignment->work_started_at !== null && $assignment->work_finished_at !== null
        )->values();
        if ($participants->isEmpty() || count($confirmed) !== $participants->count()) {
            throw ValidationException::withMessages(['settlement' => ['All certified attendees must finish work before settlement.']]);
        }

        // A prior settlement is immutable. Both unique ledger identities and the
        // locked booking protect repeated close requests from changing shares.
        $details = (array) $booking->property_details;
        if (isset($details['_actual_worker_settlement'])) {
            return;
        }

        $supervisorFee = round(max(0, (float) data_get($details, '_supervisor_pricing.fee', 0)), 2);
        $supervisorPay = round(max(0, (float) data_get($details, '_supervisor_pricing.compensationAmount', 0)), 2);
        $platformMaterials = round(max(0, (float) data_get($details, '_time_period_v2.pricing.materialsTotal', 0)), 2);
        $customerCents = (int) round((float) $booking->total_price * 100);
        $serviceCents = (int) round(max(0, (float) $booking->base_price + (float) $booking->addons_total - $supervisorFee - $platformMaterials) * 100);
        $travelCents = (int) round(max(0, (float) $booking->travel_fee) * 100);
        $marginCents = (int) round(max(0, (float) $booking->admin_margin_amount) * 100);
        $supervisorPayCents = (int) round($supervisorPay * 100);
        if ($customerCents < $serviceCents + $travelCents + $supervisorPayCents
            || $supervisorPayCents > (int) round($supervisorFee * 100)
            || $marginCents > $serviceCents) {
            throw ValidationException::withMessages(['settlement' => ['Customer quote does not fund worker, commission and supervisor liabilities.']]);
        }
        foreach ($assignments as $assignment) {
            $reference = CleaningDepositTransaction::AUTOMATIC_ADMIN_DEBT_REFERENCE_PREFIX
                .hash('sha256', $assignment->worker_id.':'.$booking->id);
            if (CleaningDepositTransaction::query()->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['settlement' => ['Existing commission debit requires reconciliation before final participant allocation.']]);
            }
        }

        $supervisorId = app(CleaningSupervisorAssignmentService::class)->activeSupervisorId($booking);
        if ($supervisorPayCents > 0 && $supervisorId === null) {
            throw ValidationException::withMessages(['settlement' => ['An assigned supervisor is required to accrue compensation.']]);
        }
        $count = $participants->count();
        foreach ($participants as $index => $assignment) {
            $last = $index === $count - 1;
            $service = $last ? $serviceCents : intdiv($serviceCents, $count - $index);
            $margin = $last ? $marginCents : intdiv($marginCents, $count - $index);
            $travel = $last ? $travelCents : intdiv($travelCents, $count - $index);
            $serviceCents -= $service;
            $marginCents -= $margin;
            $travelCents -= $travel;
            if (! $assignment->worker instanceof Worker) {
                $assignment->load('worker');
            }
            if (! $assignment->worker instanceof Worker) {
                throw ValidationException::withMessages(['settlement' => ['Certified worker is missing.']]);
            }
            $assignment->forceFill([
                'service_share_amount' => $service / 100,
                'admin_margin_amount' => $margin / 100,
                'travel_fee' => $travel / 100,
                'worker_amount' => ($service + $travel) / 100,
            ])->save();
            if ($margin > 0) {
                $this->depositService->recordAdminFeeDebit($assignment->worker, $booking, $margin / 100);
            }
        }
        foreach ($assignments as $assignment) {
            if (! $participants->contains('id', $assignment->id)) {
                $assignment->forceFill(['service_share_amount' => 0, 'admin_margin_amount' => 0, 'travel_fee' => 0, 'worker_amount' => 0])->save();
            }
        }
        if ($supervisorPayCents > 0) {
            DB::table('cleaning_supervisor_compensation_payables')->insert([
                'cleaning_booking_id' => $booking->id, 'supervisor_user_id' => $supervisorId,
                'amount' => $supervisorPay, 'currency' => (string) config('app.currency', 'SYP'),
                'status' => 'accrued', 'accrued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $details['_actual_worker_settlement'] = ['participantAssignmentIds' => $participants->pluck('id')->all(), 'settledAt' => now()->toIso8601String()];
        $booking->forceFill(['property_details' => $details])->save();
    }

    private function notifyWorkerDecision(
        CleaningBooking $booking,
        ?int $workerId,
        ?int $assignmentId,
        string $canonicalType,
        string $action,
        string $actorRole,
        ?string $fromStatus = null,
        ?string $occurredAt = null,
        array $extraData = [],
        array $templateContext = [],
    ): void {
        if ($workerId !== null) {
            $this->lifecycleNotifications->notifyWorkerById(
                booking: $booking,
                workerId: $workerId,
                canonicalType: $canonicalType,
                action: $action,
                actorRole: $actorRole,
                fromStatus: $fromStatus,
                occurredAt: $occurredAt,
                extraData: array_merge(['assignmentId' => $assignmentId], $extraData),
                templateContext: array_merge(['assignmentId' => $assignmentId], $templateContext),
            );

            return;
        }

        $this->lifecycleNotifications->notifyWorker(
            booking: $booking,
            canonicalType: $canonicalType,
            action: $action,
            actorRole: $actorRole,
            fromStatus: $fromStatus,
            occurredAt: $occurredAt,
            extraData: $extraData,
            templateContext: $templateContext,
        );
    }

    private function lockBooking(CleaningBooking $booking): CleaningBooking
    {
        return CleaningBooking::query()->lockForUpdate()->findOrFail($booking->id);
    }

    private function assertLegacyCompletionAllowed(CleaningBooking $booking): void
    {
        if ($booking->status === CleaningBookingStatus::PartiallyCompleted) {
            throw ValidationException::withMessages([
                'status' => ['Partially completed bookings cannot use legacy completion decisions.'],
            ]);
        }
    }

    private function freshBooking(CleaningBooking $booking): CleaningBooking
    {
        return $booking->fresh([
            'customer',
            'worker.user',
            'preferredWorker.user',
            'rooms',
            'workerAssignments.worker.user',
            'addons',
            'billingPolicy',
            'timeWarnings',
            'disputes',
        ]);
    }

    private function assignmentStatus(CleaningBookingWorkerAssignment $assignment): string
    {
        return $assignment->status instanceof CleaningBookingWorkerAssignmentStatus
            ? $assignment->status->value
            : (string) $assignment->status;
    }

    private function dispatchTrackingUpdate(CleaningBooking $booking, ?int $workerId = null, ?int $assignmentId = null): void
    {
        $status = $booking->status instanceof CleaningBookingStatus ? $booking->status->value : (string) $booking->status;

        BroadcastAfterResponse::send(new CleaningBookingTrackingUpdated($booking->id, [
            'cleaningBookingId' => $booking->id,
            'status' => $status,
            'statusLabel' => $booking->status instanceof CleaningBookingStatus ? $booking->status->label() : null,
            'workerId' => $workerId ?? $booking->worker_id,
            'assignmentId' => $assignmentId,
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
            'timerStoppedAt' => $booking->work_finished_at?->toIso8601String(),
            'isTimerRunning' => $status === CleaningBookingStatus::InProgress->value,
            'workerCompletionMessage' => $booking->worker_completion_message,
            'customerCompletionRejectionMessage' => $booking->customer_completion_rejection_message,
            'completionRejectedAt' => $booking->completion_rejected_at?->toIso8601String(),
            'customerConfirmedAt' => $booking->customer_confirmed_at?->toIso8601String(),
            'cancelledAt' => $booking->cancelled_at?->toIso8601String(),
            'updatedAt' => now()->toIso8601String(),
        ]));
    }
}
