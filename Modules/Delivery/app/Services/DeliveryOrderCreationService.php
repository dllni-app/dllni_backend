<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use Illuminate\Validation\ValidationException;
use Modules\Delivery\Enums\DeliveryDriverAvailabilityStatus;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryDriverLocation;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Restaurant;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmStore;
use Modules\User\Models\UserAddress;

final class DeliveryOrderCreationService
{
    public const SOURCE_RESTAURANT_ORDER = 'restaurant_order';

    public const SOURCE_SUPERMARKET_ORDER = 'supermarket_order';

    public function __construct(
        private readonly DeliveryOrderService $deliveryOrders,
        private readonly DriverLocationService $locationService,
    ) {}

    public function createForRestaurantOrder(Order $order): DeliveryOrder
    {
        $existing = $this->findForRestaurantOrder($order);
        if ($existing instanceof DeliveryOrder) {
            return $existing;
        }

        $order->loadMissing(['user', 'restaurant', 'userAddress']);

        if (! $order->restaurant instanceof Restaurant) {
            throw ValidationException::withMessages(['restaurant' => ['Cannot create delivery order without a linked restaurant.']]);
        }
        if (! $order->userAddress instanceof UserAddress || (int) $order->userAddress->user_id !== (int) $order->user_id) {
            throw ValidationException::withMessages(['addressId' => ['Please choose a valid delivery address.']]);
        }

        $pickupLatitude = $this->requiredCoordinate($order->restaurant->latitude, 'pickupLatitude');
        $pickupLongitude = $this->requiredCoordinate($order->restaurant->longitude, 'pickupLongitude');
        $dropoffLatitude = $this->requiredCoordinate($order->userAddress->latitude, 'dropoffLatitude');
        $dropoffLongitude = $this->requiredCoordinate($order->userAddress->longitude, 'dropoffLongitude');

        return $this->deliveryOrders->create(
            company: $this->resolveCompany($pickupLatitude, $pickupLongitude),
            payload: [
                'customerName' => (string) ($order->user?->name ?? 'Dllni Customer'),
                'customerPhone' => $order->userAddress->mobile ?? $order->user?->phone,
                'customerNotes' => $order->special_instructions,
                'pickupAddress' => $this->merchantAddress(address: $order->restaurant->address, city: $order->restaurant->city, area: $order->restaurant->district, fallback: $order->restaurant->name),
                'pickupLatitude' => $pickupLatitude,
                'pickupLongitude' => $pickupLongitude,
                'dropoffAddress' => $this->userAddressText($order->userAddress),
                'dropoffLatitude' => $dropoffLatitude,
                'dropoffLongitude' => $dropoffLongitude,
                'currency' => 'SYP',
                'sourceType' => self::SOURCE_RESTAURANT_ORDER,
                'sourceId' => (int) $order->id,
                'dispatchImmediately' => false,
            ],
            createdByUserId: (int) $order->user_id,
        );
    }

    public function createForSupermarketOrder(SmOrder $order, UserAddress $address): DeliveryOrder
    {
        $existing = $this->findForSupermarketOrder($order);
        if ($existing instanceof DeliveryOrder) {
            return $existing;
        }

        $order->loadMissing(['customer', 'store']);

        if (! $order->store instanceof SmStore) {
            throw ValidationException::withMessages(['store' => ['Cannot create delivery order without a linked supermarket store.']]);
        }
        if ((int) $address->user_id !== (int) $order->customer_id) {
            throw ValidationException::withMessages(['addressId' => ['The selected address does not belong to the customer.']]);
        }

        $pickupLatitude = $this->requiredCoordinate($order->store->latitude, 'pickupLatitude');
        $pickupLongitude = $this->requiredCoordinate($order->store->longitude, 'pickupLongitude');
        $dropoffLatitude = $this->requiredCoordinate($address->latitude, 'dropoffLatitude');
        $dropoffLongitude = $this->requiredCoordinate($address->longitude, 'dropoffLongitude');

        return $this->deliveryOrders->create(
            company: $this->resolveCompany($pickupLatitude, $pickupLongitude),
            payload: [
                'customerName' => (string) ($order->customer?->name ?? 'Dllni Customer'),
                'customerPhone' => $address->mobile ?? $order->customer?->phone,
                'customerNotes' => $order->special_instructions,
                'pickupAddress' => $this->merchantAddress(address: $order->store->address, city: $order->store->city, area: $order->store->neighborhood, fallback: $order->store->name),
                'pickupLatitude' => $pickupLatitude,
                'pickupLongitude' => $pickupLongitude,
                'dropoffAddress' => $this->userAddressText($address),
                'dropoffLatitude' => $dropoffLatitude,
                'dropoffLongitude' => $dropoffLongitude,
                'currency' => 'SYP',
                'sourceType' => self::SOURCE_SUPERMARKET_ORDER,
                'sourceId' => (int) $order->id,
                'dispatchImmediately' => false,
            ],
            createdByUserId: (int) $order->customer_id,
        );
    }

    public function findForRestaurantOrder(Order $order): ?DeliveryOrder
    {
        return $this->findForSource(self::SOURCE_RESTAURANT_ORDER, (int) $order->id);
    }

    public function findForSupermarketOrder(SmOrder $order): ?DeliveryOrder
    {
        return $this->findForSource(self::SOURCE_SUPERMARKET_ORDER, (int) $order->id);
    }

    public function findForSource(string $sourceType, int $sourceId): ?DeliveryOrder
    {
        return DeliveryOrder::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->first();
    }

