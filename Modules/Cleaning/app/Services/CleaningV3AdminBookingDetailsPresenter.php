<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use App\Services\Payments\OperationalCustomerPayment;
use Carbon\Carbon;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningDirtinessLevel;
use Modules\Cleaning\Models\CleaningMaterialType;
use Modules\Cleaning\Models\CleaningV3CatalogItem;
use Modules\User\Models\UserAddress;
use Throwable;

/**
 * Read-only admin presentation of a Cleaning V3 booking.
 * Works identically before operational admission (v3_admission_hold = true)
 * and after dispatch/completion so administrators can review all booking
 * details prior to approving dispatch.
 */
final class CleaningV3AdminBookingDetailsPresenter
{
    private const SCOPE_LABELS = [
        'whole' => 'كامل',
        'floor' => 'الأرضيات',
        'floors' => 'الأرضيات',
        'wall' => 'الجدران',
        'walls' => 'الجدران',
        'ceiling' => 'الأسقف',
        'ceilings' => 'الأسقف',
        'window' => 'النوافذ',
        'windows' => 'النوافذ',
        'door' => 'الأبواب',
        'doors' => 'الأبواب',
    ];

    private const FALLBACK_DIRT_LABELS = [
        'light' => 'خفيف',
        'low' => 'خفيف',
        'normal' => 'عادي',
        'medium' => 'متوسط',
        'moderate' => 'متوسط',
        'heavy' => 'شديد',
        'high' => 'شديد',
        'very_heavy' => 'شديد جداً',
        'very_high' => 'شديد جداً',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /** @var array<string, string>|null */
    private ?array $dirtLabels = null;

    /** @return array<string, mixed> */
    public function present(CleaningBooking $booking): array
    {
        $id = (int) $booking->getKey();
        $cacheKey = sprintf(
            '%d:%s:%s:%s',
            $id,
            (string) $booking->updated_at,
            (string) ($booking->status?->value ?? $booking->status),
            data_get($booking->property_details, 'v3_admission_hold') === true ? 'hold' : 'open',
        );
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $details = is_array($booking->property_details) ? $booking->property_details : [];
        $sessions = $booking->relationLoaded('sessions')
            ? $booking->sessions->where('status', '!=', CleaningBookingSessionStatus::Superseded)->sortBy('sequence')->values()
            : $booking->sessions()->where('status', '!=', 'superseded')->orderBy('sequence')->get();

        $catalogItems = $booking->catalog_version_id !== null
            ? CleaningV3CatalogItem::query()
                ->where('catalog_version_id', $booking->catalog_version_id)
                ->with('presets')
                ->get()
                ->keyBy('item_key')
            : collect();

        $addressId = data_get($details, 'v3_address_id');
        $userAddress = is_numeric($addressId) && (int) $addressId > 0
            ? UserAddress::query()->find((int) $addressId)
            : null;

        $rooms = [];
        $services = [];
        $propertySpecs = [];
        $cleaningModesSeen = [];
        $dirtinessSeen = [];
        $measuredAreaSqm = 0.0;
        $hasMultipleVisits = $sessions->count() > 1;
        $materialTaskItemKeys = [];

        $totals = [
            'base' => '0.00',
            'addons' => '0.00',
            'materials' => '0.00',
            'special_services' => '0.00',
            'equipment' => '0.00',
            'supervisor' => '0.00',
            'minimum_top_up' => '0.00',
            'additional_worker_fee' => '0.00',
            'travel' => '0.00',
            'discount' => '0.00',
            'total' => '0.00',
        ];
        $hasCommercialRows = false;

        foreach ($sessions as $visit) {
            $snapshot = is_array($visit->pricing_snapshot) ? $visit->pricing_snapshot : [];
            $commercial = is_array($snapshot['commercialRow'] ?? null) ? $snapshot['commercialRow'] : null;
            $basis = is_array($snapshot['settlementBasis'] ?? null) ? $snapshot['settlementBasis'] : [];
            $visitLabel = $hasMultipleVisits
                ? sprintf('الزيارة %d (%s)', (int) $visit->sequence, $visit->scheduled_date?->format('Y-m-d') ?? '-')
                : null;

            if ($commercial !== null) {
                $hasCommercialRows = true;
                $base = $this->decimal($commercial['baseAmountSyp'] ?? '0.00');
                $addons = $this->decimal($commercial['addonsAmountSyp'] ?? '0.00');
                $materials = $this->decimal($basis['materialAmountSyp'] ?? ($visit->materials_total ?? '0.00'));
                $special = bcsub($addons, $materials, 2);
                if (bccomp($special, '0.00', 2) < 0) {
                    $special = '0.00';
                }
                $totals['base'] = bcadd($totals['base'], $base, 2);
                $totals['addons'] = bcadd($totals['addons'], $addons, 2);
                $totals['materials'] = bcadd($totals['materials'], $materials, 2);
                $totals['special_services'] = bcadd($totals['special_services'], $special, 2);
                $totals['equipment'] = bcadd($totals['equipment'], $this->decimal($commercial['equipmentAmountSyp'] ?? '0.00'), 2);
                $totals['supervisor'] = bcadd($totals['supervisor'], $this->decimal($commercial['supervisorAmountSyp'] ?? '0.00'), 2);
                $totals['minimum_top_up'] = bcadd($totals['minimum_top_up'], $this->decimal($commercial['minimumTopUpSyp'] ?? '0.00'), 2);
                $totals['additional_worker_fee'] = bcadd($totals['additional_worker_fee'], $this->decimal($commercial['additionalWorkerFeeSyp'] ?? '0.00'), 2);
                $totals['travel'] = bcadd($totals['travel'], $this->decimal($commercial['travelAmountSyp'] ?? '0.00'), 2);
                $totals['discount'] = bcadd($totals['discount'], $this->decimal($commercial['discountAmountSyp'] ?? '0.00'), 2);
                $totals['total'] = bcadd($totals['total'], $this->decimal($commercial['totalAmountSyp'] ?? '0.00'), 2);
            }

            foreach ((array) ($snapshot['taskGroups'] ?? []) as $group) {
                if (! is_array($group)) {
                    continue;
                }
                $itemKey = (string) ($group['itemKey'] ?? '');
                $catalogItem = $catalogItems->get($itemKey);
                $sourceType = (string) ($catalogItem?->source_type ?? '');
                $measurement = is_array($group['roomMeasurement'] ?? null) ? $group['roomMeasurement'] : null;
                $isRoom = $sourceType === 'room' || $measurement !== null || str_starts_with($itemKey, 'room.');

                $mode = $group['cleaningMode'] ?? $measurement['cleaningMode'] ?? ($details['cleaning_mode'] ?? null);
                if (is_string($mode) && in_array($mode, ['regular', 'deep'], true)) {
                    $cleaningModesSeen[$mode] = true;
                }

                $dirtKey = is_string($measurement['dirtLevelKey'] ?? null) ? $measurement['dirtLevelKey'] : null;
                $dirtLabel = $dirtKey !== null ? $this->dirtLabel($dirtKey) : null;
                if ($dirtLabel !== null) {
                    $dirtinessSeen[$dirtLabel] = true;
                }

                $scopeKeys = is_array($measurement['scopeKeys'] ?? null) && $measurement['scopeKeys'] !== []
                    ? $measurement['scopeKeys']
                    : (filled($group['scopeKey'] ?? null) ? [(string) $group['scopeKey']] : []);
                $scopeLabels = $this->formatScopes($scopeKeys, $catalogItem);

                if ($isRoom) {
                    $sizeOrArea = $this->formatRoomSizeOrArea($group, $measurement, $catalogItem);
                    if ($measurement !== null && ($measurement['measurementMode'] ?? null) === 'oversize' && is_numeric($measurement['actualAreaSqm'] ?? null)) {
                        $measuredAreaSqm += (float) $measurement['actualAreaSqm'];
                    } elseif (($group['measurementMode'] ?? null) === 'sqm' && is_numeric($group['quantity'] ?? null)) {
                        $measuredAreaSqm += (float) $group['quantity'];
                    }

                    $rooms[] = [
                        'visit' => $visitLabel,
                        'name' => (string) ($group['label'] ?? $catalogItem?->label_ar ?? $itemKey),
                        'quantity' => $this->formatQuantity($group['quantity'] ?? '1', (string) ($group['measurementMode'] ?? 'count')),
                        'size_or_area' => $sizeOrArea,
                        'cleaning_mode' => $this->cleaningModeLabel(is_string($mode) ? $mode : null),
                        'dirtiness' => $dirtLabel ?? '—',
                        'scopes' => $scopeLabels,
                        'effort' => is_int($group['effortMinutes'] ?? null)
                            ? CleaningV3DisplayFormatter::duration($group['effortMinutes'])
                            : '—',
                        'price' => isset($group['estimatedBaseAmountSyp'])
                            ? $this->formatMoney($group['estimatedBaseAmountSyp'])
                            : '—',
                    ];
                } else {
                    if ($sourceType === 'material') {
                        $materialTaskItemKeys[$itemKey] = true;
                    }
                    $services[] = [
                        'visit' => $visitLabel,
                        'category' => match ($sourceType) {
                            'special_service' => 'خدمة إضافية',
                            'material' => 'مواد تنظيف',
                            'equipment' => 'معدات',
                            default => 'بند تنظيف',
                        },
                        'name' => (string) ($group['label'] ?? $catalogItem?->label_ar ?? $itemKey),
                        'quantity' => $this->formatQuantity($group['quantity'] ?? '1', (string) ($group['measurementMode'] ?? 'count')),
                        'cleaning_mode' => $this->cleaningModeLabel(is_string($mode) ? $mode : null),
                        'scopes' => $scopeLabels,
                        'price' => isset($group['estimatedBaseAmountSyp'])
                            ? $this->formatMoney($group['estimatedBaseAmountSyp'])
                            : '—',
                    ];
                }
            }

            // Include signed automatic/cost-only material requirements if not already listed as taskGroups.
            $materialLines = data_get($basis, 'materialRequirements.lines', []);
            if (is_array($materialLines) && $materialLines !== []) {
                $typeIds = array_values(array_unique(array_filter(array_map(
                    static fn ($line): int => is_array($line) ? (int) ($line['materialTypeId'] ?? 0) : 0,
                    $materialLines,
                ))));
                $types = $typeIds !== []
                    ? CleaningMaterialType::query()->with('unit')->whereIn('id', $typeIds)->get()->keyBy('id')
                    : collect();

                foreach ($materialLines as $line) {
                    if (! is_array($line)) {
                        continue;
                    }
                    $type = $types->get((int) ($line['materialTypeId'] ?? 0));
                    $unitLabel = $type?->unit?->symbol ?: ($type?->unit?->name ?: '');
                    $qty = $this->formatDecimalNumber($line['quantity'] ?? '0');
                    $services[] = [
                        'visit' => $visitLabel,
                        'category' => 'مواد تنظيف',
                        'name' => (string) ($type?->name ?? ('مادة #'.($line['materialTypeId'] ?? ''))),
                        'quantity' => trim($qty.' '.$unitLabel),
                        'cleaning_mode' => '—',
                        'scopes' => '—',
                        'price' => isset($line['totalPriceSyp'])
                            ? $this->formatMoney($line['totalPriceSyp'])
                            : '—',
                    ];
                }
            }

            foreach ((array) ($snapshot['equipmentRequests'] ?? []) as $equipment) {
                if (! is_array($equipment)) {
                    continue;
                }
                $qty = (int) ($equipment['quantity'] ?? 1);
                $unitPrice = is_numeric($equipment['unitPriceSyp'] ?? null) ? (string) $equipment['unitPriceSyp'] : null;
                $lineTotal = $unitPrice !== null ? bcmul($unitPrice, (string) max(1, $qty), 2) : null;
                $services[] = [
                    'visit' => $visitLabel,
                    'category' => 'معدات',
                    'name' => (string) ($equipment['label'] ?? $equipment['itemKey'] ?? 'معدة'),
                    'quantity' => (string) $qty,
                    'cleaning_mode' => '—',
                    'scopes' => '—',
                    'price' => $lineTotal !== null ? $this->formatMoney($lineTotal) : '—',
                ];
            }
        }

        // Inspect v3_answers for any property specs (such as floors, areas, dirtiness, custom answers)
        // and fall back for older V3 bookings that didn't store taskGroups.
        $answers = is_array($details['v3_answers'] ?? null) ? $details['v3_answers'] : [];
        $scopeSelections = is_array($details['v3_scope_selections'] ?? null) ? $details['v3_scope_selections'] : [];
        foreach ($answers as $key => $value) {
            if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === false || $value === []) {
                continue;
            }
            $catalogItem = $catalogItems->get((string) $key);
            $sourceType = (string) ($catalogItem?->source_type ?? '');
            $label = (string) ($catalogItem?->label_ar ?? $key);

            if ($rooms === [] && ($sourceType === 'room' || str_starts_with((string) $key, 'room.'))) {
                $roomScopes = is_array($scopeSelections[$key] ?? null) ? $scopeSelections[$key] : ['whole'];
                $rooms[] = [
                    'visit' => null,
                    'name' => $label,
                    'quantity' => $this->formatAnswerValue($value, $catalogItem),
                    'size_or_area' => $this->sizeLabel(is_string(data_get($catalogItem?->input_rules, 'materialRoomSize'))
                        ? (string) data_get($catalogItem?->input_rules, 'materialRoomSize') : null),
                    'cleaning_mode' => $this->cleaningModeLabel(is_string($details['cleaning_mode'] ?? null) ? $details['cleaning_mode'] : null),
                    'dirtiness' => '—',
                    'scopes' => $this->formatScopes($roomScopes, $catalogItem),
                    'effort' => '—',
                    'price' => '—',
                ];
                continue;
            }

            if ($services === [] && in_array($sourceType, ['special_service', 'material', 'equipment'], true)) {
                $services[] = [
                    'visit' => null,
                    'category' => match ($sourceType) {
                        'special_service' => 'خدمة إضافية',
                        'material' => 'مواد تنظيف',
                        'equipment' => 'معدات',
                        default => 'بند تنظيف',
                    },
                    'name' => $label,
                    'quantity' => $this->formatAnswerValue($value, $catalogItem),
                    'cleaning_mode' => $this->cleaningModeLabel(is_string($details['cleaning_mode'] ?? null) ? $details['cleaning_mode'] : null),
                    'scopes' => '—',
                    'price' => '—',
                ];
                continue;
            }

            if (! in_array($sourceType, ['room', 'special_service', 'material', 'equipment', 'event_type', 'hourly_worker'], true)) {
                $formatted = $this->formatAnswerValue($value, $catalogItem);
                if (str_contains(mb_strtolower((string) $key), 'dirt') || str_contains(mb_strtolower((string) $key), 'soil')) {
                    $mapped = is_string($value) ? $this->dirtLabel($value) : $formatted;
                    $dirtinessSeen[$mapped] = true;
                }
                if ($catalogItem?->measurement_mode === 'sqm' && is_numeric($value) && $measuredAreaSqm <= 0) {
                    $measuredAreaSqm += (float) $value;
                }
                $propertySpecs[] = [
                    'label' => $label,
                    'value' => $formatted,
                ];
            }
        }

        // Fall back to booking-level monetary columns when no commercialRow exists.
        if (! $hasCommercialRows) {
            $totals['base'] = $this->decimal($booking->getRawOriginal('base_price') ?? '0.00');
            $totals['addons'] = $this->decimal($booking->getRawOriginal('addons_total') ?? '0.00');
            $totals['special_services'] = $totals['addons'];
            $totals['travel'] = $this->decimal($booking->getRawOriginal('travel_fee') ?? '0.00');
            $totals['discount'] = $this->decimal($booking->getRawOriginal('discount_amount') ?? '0.00');
            $totals['total'] = $this->decimal($booking->getRawOriginal('total_price') ?? '0.00');
        }

        // Derive overall cleaning mode summary from room_mode_counts, taskGroups, and booking property_details.
        if (is_array($details['room_mode_counts'] ?? null)) {
            foreach ($details['room_mode_counts'] as $counts) {
                if (! is_array($counts)) {
                    continue;
                }
                if ((int) ($counts['regular'] ?? 0) > 0) {
                    $cleaningModesSeen['regular'] = true;
                }
                if ((int) ($counts['deep'] ?? 0) > 0) {
                    $cleaningModesSeen['deep'] = true;
                }
            }
        }
        if ($cleaningModesSeen === [] && is_string($details['cleaning_mode'] ?? null)
            && in_array($details['cleaning_mode'], ['regular', 'deep'], true)) {
            $cleaningModesSeen[$details['cleaning_mode']] = true;
        }

        $cleaningModeSummary = match (true) {
            $booking->isEventAssistanceBooking() => 'مساعدة مناسبة',
            $booking->property_type === 'hourly_worker' => 'عامل بالساعة',
            isset($cleaningModesSeen['regular'], $cleaningModesSeen['deep']) => 'مختلط (عادي وعميق)',
            isset($cleaningModesSeen['deep']) => 'تنظيف عميق',
            isset($cleaningModesSeen['regular']) => 'تنظيف عادي',
            default => '—',
        };

        $payment = OperationalCustomerPayment::cleaning($booking);
        $paymentMethod = match (true) {
            $booking->payment_checkout_id !== null || $payment['method'] === 'sham_cash' => 'شام كاش (دفع إلكتروني)',
            data_get($details, 'v3_payment_method') === 'cash_on_delivery' || $payment['method'] === 'cash_on_delivery' => 'الدفع عند التسليم (نقدي)',
            $payment['method'] === 'no_charge' => 'بدون مبلغ مستحق',
            default => 'دفع سابق / غير محدد',
        };
        $paymentMethodColor = match (true) {
            $booking->payment_checkout_id !== null || $payment['method'] === 'sham_cash' => 'info',
            data_get($details, 'v3_payment_method') === 'cash_on_delivery' || $payment['method'] === 'cash_on_delivery' => 'warning',
            default => 'gray',
        };
        $paymentStatusColor = match ($payment['status']) {
            'paid', 'cash_collected', 'no_charge' => 'success',
            'due_on_delivery', 'refund_pending', 'review_required' => 'warning',
            'refunded', 'partially_refunded' => 'info',
            default => 'gray',
        };

        $preferredIds = array_values(array_unique(array_filter(array_merge(
            $booking->preferred_worker_id !== null ? [(int) $booking->preferred_worker_id] : [],
            $booking->specificWorkerIds(),
            array_map('intval', (array) data_get($details, 'v3_preferred_worker_ids', [])),
        ), static fn (int $workerId): bool => $workerId > 0)));
        $excludedIds = array_values(array_unique(array_filter(
            array_map('intval', (array) data_get($details, 'v3_excluded_worker_ids', [])),
            static fn (int $workerId): bool => $workerId > 0,
        )));

        $allWorkerIds = array_values(array_unique([...$preferredIds, ...$excludedIds]));
        $workerMap = $allWorkerIds !== []
            ? Worker::query()->with('user:id,name')->whereIn('id', $allWorkerIds)->get()->keyBy('id')
            : collect();
        $resolveWorkerNames = static fn (array $ids): array => collect($ids)
            ->map(static function (int $workerId) use ($workerMap): ?string {
                $worker = $workerMap->get($workerId);

                return $worker?->user?->name ?: ($worker?->first_name ?: ('عامل #'.$workerId));
            })
            ->filter(static fn (?string $name): bool => filled($name))
            ->unique()
            ->values()
            ->all();

        $admissionHold = data_get($details, 'v3_admission_hold') === true;
        $admissionLabel = match (true) {
            $booking->status->value === 'cancelled' => 'ملغى',
            $admissionHold => 'بانتظار الاعتماد وبدء البحث عن العمال',
            default => 'تم الاعتماد التشغيلي',
        };
        $admissionColor = match (true) {
            $booking->status->value === 'cancelled' => 'danger',
            $admissionHold => 'warning',
            default => 'success',
        };

        $visits = $sessions->map(function ($visit): array {
            $statusValue = $visit->status instanceof CleaningBookingSessionStatus
                ? $visit->status->value
                : (string) $visit->status;

            return [
                'sequence' => sprintf('زيارة %d', (int) $visit->sequence),
                'date' => $visit->scheduled_date?->format('Y-m-d') ?? '—',
                'time' => $this->formatTime($visit->scheduled_time),
                'duration' => CleaningV3DisplayFormatter::duration((int) round((float) $visit->duration_hours * 60)),
                'workers' => (string) $visit->requiredWorkerCount(),
                'supervision' => $visit->supervision_mode === 'supervisor' ? 'فريق بإشراف مشرف' : 'بدون مشرف',
                'status' => CleaningV3DisplayFormatter::state($statusValue),
                'total' => $this->formatMoney($visit->getRawOriginal('total_price')),
            ];
        })->all();

        $lat = $booking->address_latitude !== null ? (string) $booking->address_latitude : null;
        $lng = $booking->address_longitude !== null ? (string) $booking->address_longitude : null;
        $hasCoords = $lat !== null && $lng !== null;

        $firstEvent = $sessions->first()?->pricing_snapshot['event'] ?? null;

        return $this->cache[$cacheKey] = [
            'admission' => [
                'on_hold' => $admissionHold,
                'label' => $admissionLabel,
                'color' => $admissionColor,
            ],
            'address' => [
                'location_name' => $this->nonEmpty(data_get($details, 'location_name')) ?? $this->nonEmpty($userAddress?->label),
                'city' => $this->nonEmpty($userAddress?->city),
                'neighborhood' => $this->nonEmpty($booking->neighborhood_name) ?? $this->nonEmpty($userAddress?->neighborhood),
                'street' => $this->nonEmpty(data_get($details, 'address')) ?? $this->nonEmpty($userAddress?->street),
                'building' => $this->nonEmpty($userAddress?->building),
                'floor' => $this->nonEmpty($userAddress?->floor),
                'details' => $this->nonEmpty(data_get($details, 'address_details')) ?? $this->nonEmpty($userAddress?->directions),
                'mobile' => $this->nonEmpty($userAddress?->mobile),
                'coordinates' => $hasCoords ? $lat.', '.$lng : null,
                'map_url' => $hasCoords ? sprintf('https://www.google.com/maps?q=%s,%s', $lat, $lng) : null,
            ],
            'property' => [
                'label' => $this->nonEmpty(data_get($details, 'v3_property_label')),
                'cleaning_mode' => $cleaningModeSummary,
                'dirtiness' => $dirtinessSeen !== [] ? implode('، ', array_keys($dirtinessSeen)) : '—',
                'has_dirtiness' => $dirtinessSeen !== [],
                'measured_area' => $measuredAreaSqm > 0
                    ? $this->formatDecimalNumber((string) round($measuredAreaSqm, 2)).' م²'
                    : ($booking->estimated_sqm !== null && (float) $booking->estimated_sqm > 0
                        ? number_format((int) round((float) $booking->estimated_sqm)).' م²'
                        : 'حسب الغرف المختارة'),
                'gender_preference' => match ($booking->gender_preference?->value ?? (string) $booking->gender_preference) {
                    'male' => 'ذكور فقط',
                    'female' => 'إناث فقط',
                    'any' => 'أي جنس',
                    default => 'غير محدد',
                },
                'supervision' => ($booking->isSupervisedTeam() || $sessions->contains('supervision_mode', 'supervisor'))
                    ? 'فريق بإشراف مشرف'
                    : 'تنفيذ مباشر (بدون مشرف)',
                'notes' => $this->nonEmpty(data_get($details, 'notes')),
                'schedule_mode' => data_get($details, 'schedule.mode') === 'recurring' ? 'دوري / متكرر' : 'زيارة واحدة',
            ],
            'event' => is_array($firstEvent) ? [
                'service_type' => ($firstEvent['serviceType'] ?? null) === 'hourly_worker' ? 'عامل بالساعة' : 'مساعدة مناسبة',
                'label' => $this->nonEmpty($firstEvent['label'] ?? null) ?? $this->nonEmpty($catalogItems->get((string) ($firstEvent['eventItemKey'] ?? ''))?->label_ar),
                'hours' => isset($firstEvent['hours']) ? (string) $firstEvent['hours'] : null,
            ] : null,
            'property_specs' => $propertySpecs,
            'rooms' => $rooms,
            'services' => $services,
            'visits' => $visits,
            'workers' => [
                'preferred' => $resolveWorkerNames($preferredIds),
                'excluded' => $resolveWorkerNames($excludedIds),
            ],
            'pricing' => [
                'base' => $this->formatMoney($totals['base']),
                'special_services' => $this->formatMoney($totals['special_services']),
                'has_special_services' => bccomp($totals['special_services'], '0.00', 2) > 0,
                'materials' => $this->formatMoney($totals['materials']),
                'has_materials' => bccomp($totals['materials'], '0.00', 2) > 0,
                'equipment' => $this->formatMoney($totals['equipment']),
                'has_equipment' => bccomp($totals['equipment'], '0.00', 2) > 0,
                'supervisor' => $this->formatMoney($totals['supervisor']),
                'has_supervisor' => bccomp($totals['supervisor'], '0.00', 2) > 0,
                'minimum_top_up' => $this->formatMoney($totals['minimum_top_up']),
                'has_minimum_top_up' => bccomp($totals['minimum_top_up'], '0.00', 2) > 0,
                'additional_worker_fee' => $this->formatMoney($totals['additional_worker_fee']),
                'has_additional_worker_fee' => bccomp($totals['additional_worker_fee'], '0.00', 2) > 0,
                'travel' => $this->formatMoney($totals['travel']),
                'discount' => $this->formatMoney($totals['discount']),
                'has_discount' => bccomp($totals['discount'], '0.00', 2) > 0,
                'coupon_code' => $this->nonEmpty($booking->platform_coupon_code),
                'total' => $this->formatMoney($totals['total']),
            ],
            'payment' => [
                'method_label' => $paymentMethod,
                'method_color' => $paymentMethodColor,
                'status_label' => (string) ($payment['labelAr'] ?? '—'),
                'status_color' => $paymentStatusColor,
            ],
        ];
    }

