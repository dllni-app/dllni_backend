<?php

declare(strict_types=1);

namespace Modules\Cleaning\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Cleaning\Models\CleaningBooking;

/**
 * Explicit, process-local scope for non-production legacy demo fixtures.
 * Never represents a successful electronic payment.
 */
abstract class CleaningDemoSeeder extends Seeder
{
    private static int $depth = 0;

    final public function run(): void
    {
        if (! app()->runningInConsole() || app()->environment('production') || config('app.env') === 'production') {
            return;
        }

        self::$depth++;
        try {
            $this->seedDemoData();
        } finally {
            self::$depth--;
        }
    }

    abstract protected function seedDemoData(): void;

    public static function permitsCreation(CleaningBooking $booking): bool
    {
        return self::$depth > 0
            && app()->runningInConsole()
            && ! app()->environment('production')
            && config('app.env') !== 'production'
            && $booking->payment_checkout_id === null
            && is_string($booking->seed_reference)
            && trim($booking->seed_reference) !== '';
    }
}
