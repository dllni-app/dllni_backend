<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3QuoteArchiveService;
use Modules\Cleaning\Services\CleaningV3SignedQuoteEnvelope;
use Modules\Cleaning\Services\CleaningV3VisitDiscountAllocator;

uses(RefreshDatabase::class);

/** @return array{0:User,1:CleaningV3CatalogVersion,2:array<string,mixed>,3:CarbonImmutable} */
function v3ArchiveFixture(): array
{
    $user = User::factory()->create(['is_active' => true]);
    $catalog = CleaningV3CatalogVersion::query()->create(['title' => 'archive audit v3']);
    DB::table('cleaning_v3_catalog_versions')->where('id', $catalog->id)->update([
        'status' => CleaningV3CatalogVersion::PUBLISHED,
        'published_digest' => str_repeat('a', 64),
        'published_at' => '2026-11-24 12:00:00',
    ]);
    $catalog = $catalog->fresh();
    config()->set('cleaning_v3_catalog.read_enabled', true);
    // This fixture exercises the configured digest path, not admin publication.
    config()->set('cleaning_v3_catalog.admin_publication_enabled', false);
    config()->set('cleaning_v3_catalog.approved_publication_digest', str_repeat('a', 64));
    config()->set('cleaning_v3_catalog.new_quote_archive_enabled', true);
    config()->set('cleaning_v3_catalog.new_booking_admission_enabled', true);
    $priced = app(CleaningV3VisitDiscountAllocator::class)->allocate([
        ['visitKey' => 'visit-01', 'pricedWorkers' => 2, 'eligibleNetBeforeDiscount' => '650000.00'],
    ], ['type' => 'fixed', 'amount' => '50000.00']);

    $snapshot = [
        'contractVersion' => 3,
        'catalogVersionKey' => (string) $catalog->version_key,
        'catalogRevision' => str_repeat('a', 64),
        'draftFingerprint' => str_repeat('b', 64),
        'pricingRevision' => 1,
        'currency' => 'SYP',
        'visits' => [[
            'visitKey' => 'visit-01',
            'appointmentKey' => 'appointment-01',
            'occurrenceKey' => 'visit-01',
            'priceRevision' => 1,
            'pricedWorkers' => 2,
            'eligibleNetBeforeDiscount' => $priced['visits'][0]['eligibleNetBeforeDiscount'],
            'discountAllocated' => $priced['visits'][0]['discountAllocated'],
            'netBeforeAdditionalWorkerFee' => $priced['visits'][0]['netBeforeAdditionalWorkerFee'],
            'additionalWorkerFee' => $priced['visits'][0]['additionalWorkerFee'],
            'totalWithAdditionalWorkerFee' => $priced['visits'][0]['totalWithAdditionalWorkerFee'],
        ]],
        'eligibleBaseTotal' => $priced['eligibleBaseTotal'],
        'discountTotal' => $priced['discountTotal'],
        'netBeforeAdditionalWorkerFees' => $priced['netBeforeAdditionalWorkerFees'],
        'additionalWorkerFees' => $priced['additionalWorkerFees'],
        'totalWithAdditionalWorkerFees' => $priced['totalWithAdditionalWorkerFees'],
    ];

    $now = CarbonImmutable::parse('2026-11-24T12:05:00+00:00');
    $signed = app(CleaningV3SignedQuoteEnvelope::class)->seal(
        (int) $user->id, $snapshot, 15, $now,
    );

    return [$user, $catalog, $signed, $now];
}

