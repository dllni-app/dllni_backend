<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

it('does not select cleaning contracts or cash collection from retired environment values', function (): void {
    $variables = [
        'CLEANING_V3_CATALOG_READ_ENABLED' => 'false',
        'CLEANING_V3_ADMIN_PUBLICATION_ENABLED' => 'false',
        'CLEANING_V3_NEW_QUOTE_ARCHIVE_ENABLED' => 'false',
        'CLEANING_V3_NEW_BOOKING_ADMISSION_ENABLED' => 'false',
        'CLEANING_V3_INDEPENDENT_DAILY_BOOKINGS_ENABLED' => 'false',
        'CLEANING_V3_OPERATIONAL_APPROVAL_ENABLED' => 'false',
        'CLEANING_V3_OPERATIONAL_ADMISSION_ENABLED' => 'false',
        'CLEANING_V3_CASH_QUOTE_ENABLED' => 'true',
        'CLEANING_V3_CASH_SETTLEMENT_ENABLED' => 'true',
        'CLEANING_V3_APPROVED_PUBLICATION_DIGEST' => str_repeat('a', 64),
        'CLEANING_V3_QA_ENABLED' => 'true',
        'CLEANING_V3_QA_SIGNING_KEY' => str_repeat('a', 64),
        'SHAM_CASH_CLEANING_REQUIRED' => 'false',
    ];
    $original = $_ENV;
    try {
        $_ENV = array_replace($_ENV, $variables);
        $cleaning = require config_path('cleaning_v3_catalog.php');
        $provider = require config_path('shamcash.php');
        foreach (['read_enabled', 'admin_publication_enabled', 'new_quote_archive_enabled',
            'new_booking_admission_enabled', 'independent_daily_bookings_enabled',
            'operational_admission_enabled', 'operational_approval_enabled'] as $flag) {
            expect($cleaning[$flag])->toBeTrue();
        }
        expect($cleaning['cash_quote_enabled'])->toBeFalse()
            ->and($cleaning['cash_settlement_enabled'])->toBeFalse()
            ->and($cleaning['qa_enabled'])->toBeFalse()
            ->and($cleaning['qa_signing_key'])->toBeNull()
            ->and($cleaning['approved_publication_digest'])->toBeNull()
            ->and($provider['cleaning_required'])->toBeTrue();
    } finally {
        $_ENV = $original;
    }
});

it('keeps cleaning payment mandatory while checkout is unavailable', function (): void {
    config(['shamcash.checkout_enabled' => false, 'shamcash.sandbox_enabled' => false]);
    Sanctum::actingAs(User::factory()->create());
    Http::fake();
    expect(app(\App\Services\Payments\CustomerPaymentService::class)->capabilities()['cleaning'])
        ->toBe(['required' => true, 'canInitiate' => false]);
    $before = DB::table('cleaning_bookings')->count();
    $this->postJson('/api/v1/cleaning/v3/bookings', [])
        ->assertConflict()->assertJsonPath('code', 'PAYMENT_REQUIRED');
    $this->postJson('/api/v1/cleaning/v3/quotes', [])->assertStatus(503);
    expect(DB::table('cleaning_bookings')->count())->toBe($before)
        ->and(DB::table('customer_payment_checkouts')->count())->toBe(0)
        ->and(\App\Services\Payments\OperationalCustomerPayment::legacyCashRetired())->toBeTrue();
    Http::assertNothingSent();
});