    private function dirtLabel(string $key): string
    {
        if ($this->dirtLabels === null) {
            $this->dirtLabels = CleaningDirtinessLevel::query()->pluck('name', 'slug')->all();
        }

        return $this->dirtLabels[$key]
            ?? self::FALLBACK_DIRT_LABELS[mb_strtolower($key)]
            ?? $key;
    }

    /** @param array<int, mixed> $scopeKeys */
    private function formatScopes(array $scopeKeys, ?CleaningV3CatalogItem $catalogItem): string
    {
        $configured = is_array($catalogItem?->input_rules['scopeLabels'] ?? null)
            ? $catalogItem->input_rules['scopeLabels']
            : [];
        $labels = [];
        foreach ($scopeKeys as $scopeKey) {
            if (! is_string($scopeKey) || trim($scopeKey) === '') {
                continue;
            }
            $labels[] = $configured[$scopeKey] ?? self::SCOPE_LABELS[$scopeKey] ?? $scopeKey;
        }
        $labels = array_values(array_unique($labels));

        return $labels !== [] ? implode('، ', $labels) : '—';
    }

    /** @param array<string, mixed> $group @param array<string, mixed>|null $measurement */
    private function formatRoomSizeOrArea(array $group, ?array $measurement, ?CleaningV3CatalogItem $catalogItem): string
    {
        if ($measurement !== null) {
            if (($measurement['measurementMode'] ?? null) === 'oversize' && filled($measurement['actualAreaSqm'] ?? null)) {
                return $this->formatDecimalNumber((string) $measurement['actualAreaSqm']).' م²';
            }
            if (is_string($measurement['sizeKey'] ?? null)) {
                return $this->sizeLabel($measurement['sizeKey']);
            }
        }
        if (($group['measurementMode'] ?? null) === 'sqm' && filled($group['quantity'] ?? null)) {
            return $this->formatDecimalNumber((string) $group['quantity']).' م²';
        }
        $catalogSize = data_get($catalogItem?->input_rules, 'materialRoomSize');
        if (is_string($catalogSize) && $catalogSize !== '') {
            return $this->sizeLabel($catalogSize);
        }

        return '—';
    }

