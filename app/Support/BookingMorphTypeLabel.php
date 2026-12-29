<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Worker;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\EventBooking;
use Modules\Resturants\Models\Order;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Supermarket\Models\SmOrder;

final class BookingMorphTypeLabel
{
    public static function resolve(?string $bookingType): string
    {
        if ($bookingType === null || $bookingType === '') {
            return '-';
        }

        $key = match ($bookingType) {
            CleaningBooking::class => 'cleaning',
            EventBooking::class => 'event',
            Worker::class, 'worker' => 'worker',
            Order::class, 'restaurant_order' => 'restaurant_order',
            SmOrder::class, 'supermarket_order' => 'supermarket_order',
            DeliveryOrder::class, 'delivery_order' => 'delivery_order',
            'cleaning_booking', 'cleaning' => 'cleaning',
            'event_booking', 'event' => 'event',
            default => null,
        };

        if ($key !== null) {
            return __('cleaning_admin.booking_morph_labels.'.$key);
        }

        return __('cleaning_admin.booking_morph_labels.unknown', [
            'type' => class_basename($bookingType),
        ]);
    }
}
