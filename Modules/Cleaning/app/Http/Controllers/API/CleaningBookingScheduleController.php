<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Controllers\API;

use App\Models\Worker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningBookingCustomerScheduleService;
use Modules\Cleaning\Services\CleaningBookingReviewService;
use Modules\Cleaning\Services\CleaningBookingWorkerScheduleService;
use Modules\Cleaning\Services\CleaningBookingWorkerSessionVisibilityService;
use Modules\User\Services\EventAssistanceReviewService;
use Modules\User\Services\UserCleaningOrderEstimationService;

final class CleaningBookingScheduleController
{
    public function __construct(
        private readonly CleaningBookingCustomerScheduleService $customerSchedules,
        private readonly CleaningBookingWorkerScheduleService $workerSchedules,
        private readonly CleaningBookingWorkerSessionVisibilityService $workerVisibility,
        private readonly EventAssistanceReviewService $eventReviewService,
    ) {}

    public function __invoke(Request $request, CleaningBooking $cleaning_booking): JsonResponse
    {
        $user = $request->user();
        $worker = $user?->worker;
        $isCustomer = $user !== null && (int) $cleaning_booking->customer_id === (int) $user->id;
        $viewerWorker = ! $isCustomer && $worker instanceof Worker ? $worker : null;

        if (! $isCustomer && ! $viewerWorker instanceof Worker) {
            abort(403, 'User must have an associated worker.');
        }

        if ($viewerWorker instanceof Worker && ! $this->workerVisibility->canViewBooking($cleaning_booking, $viewerWorker)) {
            abort(403, 'Worker cannot view this booking schedule.');
        }

        $bookingId = (int) $cleaning_booking->id;
        $bookingNumber = (string) $cleaning_booking->booking_number;
        $isEvent = (string) $cleaning_booking->property_type === UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE;
        $hasReview = $isCustomer && $isEvent
            ? $this->eventReviewService->hasReview($cleaning_booking)
            : false;
        $canReview = $isCustomer
            && $isEvent
            && $cleaning_booking->status === CleaningBookingStatus::Completed
            && ! $hasReview;
        $schedule = $viewerWorker instanceof Worker
            ? $this->workerSchedules->present($cleaning_booking, $viewerWorker)
            : $this->customerSchedules->present($cleaning_booking);

        $daily = $cleaning_booking->contract_version === 'v3'
            ? app(\Modules\Cleaning\Services\CleaningV3DailyBookingProjection::class)->present($cleaning_booking, $user, $schedule) : null;
        $requirements = [];
        if ($daily !== null && $isCustomer
            && in_array('cancel_booking', $daily['allowedActions'], true)
            && app(CleaningV3RevisionDraftController::class)->available((int) $user->id, $bookingId)) {
            $daily['allowedActions'][] = 'revise_booking';
        }
        if ($daily !== null && $viewerWorker instanceof Worker) {
            $execution = app(\Modules\Cleaning\Services\CleaningV3DailyBookingProjection::class)->execution($cleaning_booking);
            $requirements = $execution !== null && (int) $execution->id === $daily['executionId']
                ? app(\Modules\Cleaning\Services\CleaningV3WorkRequirements::class)->forWorker($cleaning_booking, $execution, $viewerWorker)
                : ['requirementsAvailable' => false, 'requirements' => null];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $bookingId,
                'bookingId' => $bookingId,
                'booking_id' => $bookingId,
                'bookingNumber' => $bookingNumber,
                'booking_number' => $bookingNumber,
                'contractVersion' => (string) ($cleaning_booking->contract_version ?? '') === 'v3' ? 3 : 2,
                'status' => $cleaning_booking->status?->value ?? (string) $cleaning_booking->status,
                'hasReview' => $hasReview,
                'canReview' => $canReview,
                ...app(CleaningBookingReviewService::class)->forActor($cleaning_booking, $user),
                'schedule' => $schedule,
                ...($daily !== null ? ['dailyBooking' => $daily] : []),
                ...$requirements,
                ...($isCustomer && $cleaning_booking->contract_version === 'v3' ? [
                    'v3AdmissionStatus' => $cleaning_booking->status === CleaningBookingStatus::Cancelled
                        ? 'cancelled'
                        : (app(\Modules\Cleaning\Services\CleaningV3OperationalAdmissionPolicy::class)->approved($cleaning_booking)
                            ? 'approved' : 'pending_operational_review'),
                    'v3CashSettlements' => app(\Modules\Cleaning\Services\CleaningV3CashSettlementService::class)
                        ->customerSummary($bookingId, (int) $user->id),
                ] : []),
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