test('archiving an already signed V3 quote persists exact identity and is idempotent', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $key = (string) Str::uuid();
    $hash = str_repeat('f', 64);
    $archive = app(CleaningV3QuoteArchiveService::class);

    $first = $archive->archive($customer->id, $catalog->id, $key, $hash, $signed, $now);
    $retry = $archive->archive($customer->id, $catalog->id, $key, $hash, $signed, $now->addMinute());

    expect($first['replayed'])->toBeFalse()
        ->and($first['quoteId'])->toBe($signed['quoteId'])
        ->and($retry['replayed'])->toBeTrue()
        ->and($retry['quoteId'])->toBe($signed['quoteId'])
        ->and(DB::table('cleaning_booking_quotes')->count())->toBe(1);

    $row = DB::table('cleaning_booking_quotes')->where('id', $signed['quoteId'])->first();
    expect($row->contract_version)->toBe('v3')
        ->and((int) $row->catalog_version_id)->toBe($catalog->id)
        ->and((int) $row->customer_id)->toBe($customer->id)
        ->and((string) $row->signature)->toBe($signed['signature'])
        ->and(json_decode($row->snapshot, true)['snapshot']['additionalWorkerFees'])->toBe('150000.00')
        ->and($row->cleaning_booking_id)->toBeNull();

    Sanctum::actingAs($customer);
    $this->postJson('/api/v1/cleaning/v3/bookings', [])->assertStatus(503)
        ->assertJsonPath('code', 'V3_FINANCIAL_APPROVAL_REQUIRED');
});

test('conflicting retry inputs cannot replace an existing immutable V3 quote', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $key = (string) Str::uuid();
    $archive = app(CleaningV3QuoteArchiveService::class);
    $archive->archive($customer->id, $catalog->id, $key, str_repeat('f', 64), $signed, $now);

    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, $key, str_repeat('e', 64), $signed, $now,
    ))->toThrow(DomainException::class, 'V3_QUOTE_IDEMPOTENCY_CONFLICT');

    $newEnvelope = app(CleaningV3SignedQuoteEnvelope::class)
        ->seal($customer->id, $signed['snapshot'], 15, $now);
    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, $key, str_repeat('f', 64), $newEnvelope, $now,
    ))->toThrow(DomainException::class, 'V3_QUOTE_IDEMPOTENCY_CONFLICT');

    expect(DB::table('cleaning_booking_quotes')->count())->toBe(1);
});

test('quote archival rejects expired signatures, foreign users and unavailable approved catalog', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $archive = app(CleaningV3QuoteArchiveService::class);

    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, (string) Str::uuid(), str_repeat('a', 64),
        $signed, $now->addMinutes(16),
    ))->toThrow(DomainException::class, 'V3_QUOTE_EXPIRED');

    expect(fn () => $archive->archive(
        User::factory()->create()->id, $catalog->id, (string) Str::uuid(),
        str_repeat('a', 64), $signed, $now,
    ))->toThrow(DomainException::class, 'INVALID_V3_QUOTE_ENVELOPE');

    config()->set('cleaning_v3_catalog.read_enabled', false);
    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, (string) Str::uuid(), str_repeat('a', 64),
        $signed, $now,
    ))->toThrow(DomainException::class, 'V3_QUOTE_CATALOG_NOT_APPROVED');

    expect(DB::table('cleaning_booking_quotes')->count())->toBe(0);
});

test('archived quote identity must not be reused with another retry key', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $archive = app(CleaningV3QuoteArchiveService::class);
    $archive->archive($customer->id, $catalog->id, (string) Str::uuid(),
        str_repeat('d', 64), $signed, $now);

    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, (string) Str::uuid(), str_repeat('d', 64),
        $signed, $now,
    ))->toThrow(DomainException::class, 'V3_QUOTE_ID_ALREADY_USED');
    expect(DB::table('cleaning_booking_quotes')->count())->toBe(1);
});

test('quote replay cannot substitute a modified payload with the original signature', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $key = (string) Str::uuid();
    $archive = app(CleaningV3QuoteArchiveService::class);
    $archive->archive($customer->id, $catalog->id, $key, str_repeat('f', 64), $signed, $now);

    $tampered = $signed;
    $tampered['snapshot']['visits'][0]['pricedWorkers'] = 3;

    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, $key, str_repeat('f', 64), $tampered, $now,
    ))->toThrow(DomainException::class, 'V3_QUOTE_IDEMPOTENCY_CONFLICT');

    expect(DB::table('cleaning_booking_quotes')->count())->toBe(1);
});

