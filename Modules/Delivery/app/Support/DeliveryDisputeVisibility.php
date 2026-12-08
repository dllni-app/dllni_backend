<?php

declare(strict_types=1);

namespace Modules\Delivery\Support;

use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;

/**
 * Read compatibility only. A historical assignment proves access to a record,
 * not fault or authority to apply a penalty. Do not write incident attribution
 * or expose an ambiguous complaint to the order's replacement driver.
 */
final class DeliveryDisputeVisibility
{
    public static function forDriver(Builder $query, DeliveryDriver $driver): Builder
    {
        return $query->where('booking_type', 'delivery_order')
            ->where(function (Builder $scope) use ($driver): void {
                $scope->where('delivery_incident_driver_id', $driver->id)
                    ->orWhere(function (Builder $legacy) use ($driver): void {
                        $legacy->whereNull('delivery_incident_driver_id')
                            ->whereNull('delivery_incident_company_id')
                            ->whereNull('delivery_incident_assignment_id')
                            ->whereNotNull('disputes.created_at')
                            ->whereDoesntHave('trustLogs', fn (Builder $logs) => $logs->where('driver_id', '!=', $driver->id))
                            ->whereHasMorph('booking', [DeliveryOrder::class], fn (Builder $order) => $order
                                ->where('company_id', $driver->company_id)
                                ->where(fn (Builder $assignment) => $assignment->whereNull('driver_id')->orWhere('driver_id', $driver->id))
                                ->whereHas('assignmentAttempts', fn (Builder $attempt) => $attempt
                                    ->where('status', 'accepted')->where('driver_id', $driver->id)
                                    ->whereNotNull('responded_at')->whereColumn('responded_at', '<=', 'disputes.created_at'))
                                ->whereHas('assignmentAttempts', fn (Builder $attempt) => $attempt->where('status', 'accepted'), '=', 1)
                                ->whereDoesntHave('events', fn (Builder $events) => $events->where('payload->action', 'RECOVER_ASSIGNMENT')));
                    });
            });
    }
}
