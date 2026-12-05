<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Delivery\Enums\DeliveryDriverAvailabilityStatus;
use Illuminate\Support\Facades\Validator;
use Modules\Delivery\Enums\DeliverySuspensionReason;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;

final class DriverManagementService
{
    public function updateAvailability(DeliveryDriver $driver, string $requested): DeliveryDriver
    {
        if (DeliveryDriverAvailabilityStatus::tryFrom($requested) === null) {
            throw new InvalidArgumentException('Invalid availability status.');
        }

        return DB::transaction(function () use ($driver, $requested): DeliveryDriver {
            $driver = DeliveryDriver::query()->lockForUpdate()->findOrFail($driver->id);
            if (! $driver->is_active || ! $driver->user?->is_active || $driver->is_suspended
                || \Modules\Delivery\Support\DeliveryWorkEligibility::lockCompanyForNewWork((int) $driver->company_id) === null) {
                throw new InvalidArgumentException('Driver is not eligible to change availability.');
            }

            $active = $driver->orders()->activeAssignment()->lockForUpdate()->first(['id']) !== null;
            if ($active) {
                $requested = DeliveryDriverAvailabilityStatus::Busy->value;
            } elseif ($requested === DeliveryDriverAvailabilityStatus::Busy->value) {
                throw new InvalidArgumentException('Busy availability requires an active delivery.');
            }
            $driver->forceFill(['availability_status' => $requested])->save();

            return $driver;
        }, 3);
    }

    /** Called inside the order transition transaction, after assignment becomes terminal. */
    public function releaseAfterDelivery(int $driverId): void
    {
        $driver = DeliveryDriver::query()->lockForUpdate()->findOrFail($driverId);
        if ($driver->orders()->activeAssignment()->lockForUpdate()->first(['id']) !== null) {
            return;
        }
        if ($driver->availability_status !== DeliveryDriverAvailabilityStatus::Busy->value) {
            return;
        }
        $company = $driver->company()->first();
        $driver->forceFill(['availability_status' => $driver->is_active && ! $driver->is_suspended && \Modules\Delivery\Support\DeliveryWorkEligibility::mayReceiveWork($company)
            ? DeliveryDriverAvailabilityStatus::Available->value
            : DeliveryDriverAvailabilityStatus::Offline->value])->save();
    }

    public function suspend(DeliveryDriver $driver, string $reason, ?DateTimeInterface $until = null): DeliveryDriver
    {
        return DB::transaction(function () use ($driver, $reason, $until): DeliveryDriver {
            return $this->suspendLocked(DeliveryDriver::query()->lockForUpdate()->findOrFail($driver->id), $reason, $until);
        }, 3);
    }

    private function suspendLocked(DeliveryDriver $driver, string $reason, ?DateTimeInterface $until): DeliveryDriver
    {
        if ($driver->is_suspended) {
            throw new InvalidArgumentException('السائق موقوف بالفعل.');
        }

        $this->assertNoActiveOrder($driver);
        if ($until !== null && $until <= now()) {
            throw new InvalidArgumentException('Suspension end time must be in the future.');
        }
        if ($reason === DeliverySuspensionReason::Financial->value) {
            throw new InvalidArgumentException('Financial suspension is managed by the financial service.');
        }

        $driver->forceFill([
            'is_suspended' => true,
            'suspension_reason' => $reason,
            'suspended_until' => $until,
            'availability_status' => DeliveryDriverAvailabilityStatus::Offline->value,
        ])->save();

        $this->auditDriverChange($driver, 'driver_suspended');

        return $driver->fresh();
    }

    public function unsuspend(DeliveryDriver $driver): DeliveryDriver
    {
        return DB::transaction(function () use ($driver): DeliveryDriver {
            return $this->unsuspendLocked(DeliveryDriver::query()->lockForUpdate()->findOrFail($driver->id));
        }, 3);
    }