test('a quote replay after expiry refuses the old record and never refreshes it', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $key = (string) Str::uuid();
    $archive = app(CleaningV3QuoteArchiveService::class);
    $archive->archive($customer->id, $catalog->id, $key, str_repeat('f', 64), $signed, $now);
    $expiresBefore = DB::table('cleaning_booking_quotes')
        ->where('id', $signed['quoteId'])->value('expires_at');

    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, $key, str_repeat('f', 64), $signed,
        $now->addMinutes(16),
    ))->toThrow(DomainException::class, 'V3_QUOTE_EXPIRED');

    expect(DB::table('cleaning_booking_quotes')->where('id', $signed['quoteId'])
        ->value('expires_at'))->toBe($expiresBefore)
        ->and(DB::table('cleaning_booking_quotes')->count())->toBe(1);
});

test('booking admission verifies the exact stored signed quote inside a locked transaction', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $key = (string) Str::uuid();
    $hash = str_repeat('a', 64);
    app(CleaningV3QuoteArchiveService::class)->archive($customer->id, $catalog->id, $key, $hash, $signed, $now);
    $admission = app(Modules\Cleaning\Services\CleaningV3QuoteBookingAdmissionService::class);

    // RefreshDatabase wraps tests in a transaction; a call outside an
    // explicit nested transaction would still be inside that test transaction.
    expect(DB::transactionLevel())->toBeGreaterThan(0);

    $snapshot = DB::transaction(fn (): array => $admission->assertStoredQuote(
        $customer->id, $signed['quoteId'], $key, $hash, $now,
    ));
    expect($snapshot)->toEqual($signed['snapshot'])
        ->and(DB::table('cleaning_booking_quotes')->where('id', $signed['quoteId'])
            ->value('cleaning_booking_id'))->toBeNull();

    foreach ([
        [$customer->id + 1, $key, $hash],
        [$customer->id, (string) Str::uuid(), $hash],
        [$customer->id, $key, str_repeat('e', 64)],
    ] as [$id, $retryKey, $retryHash]) {
        expect(fn () => DB::transaction(fn () => $admission->assertStoredQuote(
            $id, $signed['quoteId'], $retryKey, $retryHash, $now,
        )))->toThrow(DomainException::class, 'V3_BOOKING_QUOTE_NOT_FOUND');
    }

    $booking = Modules\Cleaning\Models\CleaningBooking::factory()->create(['customer_id' => $customer->id]);
    DB::table('cleaning_booking_quotes')->where('id', $signed['quoteId'])
        ->update(['cleaning_booking_id' => $booking->id]);

    expect(fn () => DB::transaction(fn () => $admission->assertStoredQuote(
        $customer->id, $signed['quoteId'], $key, $hash, $now,
    )))->toThrow(DomainException::class, 'V3_BOOKING_QUOTE_ALREADY_CONSUMED');
});

test('booking admission rejects expiry, rolled back catalog and edited persisted signature', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $key = (string) Str::uuid();
    $hash = str_repeat('f', 64);
    app(CleaningV3QuoteArchiveService::class)->archive($customer->id, $catalog->id, $key, $hash, $signed, $now);
    $admission = app(Modules\Cleaning\Services\CleaningV3QuoteBookingAdmissionService::class);

    expect(fn () => DB::transaction(fn () => $admission->assertStoredQuote(
        $customer->id, $signed['quoteId'], $key, $hash, $now->addMinutes(16),
    )))->toThrow(DomainException::class, 'V3_QUOTE_EXPIRED_OR_MISMATCHED');

    config()->set('cleaning_v3_catalog.read_enabled', false);
    expect(fn () => DB::transaction(fn () => $admission->assertStoredQuote(
        $customer->id, $signed['quoteId'], $key, $hash, $now,
    )))->toThrow(DomainException::class, 'V3_BOOKING_CATALOG_NOT_APPROVED');

    config()->set('cleaning_v3_catalog.read_enabled', true);
    DB::table('cleaning_booking_quotes')->where('id', $signed['quoteId'])
        ->update(['signature' => str_repeat('0', 64)]);
    expect(fn () => DB::transaction(fn () => $admission->assertStoredQuote(
        $customer->id, $signed['quoteId'], $key, $hash, $now,
    )))->toThrow(DomainException::class, 'V3_BOOKING_QUOTE_STORAGE_MISMATCH');
});