    private function sizeLabel(?string $size): string
    {
        return match ($size) {
            'small' => 'صغيرة',
            'medium' => 'متوسطة',
            'large' => 'كبيرة',
            null, '' => '—',
            default => $size,
        };
    }

    private function cleaningModeLabel(?string $mode): string
    {
        return match ($mode) {
            'deep' => 'تنظيف عميق',
            'regular' => 'تنظيف عادي',
            default => '—',
        };
    }

    private function formatQuantity(mixed $value, string $mode): string
    {
        $number = $this->formatDecimalNumber((string) $value);

        return match ($mode) {
            'sqm' => $number.' م²',
            'linear_meter' => $number.' م',
            'hour' => $number.' ساعة',
            default => $number,
        };
    }

    private function formatAnswerValue(mixed $value, ?CleaningV3CatalogItem $catalogItem): string
    {
        if (is_bool($value)) {
            return $value ? 'نعم' : 'لا';
        }
        if (is_array($value)) {
            $parts = array_map(fn ($entry): string => $this->formatAnswerValue($entry, $catalogItem), $value);

            return implode('، ', array_filter($parts, static fn (string $part): bool => $part !== ''));
        }
        $raw = (string) $value;
        if ($catalogItem !== null && $catalogItem->relationLoaded('presets') && $catalogItem->presets->isNotEmpty()) {
            $preset = $catalogItem->presets->firstWhere('preset_key', $raw);
            if ($preset !== null && filled($preset->label_ar)) {
                return (string) $preset->label_ar;
            }
        }
        if (is_numeric($value)) {
            return $this->formatQuantity($raw, (string) ($catalogItem?->measurement_mode ?? 'count'));
        }

        return $raw;
    }

    private function formatMoney(mixed $amount): string
    {
        if ($amount === null || ! is_numeric($amount)) {
            return '—';
        }
        $normalized = bcadd((string) $amount, '0', 2);
        [$whole, $fraction] = explode('.', $normalized, 2);
        $formattedWhole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;

        return $fraction === '00'
            ? $formattedWhole.' ل.س'
            : $formattedWhole.'.'.$fraction.' ل.س';
    }

    private function formatDecimalNumber(string $value): string
    {
        if (! is_numeric($value)) {
            return $value;
        }
        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private function decimal(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '0.00';
        }

        return bcadd((string) $value, '0', 2);
    }

    private function nonEmpty(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function formatTime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        try {
            return Carbon::parse((string) $value)->format('h:i A');
        } catch (Throwable) {
            return (string) $value;
        }
    }
}
