<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Resources;

use App\Models\CleaningFinancialSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingRoom;
use Modules\Cleaning\Models\CleaningBookingSession;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\Cleaning\Models\CleaningBookingWorkerAssignment;
use Modules\Cleaning\Services\CleaningBookingTeamPresentation;
use Modules\Cleaning\Services\CleaningExtendedTimePricingService;
use Modules\Cleaning\Services\CleaningOrderUrgencyService;
use Modules\Cleaning\Services\WorkerOrderSolvencyService;
use Modules\User\Services\UserCleaningOrderEstimationService;
use Throwable;

/** @mixin CleaningBooking */
final class CleaningBookingResource extends JsonResource
{
    private const ARABIC_LABELS = [
        'regular' => 'تنظيف عادي',
        'deep' => 'تنظيف عميق',
        'small' => 'صغيرة',
        'medium' => 'متوسطة',
        'large' => 'كبيرة',
        'none' => 'لا يوجد',
        'bedroom' => 'غرفة نوم',
        'bed_room' => 'غرفة نوم',
        'bathroom' => 'حمام',
        'bath_room' => 'حمام',
        'toilet' => 'حمام صغير',
        'kitchen' => 'مطبخ',
        'living_room' => 'غرفة معيشة',
        'balcony' => 'شرفة',
        'hall' => 'صالة',
        'corridor' => 'ممر',
        'shed' => 'سقيفة',
        'apartment' => 'شقة',
        'flat' => 'شقة',
        'villa' => 'فيلا',
        'house' => 'منزل',
        'home' => 'منزل',
        'office' => 'مكتب',
        'studio' => 'استوديو',
        'outdoor' => 'خارجي',
        'event_assistance' => 'مساعدة مناسبة',
        'hourly_worker' => 'عامل بالساعة',
        'partially_completed' => 'اكتمل جزئياً',
        'family_dinner' => 'عشاء عائلي',
        'birthday' => 'عيد ميلاد',
        'large_gathering' => 'تجمع كبير',
        'funeral' => 'عزاء',
        'other' => 'أخرى',
    ];