test('independent V3 rollback flags prevent new commercial work without deleting an archived quote', function (): void {
    [$customer, $catalog, $signed, $now] = v3ArchiveFixture();
    $key = (string) Str::uuid();
    $hash = str_repeat('c', 64);
    $archive = app(CleaningV3QuoteArchiveService::class);
    $archive->archive($customer->id, $catalog->id, $key, $hash, $signed, $now);

    config()->set('cleaning_v3_catalog.new_quote_archive_enabled', false);
    $freshEnvelope = app(CleaningV3SignedQuoteEnvelope::class)
        ->seal($customer->id, $signed['snapshot'], 15, $now);

    expect(fn () => $archive->archive(
        $customer->id, $catalog->id, (string) Str::uuid(), $hash, $freshEnvelope, $now,
    ))->toThrow(DomainException::class, 'V3_NEW_QUOTES_PAUSED');

    // Existing quote remains intact, but a NEW commercial booking is blocked.
    $replay = $archive->archive($customer->id, $catalog->id, $key, $hash, $signed, $now);
    expect($replay['replayed'])->toBeTrue()
        ->and(DB::table('cleaning_booking_quotes')->count())->toBe(1);

    config()->set('cleaning_v3_catalog.new_booking_admission_enabled', false);
    expect(fn () => DB::transaction(fn () => app(
        Modules\Cleaning\Services\CleaningV3QuoteBookingAdmissionService::class,
    )->assertStoredQuote($customer->id, $signed['quoteId'], $key, $hash, $now)))
        ->toThrow(DomainException::class, 'V3_NEW_BOOKINGS_PAUSED');

    // Neither the archive nor the rollback touched a financial booking.
    expect(DB::table('cleaning_booking_quotes')->where('id', $signed['quoteId'])
        ->value('cleaning_booking_id'))->toBeNull();
});

