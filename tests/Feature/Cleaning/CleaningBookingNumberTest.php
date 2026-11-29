<?php

declare(strict_types=1);

use Modules\Cleaning\Models\CleaningBooking;

it('allocates a stable numeric booking number for ordinary and quiet inserts', function (): void {
    $first = CleaningBooking::factory()->create();
    $second = CleaningBooking::factory()->make();
    $second->saveQuietly();

    foreach ([$first, $second] as $booking) {
        expect($booking->booking_number)->toBe(sprintf('CLN-%06d', $booking->id))
            ->and($booking->fresh()->booking_number)->toBe($booking->booking_number)
            ->and(CleaningBooking::displayNumber($booking->booking_number))->toBe('#'.$booking->booking_number);
    }
    expect($first->booking_number)->not->toBe($second->booking_number);
    $number = $second->booking_number;
    $second->updateQuietly(['scheduled_date' => now()->addDays(3)->toDateString()]);
    expect($second->fresh()->booking_number)->toBe($number);
});

it('keeps seed scenario identity separate and preserves explicit historical numbers', function (): void {
    $fixture = CleaningBooking::factory()->create(['seed_reference' => 'CLN-REVIEW-QA-TEAM-006']);
    expect($fixture->booking_number)->toBe(CleaningBooking::numberForId($fixture->id))
        ->and($fixture->toArray())->not->toHaveKey('seed_reference');
    $legacy = CleaningBooking::factory()->create(['booking_number' => 'CLN-USER-HISTORICAL']);
    expect($legacy->fresh()->booking_number)->toBe('CLN-USER-HISTORICAL');
    expect(CleaningBooking::numberForId(1000000))->toBe('CLN-1000000');
});