    public function toArray(Request $request): array
    {
        $details = is_array($this->property_details) ? $this->property_details : [];
        $globalOrderStatus = $this->effectiveGlobalOrderStatus();
        $myAssignmentModel = $this->currentWorkerAssignment($request);
        $hasCurrentWorkerSessionAcceptance = $myAssignmentModel === null
            && (string) $globalOrderStatus === CleaningBookingStatus::Pending->value
            && $this->hasCurrentWorkerActiveSessionAssignment($request);
        $currentUser = $request->user();
        $currentWorkerId = $currentUser?->worker?->id;
        $canViewCustomerContact = $currentUser !== null && (
            (int) $currentUser->id === (int) $this->customer_id
            || ($currentWorkerId !== null && (
                ($myAssignmentModel instanceof CleaningBookingWorkerAssignment
                    && in_array($myAssignmentModel->status, CleaningBookingWorkerAssignmentStatus::acceptedStatuses(), true))
                || $this->hasCurrentWorkerActiveSessionAssignment($request)
                || ((int) ($this->worker_id ?? 0) === (int) $currentWorkerId
                    && (int) $currentWorkerId > 0
                    && $globalOrderStatus !== CleaningBookingStatus::Pending->value)
            ))
        );

        // Reveal the assigned supervisor only to a worker accepted onto this booking.
        $supervisorContact = null;
        $hasAcceptedBookingAssignment = $myAssignmentModel instanceof CleaningBookingWorkerAssignment
            && in_array($myAssignmentModel->status, CleaningBookingWorkerAssignmentStatus::acceptedStatuses(), true);
        if ($currentWorkerId !== null && (int) $this->number_of_workers > 1 && $hasAcceptedBookingAssignment) {
            $supervisorUser = $this->supervisorAssignments()
                ->where('active_slot', 1)
                ->whereNull('released_at')
                ->with('supervisor')
                ->latest('id')
                ->first()?->supervisor;
            if ($supervisorUser !== null) {
                $supervisorContact = [
                    'id' => $supervisorUser->id,
                    'name' => $supervisorUser->name,
                    'phone' => $supervisorUser->phone,
                ];
            }
        }

        $workerOffer = $this->currentWorkerOffer($request, $myAssignmentModel);
        $workerFinancials = $this->workerFinancialsPayload($request, $workerOffer);
        $pendingCompletionAssignments = $this->pendingCustomerCompletionAssignments();
        $pendingCompletionAssignment = $pendingCompletionAssignments[0] ?? null;
        $completionRequests = $this->completionRequestsPayload($pendingCompletionAssignments);
        $myAssignment = $myAssignmentModel instanceof CleaningBookingWorkerAssignment
            ? $this->serializeWorkerAssignment($myAssignmentModel)
            : $workerOffer;
        // A persisted partial completion is a global booking state, not a
        // worker-specific assignment state. Never downgrade it on read.
        $orderStatus = (string) $globalOrderStatus === CleaningBookingStatus::PartiallyCompleted->value
            ? (string) $globalOrderStatus
            : $this->responseStatusForRequest($myAssignmentModel, (string) $globalOrderStatus);
        $workerOrderStatus = $this->workerOrderStatus(
            $myAssignmentModel,
            (string) $globalOrderStatus,
            $hasCurrentWorkerSessionAcceptance,
        );
        $team = $this->workerAcceptanceSummary();
        $workerLifecycleSummary = $this->workerLifecycleSummary();
        $address = $this->addressPayload($details);
        $workTimer = $this->workTimerPayload((string) $orderStatus, $myAssignmentModel);
        $finishedServices = $pendingCompletionAssignment instanceof CleaningBookingWorkerAssignment
            ? $this->finishedSnapshot($pendingCompletionAssignment->worker_finished_cleaning_services, 'service')
            : $this->finishedSnapshot($this->worker_finished_cleaning_services, 'service');
        $finishedRooms = $pendingCompletionAssignment instanceof CleaningBookingWorkerAssignment
            ? $this->finishedSnapshot($pendingCompletionAssignment->worker_finished_property_rooms, 'room')
            : $this->finishedSnapshot($this->worker_finished_property_rooms, 'room');
        $urgency = app(CleaningOrderUrgencyService::class);
        $baseTitle = match (true) {
            (string) ($this->booking_kind ?? 'standard') === 'open_time' || $this->property_type === 'hourly_worker' => 'طلب عامل بالساعة',
            $this->property_type === UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE => 'طلب مناسبة',
            default => 'طلب تنظيف',
        };
        $baseTitle .= ' #'.$this->booking_number;
        $isHotOrder = (bool) ($details['is_hot_order'] ?? false);
        $displayTitle = $isHotOrder ? $urgency->prependHotPrefix($baseTitle) : $baseTitle;
        $bookingHours = (float) ($this->total_hours ?? 0);
        $workerHours = is_array($workerOffer) ? ($workerOffer['totalHours'] ?? null) : null;
        $servicePrice = is_array($workerOffer)
            ? (float) ($workerOffer['serviceShareAmount'] ?? 0)
            : (float) ($this->base_price ?? 0);
        $addonsTotal = is_array($workerOffer) ? 0.0 : (float) $this->addons_total;
        $travelFee = is_array($workerOffer)
            ? (float) ($workerOffer['travelFee'] ?? 0)
            : (float) $this->travel_fee;
        $adminMargin = is_array($workerOffer)
            ? (float) ($workerOffer['adminMarginAmount'] ?? 0)
            : (float) ($this->admin_margin_amount ?? 0);
        $totalPrice = is_array($workerOffer)
            ? (float) ($workerOffer['totalPrice'] ?? 0)
            : (float) $this->total_price;
        $isPricingFinal = is_array($workerOffer)
            ? (bool) ($workerOffer['isPricingFinal'] ?? true)
            : (bool) $this->is_pricing_final;
        $requiresPreferredWorkerDecision = $this->requiresPreferredWorkerRejectionDecision();

        $payload = [
            'id' => $this->id,
            'customerPayment' => \App\Services\Payments\OperationalCustomerPayment::cleaning($this->resource),
            // Explicit contract identity is required by updated Flutter clients.
            // Never make a V3 visit appear as an ordinary legacy V1 request.
            'contractVersion' => (string) ($this->contract_version ?? '') === 'v3'
                ? 3
                : (($this->property_details['_time_period_v2'] ?? null) ? 2 : 1),
            ...($this->property_details['_time_period_v2'] ?? null ? [
                'rooms' => $this->property_details['_time_period_v2']['rooms'] ?? [],
                'appointments' => $this->property_details['_time_period_v2']['appointments'] ?? [],
            ] : []),
            // Additive v2 envelope fields let clients consume new snapshots
            // without losing compatibility with the legacy booking shape.
            'schemaVersion' => max(1, (int) ($this->capability_schema_version ?? 1)),
            'serverNow' => now()->toIso8601String(),
            'capabilities' => [
                'materialKits' => true,
                'specialServiceItems' => true,
                'dynamicEventTypes' => true,
                'openTimeExtensions' => true,
                'scheduleChangeApprovals' => true,
            ],
            'customerId' => $this->customer_id,
            'workerId' => $this->worker_id,
            'preferredWorkerId' => $this->preferred_worker_id,
            'assignmentMode' => $this->resolvedAssignmentMode(),
            'assignmentModeLabel' => $this->label($this->resolvedAssignmentMode()),
            'convertedFromPreferredWorker' => (bool) ($this->converted_from_preferred_worker ?? false),
            'converted_from_preferred_worker' => (bool) ($this->converted_from_preferred_worker ?? false),
            'convertedFromPreferredWorkerAt' => $this->converted_from_preferred_worker_at?->toIso8601String(),
            'converted_from_preferred_worker_at' => $this->converted_from_preferred_worker_at?->toIso8601String(),
            'requiresPreferredWorkerRejectionDecision' => $requiresPreferredWorkerDecision,
            'requires_preferred_worker_rejection_decision' => $requiresPreferredWorkerDecision,
            'preferredWorkerRejectionDecisionStatus' => $this->preferred_worker_rejection_decision_status,
            'preferred_worker_rejection_decision_status' => $this->preferred_worker_rejection_decision_status,
            'preferredWorkerRejectedAt' => $this->preferred_worker_rejected_at?->toIso8601String(),
            'preferred_worker_rejected_at' => $this->preferred_worker_rejected_at?->toIso8601String(),
            'preferredWorkerRejectionWorkerId' => $this->preferred_worker_rejection_worker_id,
            'preferred_worker_rejection_worker_id' => $this->preferred_worker_rejection_worker_id,
            'preferredWorkerRejectionDecidedAt' => $this->preferred_worker_rejection_decided_at?->toIso8601String(),
            'preferred_worker_rejection_decided_at' => $this->preferred_worker_rejection_decided_at?->toIso8601String(),
            'numberOfWorkers' => (int) ($this->number_of_workers ?? 1),
            'workerAcceptance' => $team,
            'workerLifecycleSummary' => $workerLifecycleSummary,
            'worker_lifecycle_summary' => $workerLifecycleSummary,
            'genderPreference' => $this->gender_preference?->value ?? $this->gender_preference,
            'cancellationPolicyId' => $this->cancellation_policy_id,
            'billingPolicyId' => $this->billing_policy_id,
            'bookingNumber' => $this->booking_number,
            'displayTitle' => $displayTitle,
            'display_title' => $displayTitle,
            'isHotOrder' => $isHotOrder,
            'is_hot_order' => $isHotOrder,
            'urgencyLabel' => $isHotOrder ? CleaningOrderUrgencyService::HOT_ORDER_LABEL : null,
            'urgency_label' => $isHotOrder ? CleaningOrderUrgencyService::HOT_ORDER_LABEL : null,
            'urgencyPrefix' => $isHotOrder ? CleaningOrderUrgencyService::HOT_ORDER_PREFIX : null,
            'urgency_prefix' => $isHotOrder ? CleaningOrderUrgencyService::HOT_ORDER_PREFIX : null,
            'status' => $orderStatus,
            'statusLabel' => $this->label($orderStatus),
            'globalStatus' => $globalOrderStatus,
            'global_status' => $globalOrderStatus,
            'order_status' => $globalOrderStatus,
            'order_status_label' => $this->label($globalOrderStatus),
            'worker_order_status' => $workerOrderStatus,
            'worker_order_status_label' => $this->label($workerOrderStatus),
            'type' => (string) ($this->booking_kind ?? 'standard') === 'open_time' || $this->property_type === 'hourly_worker'
                ? 'hourly_worker'
                : ($this->property_type === UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE ? 'events' : 'cleaning'),
            'bookingKind' => (string) ($this->booking_kind ?? 'standard'),
            'supervisorContact' => $supervisorContact,
            'required_workers_count' => $team['required'],
            'accepted_workers_count' => $team['accepted'],
            'pending_workers_count' => $team['remaining'],
            'start_approved_workers_count' => $team['startApproved'],
            'not_start_approved_workers_count' => $team['notStartApproved'],
            'propertyType' => $this->property_type,
            'propertyTypeLabel' => $this->label($this->property_type),
            'propertyDetails' => $this->propertyDetailsWithLabels($details),
            'property_details' => $this->propertyDetailsWithLabels($details),
            'cleaning_services' => $this->normalizedCleaningServices(),
            'services' => $this->servicesPayload(),
            'neighborhoodId' => $this->neighborhood_id,
            'neighborhoodName' => $this->neighborhood_name,
            'address' => $address,
            'addressLatitude' => $this->address_latitude !== null ? (float) $this->address_latitude : null,
            'addressLongitude' => $this->address_longitude !== null ? (float) $this->address_longitude : null,
            'locationName' => $address['fullAddress'] ?? Arr::get($details, 'location_name') ?? $this->property_type,
            'numberOfRooms' => Arr::get($details, 'bedrooms') ?? Arr::get($details, 'rooms'),
            'numberOfKitchens' => Arr::get($details, 'kitchens', 0),
            'numberOfBalconies' => Arr::get($details, 'balconies', 0),
            'numberOfSheds' => Arr::get($details, 'sheds', 0),
            'estimatedSqm' => $this->estimated_sqm,
            'estimatedHours' => $this->estimated_hours,
            'scheduledDate' => $this->scheduled_date?->format('Y-m-d'),
            'scheduledTime' => $this->scheduled_time,
            'totalHours' => $workerHours !== null ? (float) $workerHours : $bookingHours,
            'bookingTotalHours' => $bookingHours,
            'workerTotalHours' => $workerHours !== null ? (float) $workerHours : null,
            'basePrice' => $servicePrice,
            'servicePrice' => $servicePrice,
            'service_price' => $servicePrice,
            'serviceShareAmount' => is_array($workerOffer) ? (float) ($workerOffer['serviceShareAmount'] ?? 0) : null,
            'addonsTotal' => $addonsTotal,
            'extensionFeeTotal' => (float) ($this->extension_fee_total ?? 0),
            'extendedTimeRanges' => app(CleaningExtendedTimePricingService::class)->rangesForBooking($this->resource),
            'travelFee' => $travelFee,
            'deliveryFee' => $travelFee,
            'travelDistanceKm' => $this->travel_distance_km !== null ? (float) $this->travel_distance_km : null,
            'adminMargin' => $adminMargin,
            'workerAmount' => is_array($workerOffer) ? (float) ($workerOffer['workerAmount'] ?? 0) : null,
            'isPricingFinal' => $isPricingFinal,
            'cancellationFee' => (float) $this->cancellation_fee,
            // Forward-looking worker cancellation cost, not the fee already
            // charged to this booking. Never infer it from the client.
            'workerCancellationPenaltyAmount' => $currentWorkerId !== null
                ? CleaningFinancialSetting::currentCancellationFee()
                : null,
            'totalPrice' => $totalPrice,
            'bookingBasePrice' => (float) ($this->base_price ?? 0),
            'bookingAddonsTotal' => (float) $this->addons_total,
            'bookingTravelFee' => (float) $this->travel_fee,
            'bookingAdminMargin' => (float) ($this->admin_margin_amount ?? 0),
            'bookingTotalPrice' => (float) $this->total_price,
            'couponApplied' => (int) ($this->platform_coupon_id ?? 0) > 0 && (float) ($this->discount_amount ?? 0) > 0,
            'couponCode' => $this->platform_coupon_code,
            'discountAmount' => max(0.0, (float) ($this->discount_amount ?? 0)),
            'subtotalBeforeDiscount' => max(0.0, (float) ($this->subtotal_before_discount ?? 0)),
            'currency' => (string) config('app.currency', 'SYP'),
            'termsAccepted' => $this->terms_accepted,
            'workStartedAt' => $this->workerTimestamp($myAssignmentModel, 'work_started_at', $this->work_started_at, 'dateTime'),
            'workFinishedAt' => $this->workerTimestamp($myAssignmentModel, 'work_finished_at', $pendingCompletionAssignment?->work_finished_at ?? $this->work_finished_at, 'dateTime'),
            'workerCompletionMessage' => $myAssignmentModel?->worker_completion_message ?? $pendingCompletionAssignment?->worker_completion_message ?? $this->worker_completion_message,
            'workerFinishedCleaningServices' => $finishedServices,
            'worker_finished_cleaning_services' => $finishedServices,
            'workerFinishedPropertyRooms' => $finishedRooms,
            'worker_finished_property_rooms' => $finishedRooms,
            'customerCompletionRejectionMessage' => $this->customer_completion_rejection_message,
            'completionRejectedAt' => $this->completion_rejected_at?->toIso8601String(),
            'completionRequest' => $this->completionRequestPayload($finishedServices, $finishedRooms, $pendingCompletionAssignment),
            'completionRequests' => $completionRequests,
            'completion_requests' => $completionRequests,
            'startedTravelAt' => $this->workerTimestamp($myAssignmentModel, 'started_travel_at', $this->started_travel_at, 'dateTime'),
            'arrivedAt' => $this->workerTimestamp($myAssignmentModel, 'arrived_at', $this->arrived_at, 'dateTime'),
            'customerConfirmedAt' => $this->customer_confirmed_at?->toDateTimeString(),
            'cancelledAt' => $this->cancelled_at?->toDateTimeString(),
            'cancellationReason' => $this->cancellation_reason,
            'cancelledByRole' => $this->cancelled_by_role,
            'cancelled_by_role' => $this->cancelled_by_role,
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
                'email' => $canViewCustomerContact ? $this->customer->email : null,
                'phone' => $canViewCustomerContact ? $this->customer->phone : null,
            ]),
            'preferredWorker' => $this->whenLoaded('preferredWorker', fn () => $this->preferredWorker ? $this->serializeWorker($this->preferredWorker) : null),
            'worker' => $this->whenLoaded('worker', fn () => $this->worker ? $this->serializeWorker($this->worker) : null),
            'workerAssignments' => $this->whenLoaded('workerAssignments', fn () => $this->workerAssignments->map(fn (CleaningBookingWorkerAssignment $assignment): array => $this->serializeWorkerAssignment($assignment))->values()),
            'roomTasks' => $this->whenLoaded('rooms', fn () => $this->rooms->map(fn (CleaningBookingRoom $room): array => $this->serializeRoomTask($room))->values()),
            'workerOffer' => $workerOffer,
            'worker_offer' => $workerOffer,
            'workerFinancials' => $workerFinancials,
            'workerPresentationState' => $this->workerPresentationStatePayload($request, $myAssignmentModel, $workerOffer, $workerOrderStatus, (string) $globalOrderStatus),
            'myAssignment' => $myAssignment,
            'worker_assignment' => $myAssignment,
            'addons' => $this->whenLoaded('addons'),
            'specialServices' => $this->whenLoaded('specialServices', fn () => $this->specialServices->map(static fn ($service): array => [
                'id' => $service->id,
                'name' => $service->service_name,
                'quantity' => (float) $service->quantity,
                'pricingUnit' => $service->pricing_unit,
                'dirtinessLevel' => $service->dirtiness_level,
                'equipment' => $service->equipment_snapshot ?? [],
                'notes' => $service->notes,
                'executionStatus' => $service->execution_status,
                'assignedWorkerId' => $service->assigned_worker_id,
                'items' => $service->items->toArray(),
            ])->values()->all()),
            'materials' => $this->whenLoaded('materials', fn () => $this->materials->map(static fn ($material): array => [
                'id' => $material->id,
                'name' => $material->material?->name ?? $material->materialType?->name,
                'quantity' => (float) $material->quantity,
                'unit' => $material->unit?->name,
            ])->values()->all()),
            'billingPolicy' => $this->whenLoaded('billingPolicy'),
            // Keep the historical snake_case fields for older clients, while
            // exposing the same priced warning contract as the standalone
            // extension endpoint. Raw Eloquent warnings caused the worker
            // extension sheet to receive an amount but no validated breakdown.
            'timeWarnings' => $this->whenLoaded('timeWarnings', fn () => $this->timeWarnings
                ->map(fn ($warning): array => array_merge(
                    $warning->toArray(),
                    CleaningTimeWarningResource::make($warning)->resolve($request),
                ))->values()->all()),
            'disputes' => $this->whenLoaded('disputes'),
            'createdAt' => $this->created_at->toDateTimeString(),
            'updatedAt' => $this->updated_at->toDateTimeString(),
            'workTimer' => $workTimer,
            'expectedFinishAt' => $workTimer['expectedFinishAt'],
            'remainingWorkSeconds' => $workTimer['remainingWorkSeconds'],
            'overdueWorkSeconds' => $workTimer['overdueWorkSeconds'],
            'isWorkOverdue' => $workTimer['isWorkOverdue'],
            'shouldShowWorkTimer' => $workTimer['shouldShowWorkTimer'],
        ];

        // Worker API is an earnings/task view, not an invoice or other workers'
        // payroll report. Keep the worker's NET service entitlement and own
        // transport allowance only; finance internals stay in admin/customer
        // channels. Scope this to the worker API so customer responses keep
        // the backend-approved bill and administration stays auditable.
        if ($currentWorkerId !== null
            && $request->is('api/v1/cleaning-bookings*')
            && (int) $currentUser?->id !== (int) $this->customer_id) {
            $ownNet = max(0.0, (float) ($workerFinancials['workerAmount'] ?? $workerOffer['workerAmount'] ?? 0));
            $ownTravel = max(0.0, (float) ($workerFinancials['travelFee'] ?? $workerOffer['travelFee'] ?? 0));
            $ownNetService = round(max(0.0, $ownNet - $ownTravel), 2);

            $payload['basePrice'] = $ownNetService;
            $payload['servicePrice'] = $ownNetService;
            $payload['service_price'] = $ownNetService;
            $payload['serviceShareAmount'] = $ownNetService;
            $payload['totalPrice'] = $ownNet;
            $payload['workerAmount'] = $ownNet;
            $payload['addonsTotal'] = 0.0;
            $payload['travelFee'] = $ownTravel;
            $payload['deliveryFee'] = $ownTravel;
            $payload['workerAssignments'] = $myAssignmentModel instanceof CleaningBookingWorkerAssignment
                ? [$this->workerOwnedAssignmentPayload($myAssignmentModel)] : [];
            $payload['myAssignment'] = $myAssignmentModel instanceof CleaningBookingWorkerAssignment
                ? $this->workerOwnedAssignmentPayload($myAssignmentModel) : $myAssignment;
            $payload['worker_assignment'] = $payload['myAssignment'];
            // Pending candidates receive a preview rather than a persisted
            // assignment. Scrub that preview through the same privacy contract
            // as workerOffer, so platform margin is never exposed through an
            // alias of myAssignment/worker_assignment.
            foreach (['myAssignment', 'worker_assignment'] as $field) {
                if (is_array($payload[$field] ?? null)) {
                    $payload[$field]['serviceShareAmount'] = $ownNetService;
                    $payload[$field]['workerAmount'] = $ownNet;
                    unset(
                        $payload[$field]['adminMarginAmount'],
                        $payload[$field]['adminMarginPercentage'],
                        $payload[$field]['bookingAdminMarginAmount'],
                        $payload[$field]['bookingTotalPrice'],
                    );
                }
            }

            foreach (['adminMargin', 'bookingBasePrice', 'bookingAddonsTotal',
                'bookingTravelFee', 'bookingAdminMargin', 'bookingTotalPrice',
                'subtotalBeforeDiscount', 'discountAmount', 'couponCode',
                'couponApplied'] as $internalField) {
                unset($payload[$internalField]);
            }
            foreach (['propertyDetails', 'property_details'] as $field) {
                if (is_array($payload[$field] ?? null)) {
                    $payload[$field] = array_filter($payload[$field],
                        static fn ($key): bool => ! str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_KEY);
                }
            }
            if (is_array($payload['workerFinancials'] ?? null)) {
                $payload['workerFinancials']['serviceShareAmount'] = $ownNetService;
                foreach (['bookingBaseServiceAmount', 'bookingServicePriceIncludingAdmin',
                    'bookingAdminMarginAmount', 'adminMarginAmount', 'adminMarginPercentage',
                    'grossAmount'] as $internalField) {
                    unset($payload['workerFinancials'][$internalField]);
                }
            }
            foreach (['workerOffer', 'worker_offer'] as $field) {
                if (is_array($payload[$field] ?? null)) {
                    $payload[$field]['serviceShareAmount'] = $ownNetService;
                    $payload[$field]['workerAmount'] = $ownNet;
                    foreach (['adminMarginAmount', 'adminMarginPercentage', 'bookingBaseServiceAmount',
                        'bookingTotalPrice', 'bookingAdminMarginAmount'] as $internalField) {
                        unset($payload[$field][$internalField]);
                    }
                }
            }
            if (is_array($payload['appointments'] ?? null)) {
                foreach ($payload['appointments'] as &$appointment) {
                    unset($appointment['financial'], $appointment['pricing']);
                    foreach ($appointment['roomSchedules'] ?? [] as $index => $schedule) {
                        unset($schedule['basePrice'], $schedule['totalPrice'], $schedule['unitPrice']);
                        $appointment['roomSchedules'][$index] = $schedule;
                    }
                }
                unset($appointment);
            }
        }

        if ($currentWorkerId !== null && (int) $currentUser?->id !== (int) $this->customer_id) {
            $this->applyWorkerCustomerDataDisclosure($payload, $request);
        }

        return array_replace($payload, app(\Modules\Cleaning\Services\CleaningBookingReviewService::class)
            ->forActor($this->resource, $request->user()));
    }

    public function withResponse(Request $request, JsonResponse $response): void
    {
        if ($request->user()?->worker !== null
            && (int) $request->user()->id !== (int) $this->customer_id) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyWorkerCustomerDataDisclosure(array &$payload, Request $request): void
    {
        $worker = $request->user()?->worker;
        $mayViewDestination = $worker !== null
            && app(\Modules\Cleaning\Services\CleaningWorkerCustomerDataDisclosurePolicy::class)
                ->mayViewDestination($this->resource, $worker, $request);

        if (is_array($payload['customer'] ?? null)) {
            $payload['customer']['id'] = null;
            $payload['customer']['name'] = null;
            $payload['customer']['email'] = null;
            $payload['customer']['phone'] = null;
        }
        $payload['customerId'] = null;

        $area = app(\Modules\Cleaning\Services\CleaningWorkerCustomerDataDisclosurePolicy::class)
            ->neighborhoodLabel($this->resource);
        $payload['neighborhoodName'] = $area;
        $payload['locationName'] = $mayViewDestination
            ? ($payload['address']['fullAddress'] ?? $area)
            : $area;
        $payload['propertyDetails'] = $this->safeWorkerPropertyDetails($payload['propertyDetails'] ?? []);
        $payload['property_details'] = $this->safeWorkerPropertyDetails($payload['property_details'] ?? []);
        $payload['specialServices'] = $this->safeWorkerSpecialServices($payload['specialServices'] ?? []);
        // V2 snapshots may contain nested user-supplied address/contact fields.
        // Only structural room and appointment data belongs in a worker response.
        foreach (['rooms', 'appointments'] as $field) {
            if (is_array($payload[$field] ?? null)) {
                $payload[$field] = $this->safeWorkerPlanningSnapshot($payload[$field]);
            }
        }

        if ($mayViewDestination) {
            $address = is_array($payload['address'] ?? null) ? $payload['address'] : [];
            $payload['address'] = [
                'fullAddress' => $address['fullAddress'] ?? null,
                'full_address' => $address['full_address'] ?? null,
                'locationName' => $address['locationName'] ?? null,
                'location_name' => $address['location_name'] ?? null,
                'neighborhoodId' => $this->neighborhood_id,
                'neighborhoodName' => $area,
                'latitude' => $this->address_latitude !== null ? (float) $this->address_latitude : null,
                'longitude' => $this->address_longitude !== null ? (float) $this->address_longitude : null,
                'building' => $address['building'] ?? null,
                'floor' => $address['floor'] ?? null,
                'apartment' => $address['apartment'] ?? null,
                'notes' => null,
            ];

            return;
        }

        $payload['addressLatitude'] = null;
        $payload['addressLongitude'] = null;
        $payload['address'] = [
            'fullAddress' => null,
            'full_address' => null,
            'locationName' => null,
            'location_name' => null,
            'neighborhoodId' => $this->neighborhood_id,
            'neighborhoodName' => $area,
            'latitude' => null,
            'longitude' => null,
            'building' => null,
            'floor' => null,
            'apartment' => null,
            'notes' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function safeWorkerPropertyDetails(mixed $details): array
    {
        if (! is_array($details)) {
            return [];
        }

        return array_intersect_key($details, array_flip([
            'bedrooms', 'bathrooms', 'kitchens', 'rooms', 'balconies', 'sheds',
            'living_room_size', 'living_room_size_label', 'room_size', 'room_size_label',
            'room_type', 'room_type_label', 'cleaning_mode', 'cleaning_mode_label',
            'event_type', 'event_type_label', 'venue_type', 'venue_type_label',
            'eventType', 'eventTypeLabel', 'venueType', 'venueTypeLabel',
            'cleaningMode', 'cleaningModeLabel', 'hours', 'is_hot_order',
            'room_mode_counts', 'deep_room_count', 'regular_room_count',
        ]));
    }

    /**
     * Remove personal/location details from nested V2 planning snapshots. These
     * snapshots are customer-authored and may contain future additive fields.
     * Redact by key at every depth rather than relying on the Flutter UI.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<array-key, mixed>
     */
    private function safeWorkerPlanningSnapshot(array $snapshot): array
    {
        $sensitiveKeys = [
            'address', 'fulladdress', 'location', 'locationname', 'destination',
            'latitude', 'longitude', 'lat', 'lng', 'coordinates',
            'gps', 'geopoint', 'geolocation', 'mapurl', 'preciselocation',
            'phone', 'phonenumber', 'mobile', 'email', 'contact',
            'customer', 'customerid', 'customername', 'username',
            'street', 'building', 'floor', 'apartment', 'landmark',
            'notes', 'comments', 'freetext', 'addressdetails',
        ];

        foreach ($snapshot as $key => $value) {
            if (is_string($key)) {
                $normalized = strtolower(preg_replace('/[^a-z]/i', '', $key) ?? '');
                if (in_array($normalized, $sensitiveKeys, true)
                    || str_contains($normalized, 'customer')
                    || str_contains($normalized, 'phone')
                    || str_contains($normalized, 'contact')
                    || str_contains($normalized, 'address')
                    || str_contains($normalized, 'coordinate')) {
                    unset($snapshot[$key]);

                    continue;
                }
            }

            if (is_array($value)) {
                $snapshot[$key] = $this->safeWorkerPlanningSnapshot($value);
            }
        }

        return $snapshot;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function safeWorkerSpecialServices(mixed $services): array
    {
        if (! is_array($services)) {
            return [];
        }

        return array_map(static function (mixed $service): array {
            if (! is_array($service)) {
                return [];
            }

            foreach (['notes', 'unableReason', 'failureReason'] as $field) {
                if (array_key_exists($field, $service)) {
                    $service[$field] = null;
                }
            }

            if (is_array($service['items'] ?? null)) {
                $service['items'] = array_map(static function (mixed $item): array {
                    if (! is_array($item)) {
                        return [];
                    }

                    if (array_key_exists('notes', $item)) {
                        $item['notes'] = null;
                    }

                    return $item;
                }, $service['items']);
            }

            return $service;
        }, $services);
    }

    private function workerOwnedAssignmentPayload(CleaningBookingWorkerAssignment $assignment): array
    {
        $payload = $this->serializeWorkerAssignment($assignment);
        // The service share is already the worker's payable amount.
        // Administration margin is customer/platform-side and is not
        // subtracted a second time from the worker's service entitlement.
        $payload['serviceShareAmount'] = max(0.0, round((float) ($payload['serviceShareAmount'] ?? 0), 2));
        unset($payload['adminMarginAmount']);

        return $payload;
    }

    private function workerAcceptanceSummary(): array
    {
        $counts = app(CleaningBookingTeamPresentation::class)->counts($this->resource);
        $required = $counts['required'];
        $accepted = $counts['accepted'];
        $startApproved = $counts['startApproved'];

        return ['required' => $required, 'accepted' => $accepted, 'remaining' => max(0, $required - $accepted), 'isFulfilled' => $accepted >= $required, 'startApproved' => $startApproved, 'notStartApproved' => max(0, $accepted - $startApproved)];
    }

    private function workerLifecycleSummary(): array
    {
        $presentation = app(CleaningBookingTeamPresentation::class);
        $session = $presentation->currentSession($this->resource);
        $assignments = $session !== null
            ? $session->workerAssignments()->whereNull('released_at')->get()
            : $this->workerAssignmentsForResource();
        $required = $presentation->counts($this->resource)['required'];
        $counts = array_fill_keys([
            'pending',
            'accepted',
            'accepted_waiting_for_order_start',
            'awaiting_start_verification',
            'start_approved',
            'in_progress',
            'awaiting_customer_completion',
            'time_extension_requested',
            'completed',
            'rejected',
            'withdrawn',
            'cancelled',
        ], 0);

        foreach ($assignments as $assignment) {
            $status = $assignment instanceof CleaningBookingSessionWorkerAssignment
                ? (string) ($assignment->status?->value ?? $assignment->status)
                : $this->assignmentStatus($assignment);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        $accepted = 0;
        foreach ($assignments as $assignment) {
            $status = $assignment instanceof CleaningBookingSessionWorkerAssignment
                ? (string) ($assignment->status?->value ?? $assignment->status)
                : $this->assignmentStatus($assignment);
            if (in_array($status, CleaningBookingWorkerAssignmentStatus::acceptedValues(), true)) {
                $accepted++;
            }
        }

        $completed = (int) ($counts[CleaningBookingWorkerAssignmentStatus::Completed->value] ?? 0);

        return [
            'required' => $required,
            'accepted' => $accepted,
            'remaining' => max(0, $required - $accepted),
            'pending' => (int) ($counts['pending'] ?? 0),
            'acceptedWaitingForOrderStart' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart->value] ?? 0),
            'awaitingStartVerification' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::AwaitingStartVerification->value] ?? 0),
            'startApproved' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::StartApproved->value] ?? 0),
            'inProgress' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::InProgress->value] ?? 0),
            'awaitingCustomerCompletion' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value] ?? 0),
            'timeExtensionRequested' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested->value] ?? 0),
            'completed' => $completed,
            'rejected' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::Rejected->value] ?? 0),
            'withdrawn' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::Withdrawn->value] ?? 0),
            'cancelled' => (int) ($counts[CleaningBookingWorkerAssignmentStatus::Cancelled->value] ?? 0),
            'isFullyCompleted' => $completed >= $required,
        ];
    }

    private function propertyDetailsWithLabels(array $details): array
    {
        // Coupon margin provenance is internal accounting, not customer/worker data.
        unset($details['_coupon_pricing']);
        foreach (['living_room_size', 'room_size', 'room_type', 'cleaning_mode', 'event_type', 'venue_type'] as $key) {
            if (array_key_exists($key, $details)) {
                $details[$key.'_label'] = $this->label($details[$key]);
            }
        }
        foreach (['eventType' => 'eventTypeLabel', 'venueType' => 'venueTypeLabel', 'cleaningMode' => 'cleaningModeLabel'] as $key => $labelKey) {
            if (array_key_exists($key, $details)) {
                $details[$labelKey] = $this->label($details[$key]);
            }
        }

        // Legacy cleaning_mode remains the default/fallback for old clients.
        // Its display labels must reflect real room choices on mixed bookings.
        $roomModes = $details['room_cleaning_modes'] ?? null;
        $counts = $details['room_mode_counts'] ?? null;
        $regularCount = 0;
        $deepCount = 0;
        if (is_array($counts) && $counts !== []) {
            foreach ($counts as $count) {
                if (! is_array($count)) {
                    continue;
                }
                $regularCount += max(0, (int) ($count['regular'] ?? 0));
                $deepCount += max(0, (int) ($count['deep'] ?? 0));
            }
        } elseif (is_array($roomModes) && $roomModes !== []) {
            $deepCount = count(array_filter($roomModes, static fn (mixed $mode): bool => $mode === 'deep'));
            $regularCount = count($roomModes) - $deepCount;
        }
        if ($regularCount + $deepCount > 0) {
            $modeLabel = $deepCount > 0 && $regularCount > 0
                ? 'حوسة وتعزيل'
                : ($deepCount > 0 ? 'تعزيل' : 'حوسة');
            $details['cleaning_mode_label'] = $modeLabel;
            $details['cleaningModeLabel'] = $modeLabel;
            $details['deep_room_count'] = $deepCount;
            $details['regular_room_count'] = $regularCount;
        }

        return $details;
    }

    private function addressPayload(array $details): array
    {
        $full = Arr::get($details, 'full_address') ?? Arr::get($details, 'address') ?? Arr::get($details, 'location_name');

        return ['fullAddress' => $full, 'full_address' => $full, 'locationName' => Arr::get($details, 'location_name'), 'location_name' => Arr::get($details, 'location_name'), 'neighborhoodId' => $this->neighborhood_id, 'neighborhoodName' => $this->neighborhood_name, 'latitude' => $this->address_latitude !== null ? (float) $this->address_latitude : null, 'longitude' => $this->address_longitude !== null ? (float) $this->address_longitude : null, 'building' => Arr::get($details, 'building'), 'floor' => Arr::get($details, 'floor'), 'apartment' => Arr::get($details, 'apartment'), 'notes' => Arr::get($details, 'address_notes') ?? Arr::get($details, 'notes')];
    }

    private function normalizedCleaningServices(): ?array
    {
        if (! is_array($this->cleaning_services)) {
            return null;
        }
        $items = array_values(array_filter(array_map(static fn (mixed $service): ?string => is_string($service) && mb_trim($service) !== '' ? mb_trim($service) : null, $this->cleaning_services)));

        return $items !== [] ? $items : null;
    }

    private function servicesPayload(): array
    {
        if (is_array($this->service_lines) && $this->service_lines !== []) {
            return $this->service_lines;
        }
        $services = $this->normalizedCleaningServices() ?? [];

        return array_values(array_map(static fn (string $service, int $index): array => ['id' => null, 'name' => $service, 'quantity' => 1, 'unitPrice' => null, 'unit_price' => null, 'totalPrice' => null, 'total_price' => null, 'sort' => $index], $services, array_keys($services)));
    }

    private function finishedSnapshot(mixed $items, string $type): array
    {
        if (! is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $text = mb_trim($item);
                if ($text !== '') {
                    $out[] = ['name' => $text, 'label' => $this->snapshotLabel($text, $type)];
                }

                continue;
            }
            if (! is_array($item)) {
                continue;
            }
            $payload = [];
            if (is_numeric($item['id'] ?? null)) {
                $payload['id'] = (int) $item['id'];
            }
            foreach (['name', 'label', 'roomKey', 'room_key', 'roomType', 'room_type', 'roomTypeLabel', 'room_type_label', 'displayLabel', 'display_label'] as $key) {
                $value = Arr::get($item, $key);
                if (is_string($value) && mb_trim($value) !== '') {
                    $payload[$key] = mb_trim($value);
                }
            }
            $payload['label'] ??= $payload['name'] ?? $payload['displayLabel'] ?? $payload['display_label'] ?? $payload['roomTypeLabel'] ?? $payload['room_type_label'] ?? $payload['roomType'] ?? $payload['room_type'] ?? $payload['roomKey'] ?? $payload['room_key'] ?? null;
            if (isset($payload['label']) && is_string($payload['label'])) {
                $payload['label'] = $this->snapshotLabel($payload['label'], $type);
            }
            if ($type === 'service' && ! isset($payload['name']) && isset($payload['label'])) {
                $payload['name'] = $payload['label'];
            }
            $payload = array_filter($payload, static fn (mixed $v): bool => $v !== null && $v !== '');
            if ($payload !== []) {
                $out[] = $payload;
            }
        }

        return array_values($out);
    }

    private function serializeWorker(object $worker): array
    {
        $user = $worker->relationLoaded('user') ? $worker->user : null;
        $avatarUrl = method_exists($worker, 'getFirstMediaUrl')
            ? ($worker->getFirstMediaUrl('avatar') ?: null)
            : null;
        $avatarUrl ??= $user !== null && method_exists($user, 'getFirstMediaUrl')
            ? ($user->getFirstMediaUrl('primary-image') ?: null)
            : null;

        return ['id' => $worker->id, 'firstName' => $worker->first_name, 'name' => $user?->name, 'phone' => $user?->phone, 'averageRating' => $worker->average_rating !== null ? (float) $worker->average_rating : null, 'totalCompletedJobs' => $worker->total_completed_jobs, 'isVerified' => (bool) $worker->is_verified, 'avatarUrl' => $avatarUrl];
    }

    private function serializeWorkerAssignment(CleaningBookingWorkerAssignment $assignment): array
    {
        $worker = $assignment->relationLoaded('worker') ? $assignment->worker : null;
        $assignmentStatus = $this->assignmentStatusForResponse($assignment);
        $services = $this->finishedSnapshot($assignment->worker_finished_cleaning_services, 'service');
        $rooms = $this->finishedSnapshot($assignment->worker_finished_property_rooms, 'room');
        $serviceShare = (float) $assignment->service_share_amount;
        $travelFee = (float) $assignment->travel_fee;
        $adminMargin = (float) $assignment->admin_margin_amount;

        return [
            'id' => $assignment->id,
            'workerId' => $assignment->worker_id,
            'status' => $assignmentStatus,
            'statusLabel' => $this->label($assignmentStatus),
            'acceptedAt' => $assignment->accepted_at?->toIso8601String(),
            'startedTravelAt' => $assignment->started_travel_at?->toIso8601String(),
            'arrivedAt' => $assignment->arrived_at?->toIso8601String(),
            'startApprovedAt' => $assignment->start_approved_at?->toIso8601String(),
            'workStartedAt' => $assignment->work_started_at?->toIso8601String(),
            'workFinishedAt' => $assignment->work_finished_at?->toIso8601String(),
            'workerCompletionMessage' => $assignment->worker_completion_message,
            'workerFinishedCleaningServices' => $services,
            'worker_finished_cleaning_services' => $services,
            'workerFinishedPropertyRooms' => $rooms,
            'worker_finished_property_rooms' => $rooms,
            'totalHours' => $this->workerDurationHours($assignment),
            'serviceShareAmount' => $serviceShare,
            'travelFee' => $travelFee,
            'adminMarginAmount' => $adminMargin,
            'workerAmount' => $this->netWorkerAmount($serviceShare, $travelFee, $adminMargin),
            'currency' => $assignment->currency,
            'worker' => $worker ? $this->serializeWorker($worker) : null,
        ];
    }

    private function serializeRoomTask(CleaningBookingRoom $room): array
    {
        return ['id' => $room->id, 'roomKey' => $room->room_key, 'roomType' => $room->room_type, 'roomTypeLabel' => $this->label($room->room_type), 'roomSize' => $room->room_size, 'roomSizeLabel' => $this->label($room->room_size), 'cleaningMode' => $this->roomCleaningModeForKey((string) $room->room_key), 'cleaningModeLabel' => $this->roomCleaningModeForKey((string) $room->room_key) === 'deep' ? 'تعزيل' : 'حوسة', 'displayLabel' => $room->display_label, 'weight' => (float) $room->weight];
    }

    /**
     * The persisted cleaning-mode key is an opaque room identifier containing dots,
     * not a dot-delimited nested path. Read it as an exact associative-array key.
     */
    private function roomCleaningModeForKey(string $roomKey): string
    {
        $details = is_array($this->property_details) ? $this->property_details : [];
        $modes = is_array($details['room_cleaning_modes'] ?? null)
            ? $details['room_cleaning_modes'] : [];
        $mode = $modes[$roomKey] ?? $details['cleaning_mode'] ?? 'regular';

        return $mode === 'deep' ? 'deep' : 'regular';
    }

    private function currentWorkerAssignment(Request $request): ?CleaningBookingWorkerAssignment
    {
        $workerId = $request->user()?->worker?->id;
        if ($workerId === null) {
            return null;
        }
        $assignment = $this->relationLoaded('workerAssignments') ? $this->workerAssignments->firstWhere('worker_id', $workerId) : $this->workerAssignments()->where('worker_id', $workerId)->first();

        return $assignment instanceof CleaningBookingWorkerAssignment ? $assignment : null;
    }

    private function currentWorkerOffer(Request $request, ?CleaningBookingWorkerAssignment $assignment): ?array
    {
        $worker = $request->user()?->worker;
        if ($worker === null) {
            return null;
        }

        try {
            return app(WorkerOrderSolvencyService::class)->workerOfferForBooking(
                $worker,
                $this->resource,
                $assignment,
            );
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function workerFinancialsPayload(Request $request, ?array $offer): ?array
    {
        $workerId = $request->user()?->worker?->id;
        if ($workerId === null) {
            return null;
        }

        // Group materials are priced and managed by the supervisor. The
        // individual worker still receives their worker-scoped payable amount
        // but must not receive a separately priced materials share.
        $hideGroupMaterialPrices = $this->isSupervisedTeam()
            || $this->isV2OperationalGroup()
            || (int) ($this->number_of_workers ?? 1) > 1;

        // Use the persisted CUSTOMER total, not the per-worker service offer,
        // to explain where the platform margin was charged. Subtract charges
        // outside the original service (travel, addons, cancellation and time
        // extensions) so the price cannot accidentally double-charge margin.
        // This also honors coupon discounts and commission-inclusive minima.
        $otherCharges = (float) ($this->travel_fee ?? 0)
            + (float) ($this->addons_total ?? 0)
            + (float) ($this->extension_fee_total ?? 0)
            + (float) ($this->cancellation_fee ?? 0);
        $customerServiceWithMargin = $this->total_price !== null
            && (float) $this->total_price + 0.01 >= $otherCharges
                ? round(max(0, (float) $this->total_price - $otherCharges), 2)
                : null;
        $bookingMargin = round((float) ($this->admin_margin_amount ?? 0), 2);

        $sessionAssignments = CleaningBookingSessionWorkerAssignment::query()
            ->where('worker_id', (int) $workerId)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::acceptedValues())
            ->whereHas('session', fn ($query) => $query
                ->where('cleaning_booking_id', $this->id)
                ->where('status', '!=', CleaningBookingSessionStatus::Superseded->value))
            ->with('session')
            ->get();
        if ($sessionAssignments->isNotEmpty()) {
            // A fixed/quoted transport allowance is known at acceptance, but
            // the worker's total is not settled until all of their payable
            // sessions have completed and their payment has been settled.
            // In particular, team attendance and extensions can still change
            // the service share without changing the transport allowance.
            $isDistributionFinal = $sessionAssignments->every(static function (CleaningBookingSessionWorkerAssignment $assignment): bool {
                $session = $assignment->session;

                return $session !== null
                    && $session->status === CleaningBookingSessionStatus::Completed
                    && $session->payment_status === 'settled'
                    && $session->payment_settled_at !== null
                    && $assignment->status === CleaningBookingWorkerAssignmentStatus::Completed;
            });
            $service = round((float) $sessionAssignments->sum('service_share_amount'), 2);
            $transport = round((float) $sessionAssignments->sum('travel_fee'), 2);
            $margin = round((float) $sessionAssignments->sum('admin_margin_amount'), 2);
            $baseShare = 0.0;
            $specialShare = 0.0;
            $materialsShare = 0.0;
            $splitAvailable = true;
            foreach ($sessionAssignments as $assignment) {
                $session = $assignment->session;
                $base = round(max(0.0, (float) ($session?->base_price ?? 0)), 2);
                $addons = round(max(0.0, (float) ($session?->addons_total ?? 0)), 2);
                $special = $session?->special_services_total;
                $materials = $session?->materials_total;
                $share = round((float) $assignment->service_share_amount, 2);
                $total = round($base + $addons, 2);

                // Never silently classify materials or unknown extras as special services.
                if ($session === null || $special === null || $materials === null
                    || abs(round((float) $special + (float) $materials - $addons, 2)) > 0.01
                    || ($total <= 0 && $share > 0)) {
                    $splitAvailable = false;
                    break;
                }

                // Recent V2 payouts divide base service + special services and
                // exclude operating materials. Older persisted allocations can
                // include materials. Classify the snapshot by its known
                // per-seat entitlement instead of silently allocating part
                // of the worker's wage to materials that were never paid.
                $requiredWorkers = max(1, (int) $session->required_workers);
                $distributable = round($base + (float) $special, 2);
                $expectedWithoutMaterials = round($distributable / $requiredWorkers, 2);
                $expectedWithMaterials = round($total / $requiredWorkers, 2);
                $excludesMaterials = abs($share - $expectedWithoutMaterials) <= 0.02;
                $includesMaterials = ! $excludesMaterials
                    && abs($share - $expectedWithMaterials) <= 0.02;
                if (! $excludesMaterials && ! $includesMaterials) {
                    $splitAvailable = false;
                    break;
                }
                $allocationTotal = $includesMaterials ? $total : $distributable;

                if ($allocationTotal > 0) {
                    $allocatedBase = round($share * $base / $allocationTotal, 2);
                    $allocatedSpecial = round($share * (float) $special / $allocationTotal, 2);
                    $baseShare += $allocatedBase;
                    $specialShare += $allocatedSpecial;
                    if ($includesMaterials) {
                        $materialsShare += round($share - $allocatedBase - $allocatedSpecial, 2);
                    } else {
                        // Keep rounding pennies with the service component.
                        $baseShare += round($share - $allocatedBase - $allocatedSpecial, 2);
                    }
                }
            }

            return [
                'serviceShareAmount' => $service,
                // Booking-wide service base for an explicit worker-share comparison.
                // Excludes special services, operational materials, travel and margin.
                'bookingBaseServiceAmount' => round((float) ($this->base_price ?? 0), 2),
                'bookingServicePriceIncludingAdmin' => $customerServiceWithMargin,
                'bookingAdminMarginAmount' => $bookingMargin,
                ...($hideGroupMaterialPrices ? [
                    // Merge the operational-material component into the
                    // service subtotal: the worker can reconcile their own
                    // payout without learning the individual material price.
                    'serviceAndOperationalShareAmount' => $splitAvailable
                        ? round($baseShare + $materialsShare, 2) : null,
                    // The worker-facing service line must exclude operational costs.
                    'baseServiceShareAmount' => $splitAvailable ? round($baseShare, 2) : null,
                ] : [
                    'baseServiceShareAmount' => $splitAvailable ? round($baseShare, 2) : null,
                ]),
                'specialServicesShareAmount' => $splitAvailable ? round($specialShare, 2) : null,
                ...($hideGroupMaterialPrices ? [] : [
                    'materialsShareAmount' => $splitAvailable ? round($materialsShare, 2) : null,
                ]),
                // For V2 the visit seat requirement is authoritative, even
                // when the parent booking still carries a legacy worker count.
                'plannedWorkerCount' => max(1, (int) ($sessionAssignments->first()?->session?->required_workers ?? $this->number_of_workers ?? 1)),
                'isFinal' => $isDistributionFinal,
                'travelFee' => $transport,
                'grossAmount' => round($service + $transport, 2),
                'adminMarginAmount' => $margin,
                'adminMarginPercentage' => $service > 0 ? round(100 * $margin / $service, 2) : null,
                'workerAmount' => round((float) $sessionAssignments->sum(static fn ($assignment): float => max(0,
                    (float) $assignment->worker_amount - (data_get($assignment->session?->pricing_snapshot, 'settlementBasis.inclusiveCommission') === true
                        ? (float) $assignment->admin_margin_amount : 0))), 2),
                'currency' => (string) ($sessionAssignments->first()?->currency ?: config('app.currency', 'SYP')),
                'isPricingFinal' => $isDistributionFinal || empty($this->property_details['_time_period_v2']),
                'isPreview' => ! $isDistributionFinal && ! empty($this->property_details['_time_period_v2']),
            ];
        }

        if (! is_array($offer) || (int) ($offer['workerId'] ?? 0) !== (int) $workerId) {
            return null;
        }

        $service = (float) ($offer['serviceShareAmount'] ?? 0);
        $transport = (float) ($offer['travelFee'] ?? 0);
        $margin = (float) ($offer['adminMarginAmount'] ?? 0);
        $isDistributionFinal = $this->status === CleaningBookingStatus::Completed
            && (bool) ($offer['isPricingFinal'] ?? false);

        return [
            'serviceShareAmount' => $service,
            'bookingBaseServiceAmount' => round((float) ($this->base_price ?? 0), 2),
            'bookingServicePriceIncludingAdmin' => $customerServiceWithMargin,
            'bookingAdminMarginAmount' => $bookingMargin,
            'baseServiceShareAmount' => null,
            'specialServicesShareAmount' => null,
            ...($hideGroupMaterialPrices ? [] : ['materialsShareAmount' => null]),
            'plannedWorkerCount' => max(1, (int) ($this->number_of_workers ?? 1)),
            'isFinal' => $isDistributionFinal,
            'travelFee' => $transport,
            'grossAmount' => round($service + $transport, 2),
            'adminMarginAmount' => $margin,
            'adminMarginPercentage' => $service > 0 ? round(100 * $margin / $service, 2) : null,
            'workerAmount' => (float) ($offer['workerAmount'] ?? 0),
            'currency' => (string) ($offer['currency'] ?? config('app.currency', 'SYP')),
            'isPricingFinal' => (bool) ($offer['isPricingFinal'] ?? false),
            'isPreview' => ! $isDistributionFinal && (bool) ($offer['isPreview'] ?? true),
        ];
    }

    private function workerPresentationStatePayload(
        Request $request,
        ?CleaningBookingWorkerAssignment $assignment,
        ?array $offer,
        string $workerStatus,
        string $globalStatus,
    ): ?array {
        $workerId = $request->user()?->worker?->id;
        if ($workerId === null || ! is_array($offer) || (int) ($offer['workerId'] ?? 0) !== (int) $workerId) {
            return null;
        }

        $assignmentStatus = $assignment instanceof CleaningBookingWorkerAssignment
            ? $this->assignmentStatus($assignment)
            : null;
        $activeAssignment = $assignmentStatus !== null
            && in_array($assignmentStatus, CleaningBookingWorkerAssignmentStatus::activeValues(), true);
        $hasSession = $this->hasCurrentWorkerActiveSessionAssignment($request);
        $terminal = in_array($globalStatus, [CleaningBookingStatus::Cancelled->value, CleaningBookingStatus::Completed->value, CleaningBookingStatus::UnderDispute->value], true);

        return [
            'status' => $workerStatus,
            'globalStatus' => $globalStatus,
            'assignmentId' => $assignment?->id,
            'assignmentStatus' => $assignmentStatus,
            'isAssigned' => $activeAssignment || $hasSession,
            'hasActiveSession' => $hasSession,
            'isOffer' => ! $terminal && ! $activeAssignment && ! $hasSession && $globalStatus === CleaningBookingStatus::Pending->value,
            'canStart' => ! $terminal && ($activeAssignment || $hasSession) && in_array($workerStatus, [CleaningBookingStatus::AwaitingWorkerStartConfirmation->value, CleaningBookingWorkerAssignmentStatus::StartApproved->value], true),
        ];
    }

    private function netWorkerAmount(float $serviceShare, float $travelFee, float $adminMargin): float
    {
        // The administration share is accounted for separately in the
        // platform/customer bill, never deducted from the worker wage again.
        return max(0.0, round($serviceShare + $travelFee, 2));
    }

    /** @return array<int, CleaningBookingWorkerAssignment> */
    private function pendingCustomerCompletionAssignments(): array
    {
        $assignments = $this->workerAssignmentsForResource();

        return array_values(array_filter($assignments, function (CleaningBookingWorkerAssignment $assignment): bool {
            return $this->assignmentStatus($assignment) === CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value;
        }));
    }

    /** @return array<int, CleaningBookingWorkerAssignment> */
    private function workerAssignmentsForResource(): array
    {
        $assignments = $this->relationLoaded('workerAssignments')
            ? $this->workerAssignments
            : $this->workerAssignments()->with('worker.user')->get();

        return $assignments
            ->sortBy(fn (CleaningBookingWorkerAssignment $assignment): string => sprintf(
                '%020d-%010d',
                $assignment->work_finished_at?->getTimestamp() ?? 0,
                (int) $assignment->id,
            ))
            ->values()
            ->all();
    }

    private function completionRequestPayload(array $services, array $rooms, ?CleaningBookingWorkerAssignment $assignment = null): array
    {
        $status = $this->status instanceof CleaningBookingStatus ? $this->status : CleaningBookingStatus::tryFrom((string) $this->status);
        $awaiting = $status === CleaningBookingStatus::AwaitingCustomerCompletion || $assignment instanceof CleaningBookingWorkerAssignment;
        $message = $assignment?->worker_completion_message ?? $this->worker_completion_message;
        $requestedAt = $assignment?->work_finished_at ?? $this->work_finished_at;

        return [
            'isAwaitingCustomerConfirmation' => $awaiting,
            'message' => $message,
            'requestedAt' => $requestedAt?->toIso8601String(),
            'expiresAt' => $awaiting && $requestedAt !== null ? $requestedAt->copy()->addMinutes(30)->toIso8601String() : null,
            'workerId' => $assignment?->worker_id,
            'assignmentId' => $assignment?->id,
            'worker' => $assignment?->relationLoaded('worker') && $assignment->worker ? $this->serializeWorker($assignment->worker) : null,
            'finishedCleaningServices' => $services,
            'finished_cleaning_services' => $services,
            'finishedPropertyRooms' => $rooms,
            'finished_property_rooms' => $rooms,
            'actions' => [
                'canConfirm' => $awaiting && $status !== CleaningBookingStatus::PartiallyCompleted,
                'canReject' => $awaiting && $status !== CleaningBookingStatus::PartiallyCompleted,
                'canRequestExtension' => $awaiting && $status !== CleaningBookingStatus::PartiallyCompleted,
            ],
        ];
    }

    /** @param array<int, CleaningBookingWorkerAssignment> $assignments */
    private function completionRequestsPayload(array $assignments): array
    {
        if ($assignments === []) {
            $legacy = $this->completionRequestPayload(
                $this->finishedSnapshot($this->worker_finished_cleaning_services, 'service'),
                $this->finishedSnapshot($this->worker_finished_property_rooms, 'room'),
                null,
            );

            return $legacy['isAwaitingCustomerConfirmation'] ? [$legacy] : [];
        }

        return array_values(array_map(function (CleaningBookingWorkerAssignment $assignment): array {
            return $this->completionRequestPayload(
                $this->finishedSnapshot($assignment->worker_finished_cleaning_services, 'service'),
                $this->finishedSnapshot($assignment->worker_finished_property_rooms, 'room'),
                $assignment,
            );
        }, $assignments));
    }

    private function hasCurrentWorkerActiveSessionAssignment(Request $request): bool
    {
        $workerId = $request->user()?->worker?->id;
        if ($workerId === null) {
            return false;
        }

        return CleaningBookingSessionWorkerAssignment::query()
            ->where('worker_id', (int) $workerId)
            ->whereIn('status', CleaningBookingWorkerAssignmentStatus::activeValues())
            ->whereHas('session', fn ($query) => $query->where('cleaning_booking_id', $this->id))
            ->exists();
    }

    private function effectiveGlobalOrderStatus(): string
    {
        $stored = $this->status instanceof CleaningBookingStatus
            ? $this->status->value
            : (string) $this->status;

        if ($this->contract_version === 'v3') {
            $statuses = $this->resource->sessions()->where('status', '!=', 'superseded')->pluck('status')
                ->map(fn ($status) => $status instanceof CleaningBookingSessionStatus ? $status->value : (string) $status);
            if ($statuses->isNotEmpty()) {
                return app(\Modules\Cleaning\Services\CleaningV3VisitStatusProjector::class)->project($statuses->all())['status'];
            }
        }

        // Only completed parents need this defensive reconciliation. Normal
        // lifecycle mutations already keep active parent states synchronized,
        // and avoiding a session query for every list row prevents an N+1.
        if ($stored !== CleaningBookingStatus::Completed->value) {
            return $stored;
        }

        $statuses = CleaningBookingSession::query()
            ->where('cleaning_booking_id', $this->id)
            ->where('status', '!=', CleaningBookingSessionStatus::Superseded->value)
            ->orderBy('sequence')
            ->pluck('status')
            ->map(static fn (mixed $status): string => $status instanceof CleaningBookingSessionStatus
                ? $status->value
                : (string) $status);

        if ($statuses->isEmpty()) {
            return $stored;
        }

        $terminal = [
            CleaningBookingSessionStatus::Completed->value,
            CleaningBookingSessionStatus::Cancelled->value,
            CleaningBookingSessionStatus::Skipped->value,
        ];

        if ($statuses->every(static fn (string $status): bool => in_array($status, $terminal, true))) {
            return $statuses->contains(CleaningBookingSessionStatus::Completed->value)
                ? CleaningBookingStatus::Completed->value
                : CleaningBookingStatus::Cancelled->value;
        }

        return match (true) {
            $statuses->contains(CleaningBookingSessionStatus::UnderDispute->value) => CleaningBookingStatus::UnderDispute->value,
            $statuses->contains(CleaningBookingSessionStatus::TimeExtensionRequested->value) => CleaningBookingStatus::TimeExtensionRequested->value,
            $statuses->contains(CleaningBookingSessionStatus::AwaitingCustomerCompletion->value) => CleaningBookingStatus::AwaitingCustomerCompletion->value,
            $statuses->contains(CleaningBookingSessionStatus::InProgress->value) => CleaningBookingStatus::InProgress->value,
            $statuses->contains(CleaningBookingSessionStatus::AwaitingStartVerification->value) => CleaningBookingStatus::AwaitingStartVerification->value,
            $statuses->contains(CleaningBookingSessionStatus::AwaitingWorkerStartConfirmation->value) => CleaningBookingStatus::AwaitingWorkerStartConfirmation->value,
            $statuses->contains(CleaningBookingSessionStatus::WorkerAssigned->value) => CleaningBookingStatus::WorkerAssigned->value,
            default => CleaningBookingStatus::Pending->value,
        };
    }

    private function workerOrderStatus(
        ?CleaningBookingWorkerAssignment $assignment,
        string $globalStatus,
        bool $hasCurrentWorkerSessionAcceptance = false,
    ): string {
        if (in_array($globalStatus, [
            CleaningBookingStatus::Cancelled->value,
            CleaningBookingStatus::Completed->value,
            CleaningBookingStatus::UnderDispute->value,
        ], true)) {
            return $globalStatus;
        }

        if ($assignment instanceof CleaningBookingWorkerAssignment) {
            return $this->assignmentStatusForResponse($assignment);
        }

        if (
            $globalStatus === CleaningBookingStatus::Pending->value
            && $hasCurrentWorkerSessionAcceptance
        ) {
            return CleaningBookingWorkerAssignmentStatus::AcceptedWaitingForOrderStart->value;
        }

        return $globalStatus;
    }

    private function responseStatusForRequest(?CleaningBookingWorkerAssignment $assignment, string $globalStatus): string
    {
        if (! $assignment instanceof CleaningBookingWorkerAssignment) {
            return $globalStatus;
        }

        if (in_array($globalStatus, [
            CleaningBookingStatus::Cancelled->value,
            CleaningBookingStatus::Completed->value,
            CleaningBookingStatus::UnderDispute->value,
        ], true)) {
            return $globalStatus;
        }

        $assignmentStatus = $this->assignmentStatus($assignment);

        if (
            $globalStatus === CleaningBookingStatus::AwaitingWorkerStartConfirmation->value
            && $assignmentStatus === CleaningBookingWorkerAssignmentStatus::AwaitingStartVerification->value
        ) {
            return $assignment->arrived_at !== null
                ? CleaningBookingStatus::AwaitingWorkerStartConfirmation->value
                : CleaningBookingStatus::WorkerAssigned->value;
        }

        return match ($assignmentStatus) {
            CleaningBookingWorkerAssignmentStatus::AwaitingStartVerification->value => $assignment->arrived_at !== null
                ? CleaningBookingStatus::AwaitingStartVerification->value
                : CleaningBookingStatus::WorkerAssigned->value,
            CleaningBookingWorkerAssignmentStatus::StartApproved->value => CleaningBookingStatus::AwaitingWorkerStartConfirmation->value,
            CleaningBookingWorkerAssignmentStatus::InProgress->value => CleaningBookingStatus::InProgress->value,
            CleaningBookingWorkerAssignmentStatus::AwaitingCustomerCompletion->value => CleaningBookingStatus::AwaitingCustomerCompletion->value,
            CleaningBookingWorkerAssignmentStatus::TimeExtensionRequested->value => CleaningBookingStatus::TimeExtensionRequested->value,
            CleaningBookingWorkerAssignmentStatus::Completed->value => CleaningBookingStatus::Completed->value,
            default => $globalStatus === CleaningBookingStatus::Pending->value
                ? CleaningBookingStatus::Pending->value
                : CleaningBookingStatus::WorkerAssigned->value,
        };
    }

    private function assignmentStatusForResponse(CleaningBookingWorkerAssignment $assignment): string
    {
        $assignmentStatus = $this->assignmentStatus($assignment);
        $globalStatus = $this->status instanceof CleaningBookingStatus
            ? $this->status->value
            : (string) $this->status;

        if (
            $globalStatus === CleaningBookingStatus::AwaitingWorkerStartConfirmation->value
            && $assignmentStatus === CleaningBookingWorkerAssignmentStatus::AwaitingStartVerification->value
            && $assignment->arrived_at !== null
        ) {
            return CleaningBookingStatus::AwaitingWorkerStartConfirmation->value;
        }

        return $assignmentStatus;
    }

    private function assignmentStatus(CleaningBookingWorkerAssignment $assignment): string
    {
        return $assignment->status instanceof CleaningBookingWorkerAssignmentStatus
            ? $assignment->status->value
            : (string) $assignment->status;
    }

    private function label(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = mb_trim((string) $value);
        if ($text === '') {
            return null;
        }

        $normalized = $this->normalizeLabelKey($text);

        return self::ARABIC_LABELS[$normalized] ?? str_replace('_', ' ', $text);
    }

    private function snapshotLabel(string $value, string $type): string
    {
        $text = mb_trim($value);
        if ($text === '') {
            return $text;
        }
        if ($type !== 'room') {
            return $this->label($text) ?? $text;
        }

        if (preg_match('/^([a-z_ ]+)\.(small|medium|large)\.(\d+)$/i', $text, $matches) === 1) {
            return $this->roomUnitLabel($matches[1], (int) $matches[3], $matches[2]);
        }

        if (preg_match('/^(bedroom|bathroom|toilet|kitchen|living room|living_room|balcony|hall|corridor|shed)\s+(\d+)\s*-\s*(small|medium|large)$/i', $text, $matches) === 1) {
            return $this->roomUnitLabel($matches[1], (int) $matches[2], $matches[3]);
        }

        return $this->label($text) ?? $text;
    }

    private function roomUnitLabel(string $roomType, int $index, string $roomSize): string
    {
        $type = $this->label($roomType) ?? mb_trim($roomType);
        $size = $this->label($roomSize) ?? mb_trim($roomSize);

        return sprintf('%s %d - %s', $type, $index, $size);
    }

    private function normalizeLabelKey(string $value): string
    {
        return mb_strtolower(str_replace(['-', ' '], '_', mb_trim($value)));
    }

    private function workerTimestamp(?CleaningBookingWorkerAssignment $assignment, string $field, mixed $fallback, string $format): ?string
    {
        $value = $assignment instanceof CleaningBookingWorkerAssignment ? $assignment->{$field} : null;
        $value ??= $fallback;

        if ($value === null) {
            return null;
        }

        return $format === 'iso' ? $value->toIso8601String() : $value->toDateTimeString();
    }

    private function workerDurationHours(?CleaningBookingWorkerAssignment $assignment = null): ?float
    {
        $details = is_array($this->property_details) ? $this->property_details : [];
        $totalHours = (float) ($this->total_hours ?? 0);
        $estimatedHours = (float) ($this->estimated_hours ?? 0);
        $detailsHours = (float) Arr::get($details, 'hours', 0);
        $bookingHours = $totalHours > 0
            ? $totalHours
            : ($estimatedHours > 0 ? $estimatedHours : $detailsHours);

        if ($bookingHours <= 0) {
            return null;
        }

        if ((string) $this->property_type === UserCleaningOrderEstimationService::EVENT_ASSISTANCE_PROPERTY_TYPE) {
            return round($bookingHours, 2);
        }

        $workerCount = max(1, (int) ($this->number_of_workers ?? 1));
        if ($workerCount <= 1) {
            return round($bookingHours, 2);
        }

        return round($bookingHours / $workerCount, 2);
    }

    private function workTimerPayload(string $status, ?CleaningBookingWorkerAssignment $assignment = null): array
    {
        $start = $assignment?->work_started_at ?? $this->work_started_at ?? $this->arrived_at;
        $totalHours = (float) ($this->total_hours ?? 0);
        $estimatedHours = (float) ($this->estimated_hours ?? 0);
        $hours = $assignment instanceof CleaningBookingWorkerAssignment
            ? (float) ($this->workerDurationHours($assignment) ?? 0)
            : ($totalHours > 0 ? $totalHours : $estimatedHours);
        if ($start === null || $hours <= 0) {
            return ['timerStartAt' => $start?->toIso8601String(), 'expectedFinishAt' => null, 'durationHours' => $hours > 0 ? $hours : null, 'elapsedWorkSeconds' => 0, 'remainingWorkSeconds' => 0, 'overdueWorkSeconds' => 0, 'isWorkOverdue' => false, 'shouldShowWorkTimer' => false, 'source' => ['startField' => null, 'durationField' => null]];
        }
        $expected = $start->copy()->addSeconds((int) round($hours * 3600));
        $diff = now()->diffInSeconds($expected, false);
        $show = in_array($status, [CleaningBookingStatus::InProgress->value, CleaningBookingStatus::TimeExtensionRequested->value], true);
        $elapsed = max(0, $start->diffInSeconds(now(), false));

        return ['timerStartAt' => $start->toIso8601String(), 'expectedFinishAt' => $expected->toIso8601String(), 'durationHours' => $hours, 'elapsedWorkSeconds' => $elapsed, 'remainingWorkSeconds' => $show ? max(0, $diff) : 0, 'overdueWorkSeconds' => $show ? max(0, -$diff) : 0, 'isWorkOverdue' => $show && $diff < 0, 'shouldShowWorkTimer' => $show, 'source' => ['startField' => $assignment?->work_started_at !== null ? 'assignment.work_started_at' : ($this->work_started_at !== null ? 'work_started_at' : 'arrived_at'), 'durationField' => $assignment instanceof CleaningBookingWorkerAssignment ? 'worker_total_hours' : ($totalHours > 0 ? 'total_hours' : 'estimated_hours')]];
    }
}
