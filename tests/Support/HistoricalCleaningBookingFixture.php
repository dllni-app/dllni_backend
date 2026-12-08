<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Str;
use Modules\Cleaning\Database\Seeders\CleaningDemoSeeder;
use Modules\Cleaning\Models\CleaningBooking;

/**
 * Historical, unpaid records for admin reporting tests, not new customer bookings.
 * Reuse the guarded non-production seed scope; never fabricate a paid checkout.
 */
final class HistoricalCleaningBookingFixture
{
    public static function create(array $attributes = []): CleaningBooking
    {
        if (! app()->environment('testing') || config('shamcash.cleaning_required') !== true) {
            throw new \LogicException('Historical fixture requires the testing environment with mandatory payment enabled.');
        }

        $seeder = new class($attributes) extends CleaningDemoSeeder {
            public CleaningBooking $booking;

            public function __construct(private readonly array $attributes) {}

            protected function seedDemoData(): void
            {
                $this->booking = CleaningBooking::factory()->create([
                    ...$this->attributes,
                    'seed_reference' => 'HIST-'.Str::uuid(),
                    'payment_checkout_id' => null,
                ]);
            }
        };

        $seeder->run();

        return $seeder->booking;
    }
}