test('commercial review is signed with transport and full breakdown, and explicit confirmation requires the current exact price', function (): void {
    [$customer, $catalog, $legacy, $now] = v3ArchiveFixture();
    $plan = app(\Modules\Cleaning\Services\CleaningV3VisitPlanner::class)->plan([
        'contractVersion' => 3, 'catalogVersionKey' => $catalog->version_key,
        'catalogRevision' => str_repeat('a', 64),
        'appointments' => [[
            'appointmentKey' => 'appointment-01',
            'visits' => [['occurrenceKey' => 'visit-01', 'scheduledDate' => '2026-12-15',
                'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => 2]],
        ]],
    ], new DateTimeImmutable('2026-11-24 12:05:00', new DateTimeZone('Asia/Damascus')));
    $parts = [
        'baseAmountSyp' => '650000.00', 'addonsAmountSyp' => '20000.00', 'equipmentAmountSyp' => '10000.00',
        'supervisorAmountSyp' => '30000.00', 'minimumTopUpSyp' => '0.00', 'travelAmountSyp' => '4000.00',
        'discountAmountSyp' => '50000.00', 'additionalWorkerFeeSyp' => '150000.00', 'totalAmountSyp' => '814000.00',
    ];
    $review = ['pricingFingerprint' => str_repeat('c', 64), 'couponCode' => 'QA',
        'totals' => $parts, 'visits' => [[
            'appointmentKey' => 'appointment-01', 'occurrenceKey' => 'visit-01', 'pricedWorkers' => 2,
            'eligibleBeforeDiscountSyp' => '710000.00', ...$parts,
        ]]];
    $draft = str_repeat('d', 64);
    $assembler = app(\Modules\Cleaning\Services\CleaningV3CommercialQuoteSnapshot::class);
    $snapshot = $assembler->assemble($plan, $review, $draft, 1);
    expect($snapshot['netBeforeAdditionalWorkerFees'])->toBe('664000.00')
        ->and($snapshot['totalWithAdditionalWorkerFees'])->toBe('814000.00')
        ->and($snapshot['commercialReview']['totals']['travelAmountSyp'])->toBe('4000.00');
    $signer = app(CleaningV3SignedQuoteEnvelope::class);
    $signed = $signer->seal($customer->id, $snapshot, 15, $now);
    expect($signer->verify($signed, $customer->id, $catalog->version_key, str_repeat('a', 64), $now))->toEqual($snapshot);
    $tampered = $snapshot;
    $tampered['commercialReview']['visits'][0]['travelAmountSyp'] = '3000.00';
    expect(fn () => $signer->seal($customer->id, $tampered, 15, $now))->toThrow(DomainException::class);
    $tampered = $snapshot;
    $tampered['commercialReview']['visits'][0]['baseAmountSyp'] = '600000.00';
    expect(fn () => $signer->seal($customer->id, $tampered, 15, $now))->toThrow(DomainException::class);

    $key = (string) Str::uuid();
    $hash = str_repeat('f', 64);
    $archive = app(CleaningV3QuoteArchiveService::class);
    expect($archive->findReplay($customer->id, $catalog->id, $key, $hash, $now))->toBeNull();
    $archive->archive($customer->id, $catalog->id, $key, $hash, $signed, $now);
    expect($archive->findReplay($customer->id, $catalog->id, $key, $hash, $now->addMinute()))->toEqual($signed)
        ->and($archive->findReplay(User::factory()->create()->id, $catalog->id, $key, $hash, $now))->toBeNull();
    expect(fn () => $archive->findReplay($customer->id, $catalog->id, $key, str_repeat('e', 64), $now))
        ->toThrow(DomainException::class, 'V3_QUOTE_IDEMPOTENCY_CONFLICT');
    expect(fn () => $archive->findReplay($customer->id, $catalog->id, $key, $hash, $now->addMinutes(15)))
        ->toThrow(DomainException::class, 'V3_QUOTE_EXPIRED');

    $confirmation = [
        'quoteId' => $signed['quoteId'], 'idempotencyKey' => $key, 'requestHash' => $hash,
        'quoteSignature' => $signed['signature'], 'acceptedTotalSyp' => '814000.00',
        'pricingRevision' => 1, 'pricingFingerprint' => $review['pricingFingerprint'], 'draftFingerprint' => $draft,
    ];
    $admission = app(\Modules\Cleaning\Services\CleaningV3QuoteBookingAdmissionService::class);
    $confirm = fn ($input, $price = null, $draftHash = null, $at = null) => DB::transaction(fn () => $admission->assertCustomerConfirmation(
        $customer->id, $input, $price ?? $review['pricingFingerprint'], $draftHash ?? $draft, $at ?? $now,
    ));
    expect($confirm($confirmation))->toEqual($snapshot);
    foreach ([
        ['acceptedTotalSyp' => '813999.99'], ['pricingRevision' => 2],
        ['pricingFingerprint' => str_repeat('e', 64)], ['draftFingerprint' => str_repeat('e', 64)],
    ] as $change) {
        expect(fn () => $confirm([...$confirmation, ...$change]))->toThrow(DomainException::class, 'REQUOTE_REQUIRED');
    }
    expect(fn () => $confirm($confirmation, str_repeat('e', 64)))->toThrow(DomainException::class, 'REQUOTE_REQUIRED');
    expect(fn () => $confirm($confirmation, null, str_repeat('e', 64)))->toThrow(DomainException::class, 'REQUOTE_REQUIRED');
    expect(fn () => $confirm([...$confirmation, 'quoteSignature' => str_repeat('0', 64)]))->toThrow(DomainException::class, 'V3_QUOTE_SIGNATURE_MISMATCH');
    expect(fn () => $confirm($confirmation, null, null, $now->addMinutes(15)))->toThrow(DomainException::class, 'V3_QUOTE_EXPIRED_OR_MISMATCHED');
    expect(DB::table('cleaning_booking_quotes')->count())->toBe(1)
        ->and(DB::table('cleaning_booking_quotes')->first()->cleaning_booking_id)->toBeNull()
        ->and(DB::table('cleaning_visit_funding_reservations')->count())->toBe(0);
});