    private function unsuspendLocked(DeliveryDriver $driver): DeliveryDriver
    {
        if (! $driver->is_suspended) {
            throw new InvalidArgumentException('السائق غير موقوف.');
        }

        if ($driver->suspension_reason === DeliverySuspensionReason::Financial->value) {
            throw new InvalidArgumentException('لا يمكن إزالة الإيقاف المالي إلا بعد انخفاض رصيد الشركة عن الحد المسموح.');
        }

        $attributes = [
            'is_suspended' => false,
            'suspension_reason' => null,
            'suspended_until' => null,
        ];

        if ($driver->is_active) {
            $attributes['availability_status'] = DeliveryDriverAvailabilityStatus::Offline->value;
        }

        $driver->forceFill($attributes)->save();

        $this->auditDriverChange($driver, 'driver_unsuspended');

        return $driver->fresh();
    }

    public function activate(DeliveryDriver $driver): DeliveryDriver
    {
        return DB::transaction(function () use ($driver): DeliveryDriver {
            return $this->activateLocked(DeliveryDriver::query()->lockForUpdate()->findOrFail($driver->id));
        }, 3);
    }

    private function activateLocked(DeliveryDriver $driver): DeliveryDriver
    {
        if ($driver->is_active) {
            throw new InvalidArgumentException('السائق نشط بالفعل.');
        }

        $driver->forceFill([
            'is_active' => true,
            'availability_status' => DeliveryDriverAvailabilityStatus::Offline->value,
        ])->save();

        $this->auditDriverChange($driver, 'driver_activated');

        return $driver->fresh();
    }

    public function deactivate(DeliveryDriver $driver): DeliveryDriver
    {
        return DB::transaction(function () use ($driver): DeliveryDriver {
            return $this->deactivateLocked(DeliveryDriver::query()->lockForUpdate()->findOrFail($driver->id));
        }, 3);
    }

    private function deactivateLocked(DeliveryDriver $driver): DeliveryDriver
    {
        if (! $driver->is_active) {
            throw new InvalidArgumentException('السائق غير نشط بالفعل.');
        }

        $this->assertNoActiveOrder($driver);

        $driver->forceFill([
            'is_active' => false,
            'availability_status' => DeliveryDriverAvailabilityStatus::Offline->value,
        ])->save();

        $this->auditDriverChange($driver, 'driver_deactivated');

        return $driver->fresh();
    }

    private function auditDriverChange(DeliveryDriver $driver, string $action): void
    {
        activity('delivery_company')->causedBy(auth()->user())->performedOn($driver)
            ->withProperties(['company_id' => $driver->company_id, 'changed_fields' => array_keys($driver->getChanges()), 'reason' => $driver->suspension_reason])->log($action);
    }

    private function assertNoActiveOrder(DeliveryDriver $driver): void
    {
        $hasActiveOrder = DeliveryOrder::query()
            ->where('driver_id', $driver->id)
            ->activeAssignment()
            ->lockForUpdate()
            ->first(['id']) !== null;

        if ($hasActiveOrder) {
            throw new InvalidArgumentException('لا يمكن إيقاف أو تعطيل السائق أثناء وجود طلب توصيل نشط.');
        }
    }

    public function updateProfile(DeliveryDriver $driver, array $data): DeliveryDriver
    {
        $attributes = Validator::make($data, [
            'first_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'vehicle_type' => ['nullable', 'string', 'max:100'],
            'plate_number' => ['nullable', 'string', 'max:50'],
        ])->validate();

        return DB::transaction(function () use ($driver, $attributes): DeliveryDriver {
            $locked = DeliveryDriver::query()->lockForUpdate()->findOrFail($driver->id);
            $locked->fill($attributes)->save();
            activity('delivery_company')->causedBy(auth()->user())->performedOn($locked)
                ->withProperties(['company_id' => $locked->company_id, 'changed_fields' => array_keys($locked->getChanges())])->log('driver_profile_updated');

            return $locked;
        }, 3);
    }
}
