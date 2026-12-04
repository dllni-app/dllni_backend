<?php

declare(strict_types=1);

use App\Models\Worker;
use Modules\Cleaning\Database\Seeders\CleaningBillingPolicySeeder;
use Modules\Cleaning\Database\Seeders\CleaningBookingSeeder;
use Modules\Cleaning\Database\Seeders\CleaningDemoSeeder;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Observers\CleaningCustomerPricingObserver;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

it('seeds cleaning fixtures idempotently without disabling mandatory payments', function (): void {
    config(['shamcash.cleaning_required' => true]);
    Worker::factory()->create();
    $this->seed(CleaningBillingPolicySeeder::class);
    $this->seed(CleaningBookingSeeder::class);
    $this->seed(CleaningBookingSeeder::class);

    $fixtures = CleaningBooking::query()->where('seed_reference', 'like', 'CLN-QA-%');
    expect((clone $fixtures)->count())->toBe(9)
        ->and((clone $fixtures)->whereNotNull('payment_checkout_id')->count())->toBe(0)
        ->and(config('shamcash.cleaning_required'))->toBeTrue();

    foreach ([null, 'CLN-QA-FAKE'] as $reference) {
        $booking = new CleaningBooking(['seed_reference' => $reference]);
        expect(fn () => app(CleaningCustomerPricingObserver::class)->creating($booking))
            ->toThrow(ConflictHttpException::class, 'PAYMENT_REQUIRED');
    }
});

it('limits the demo exception to unlinked named fixtures and unwinds it after an error', function (): void {
    config(['shamcash.cleaning_required' => true]);
    $seeder = new class extends CleaningDemoSeeder {
        protected function seedDemoData(): void
        {
            $fixture = new CleaningBooking(['seed_reference' => 'CLN-QA-SCOPE']);
            expect(CleaningDemoSeeder::permitsCreation($fixture))->toBeTrue();
            expect(CleaningDemoSeeder::permitsCreation(new CleaningBooking))->toBeFalse();
            $fixture->forceFill(['payment_checkout_id' => 'unverified']);
            expect(CleaningDemoSeeder::permitsCreation($fixture))->toBeFalse();
            throw new RuntimeException('scope test');
        }
    };

    expect(fn () => $seeder->run())->toThrow(RuntimeException::class, 'scope test');
    expect(CleaningDemoSeeder::permitsCreation(new CleaningBooking(['seed_reference' => 'CLN-QA-SCOPE'])))->toBeFalse()
        ->and(config('shamcash.cleaning_required'))->toBeTrue();

    config(['app.env' => 'production']);
    $seeder->run();
    expect(CleaningDemoSeeder::permitsCreation(new CleaningBooking(['seed_reference' => 'CLN-QA-SCOPE'])))->toBeFalse();
});