    private function resolveCompany(float $pickupLatitude, float $pickupLongitude): DeliveryCompany
    {
        $companies = DeliveryCompany::query()
            ->where('is_active', true)
            ->where('is_suspended', false)
            ->withCount([
                'drivers as available_drivers_count' => static fn ($query) => $query
                    ->where('is_active', true)
                    ->where('is_suspended', false)
                    ->whereHas('user', fn ($user) => $user->where('is_active', true))
                    ->where('availability_status', DeliveryDriverAvailabilityStatus::Available->value)
                    ->whereDoesntHave('orders', fn ($orders) => $orders->activeAssignment()),
                'drivers as active_drivers_count' => static fn ($query) => $query
                    ->where('is_active', true)
                    ->where('is_suspended', false),
            ])
            ->get();

        $eligibleCompanies = $companies
            ->filter(fn (DeliveryCompany $candidate) => \Modules\Delivery\Support\DeliveryWorkEligibility::mayReceiveWork($candidate));

        // Rank companies by their closest eligible courier with a fresh location,
        // not the company's office. Preserve the existing fallback when GPS is unavailable.
        $staleCutoff = now()->subMinutes((int) config('delivery.dispatch.stale_location_minutes', 5));
        $driverDistances = [];
        $drivers = DeliveryDriver::query()
            ->whereIn('company_id', $eligibleCompanies->modelKeys())
            ->where('is_active', true)
            ->where('is_suspended', false)
            ->whereHas('user', fn ($user) => $user->where('is_active', true))
            ->where('availability_status', DeliveryDriverAvailabilityStatus::Available->value)
            ->where('last_seen_at', '>=', $staleCutoff)
            ->whereDoesntHave('orders', fn ($orders) => $orders->activeAssignment())
            ->with('latestLocation')
            ->get();

        foreach ($drivers as $driver) {
            $location = $driver->latestLocation;
            if (! $location instanceof DeliveryDriverLocation || $location->recorded_at === null
                || $location->recorded_at->lt($staleCutoff)) {
                continue;
            }

            $distance = $this->locationService->calculateHaversineDistance(
                (float) $location->latitude,
                (float) $location->longitude,
                $pickupLatitude,
                $pickupLongitude,
            );
            $companyId = (int) $driver->company_id;
            $driverDistances[$companyId] = min($driverDistances[$companyId] ?? PHP_FLOAT_MAX, $distance);
        }

        $company = $eligibleCompanies
            ->sort(function (DeliveryCompany $left, DeliveryCompany $right) use ($pickupLatitude, $pickupLongitude, $driverDistances): int {
                $leftTier = $this->companyAvailabilityTier($left);
                $rightTier = $this->companyAvailabilityTier($right);

                if ($leftTier !== $rightTier) {
                    return $leftTier <=> $rightTier;
                }

                $driverDistanceComparison = ($driverDistances[(int) $left->id] ?? PHP_FLOAT_MAX)
                    <=> ($driverDistances[(int) $right->id] ?? PHP_FLOAT_MAX);
                if ($driverDistanceComparison !== 0) {
                    return $driverDistanceComparison;
                }

                $leftDistance = $this->companyDistanceFromPickup($left, $pickupLatitude, $pickupLongitude);
                $rightDistance = $this->companyDistanceFromPickup($right, $pickupLatitude, $pickupLongitude);
                $distanceComparison = $leftDistance <=> $rightDistance;

                if ($distanceComparison !== 0) {
                    return $distanceComparison;
                }

                $availableComparison = ((int) $right->available_drivers_count) <=> ((int) $left->available_drivers_count);
                if ($availableComparison !== 0) {
                    return $availableComparison;
                }

                $activeComparison = ((int) $right->active_drivers_count) <=> ((int) $left->active_drivers_count);

                return $activeComparison !== 0
                    ? $activeComparison
                    : ((int) $left->id <=> (int) $right->id);
            })
            ->first();

        if (! $company instanceof DeliveryCompany) {
            throw ValidationException::withMessages(['delivery' => ['No delivery company is available right now.']]);
        }

        return $company;
    }

    private function companyAvailabilityTier(DeliveryCompany $company): int
    {
        if ((int) $company->available_drivers_count > 0) {
            return 0;
        }

        return (int) $company->active_drivers_count > 0 ? 1 : 2;
    }

    private function companyDistanceFromPickup(
        DeliveryCompany $company,
        float $pickupLatitude,
        float $pickupLongitude,
    ): float {
        if ($company->latitude === null || $company->longitude === null) {
            return PHP_FLOAT_MAX;
        }

        return $this->locationService->calculateHaversineDistance(
            (float) $company->latitude,
            (float) $company->longitude,
            $pickupLatitude,
            $pickupLongitude,
        );
    }

    private function requiredCoordinate(mixed $value, string $field): float
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            throw ValidationException::withMessages([
                'delivery' => ['Cannot create delivery order without pickup and dropoff coordinates.'],
                $field => ['Missing delivery coordinate.'],
            ]);
        }

        return (float) $value;
    }

    private function merchantAddress(?string $address, ?string $city, ?string $area, ?string $fallback): string
    {
        $parts = array_values(array_filter([$fallback, $city, $area, $address], fn (?string $value): bool => is_string($value) && mb_trim($value) !== ''));

        return implode(' - ', $parts) ?: 'Pickup point';
    }

    private function userAddressText(UserAddress $address): string
    {
        $parts = array_values(array_filter([$address->label, $address->city, $address->neighborhood, $address->street, $address->building, $address->floor, $address->directions], fn (?string $value): bool => is_string($value) && mb_trim($value) !== ''));

        return implode(' - ', $parts) ?: 'Customer address';
    }
}
