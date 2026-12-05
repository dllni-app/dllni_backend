<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\SystemAlertStatus;
use App\Models\SystemAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Support\DeliveryOperationalAttention;

final class DeliverySystemAlertGenerator
{
    public function handle(): int
    {
        $rules = [
            [AlertType::DeliveryDispatchExhausted, fn (Builder $q) => $q->whereNull('driver_id')->where('status', 'stopped')],
            [AlertType::StaleDriverLocation, fn (Builder $q) => DeliveryOperationalAttention::staleAssignment($q)],
            [AlertType::ReadyPickupOverdue, fn (Builder $q) => $q->whereIn('status', ['waiting_merchant_ready', 'searching_for_driver', 'dispatching', 'offered', 'accepted', 'in_progress'])->whereNull('merchant_ready_at')->where('estimated_ready_at', '<', now())],
            [AlertType::StalledProgress, fn (Builder $q) => $q->where(fn (Builder $condition) => $condition->where(fn ($expired) => DeliveryOperationalAttention::expiredOffer($expired))->orWhere(fn ($unsafe) => DeliveryOperationalAttention::unsafeCustody($unsafe)))],
        ];
        $created = 0;
        foreach ($rules as [$type, $rule]) {
            $matching = $rule(DeliveryOrder::query());
            $matching->select('id')->chunkById(100, function ($rows) use ($type, $rule, &$created): void {
                foreach ($rows as $row) {
                    $created += DB::transaction(function () use ($row, $type, $rule): int {
                        // Serialize creation against the order and recheck the condition.
                        $order = DeliveryOrder::query()->lockForUpdate()->find($row->id);
                        if (! $order || ! $rule(DeliveryOrder::query()->whereKey($order->id))->exists()) {
                            return 0;
                        }
                        $active = SystemAlert::query()->where('booking_type', 'delivery_order')->where('booking_id', $order->id)
                            ->where('alert_type', $type->value)->whereIn('status', ['new', 'acknowledged'])->lockForUpdate()->first();
                        if ($active !== null) {
                            return 0;
                        }
                        SystemAlert::query()->create([
                            'booking_type' => 'delivery_order', 'booking_id' => $order->id, 'alert_type' => $type->value,
                            'severity' => AlertSeverity::High->value, 'status' => SystemAlertStatus::New->value,
                            'payload' => ['generated_by' => 'delivery_operations', 'order_number' => $order->order_number, 'driver_id' => $order->driver_id, 'dispatch_wave' => $order->dispatch_wave, 'message' => $type->label()],
                        ]);
                        return 1;
                    }, 3);
                }
            });
            // Automatic resolution applies only to delivery-owned derived alerts,
            // not disputes/SOS or platform governance decisions.
            SystemAlert::query()->where('booking_type', 'delivery_order')->where('alert_type', $type->value)
                ->when(! in_array($type, [AlertType::DeliveryDispatchExhausted, AlertType::StaleDriverLocation], true), fn ($query) => $query->where('payload->generated_by', 'delivery_operations'))
                ->whereIn('status', ['new', 'acknowledged'])->whereNotIn('booking_id', $rule(DeliveryOrder::query())->select('id'))
                ->update(['status' => 'resolved', 'resolved_at' => now(), 'resolution_note' => 'Derived delivery condition cleared.']);
        }
        return $created;
    }
}
