<?php

declare(strict_types=1);

namespace Modules\Delivery\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Delivery\Models\DeliveryDriver;

final class DeliveryDriverResource extends JsonResource
{
    public function __construct($resource, private readonly bool $includeLiveData = true, private readonly bool $verifiedSelf = false)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        /** @var DeliveryDriver $driver */
        $driver = $this->resource;

        return [
            'id' => $this->id,
            'userId' => $this->user_id,
            'companyId' => $this->company_id,
            'firstName' => $this->first_name,
            'displayName' => $driver->relationLoaded('user') && $driver->user ? $driver->user->name : $this->first_name,
            'phone' => $this->includeLiveData ? $this->phone : null,
            'vehicleType' => $this->vehicle_type,
            'plateNumber' => $this->plate_number,
            'availabilityStatus' => $this->includeLiveData ? $this->availability_status : null,
            'isActive' => $this->includeLiveData ? $this->is_active : null,
            'isSuspended' => $this->includeLiveData ? $this->is_suspended : null,
            'completionOnly' => $this->includeLiveData
                && ($this->verifiedSelf || (int) $request->user()?->id === (int) $driver->user_id)
                && \Modules\Delivery\Support\DeliveryWorkEligibility::completionOnly($driver),
            'trustScore' => $this->includeLiveData ? $this->trust_score : null,
            'openDisputesCount' => $this->includeLiveData ? $this->open_disputes_count : null,
            'lastSeenAt' => $this->includeLiveData ? $this->last_seen_at?->toIso8601String() : null,
            'latestLocation' => $this->includeLiveData && $driver->relationLoaded('latestLocation') && $driver->latestLocation ? [
                'id' => $driver->latestLocation->id,
                'driverId' => $driver->latestLocation->driver_id,
                'latitude' => (float) $driver->latestLocation->latitude,
                'longitude' => (float) $driver->latestLocation->longitude,
                'accuracy' => $driver->latestLocation->accuracy ? (float) $driver->latestLocation->accuracy : null,
                'speed' => $driver->latestLocation->speed ? (float) $driver->latestLocation->speed : null,
                'heading' => $driver->latestLocation->heading ? (float) $driver->latestLocation->heading : null,
                'recordedAt' => $driver->latestLocation->recorded_at?->toIso8601String(),
            ] : null,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
