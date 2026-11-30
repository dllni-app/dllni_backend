<?php

declare(strict_types=1);

use App\Models\CleaningFinancialSetting;
use App\Models\PlatformCoupon;
use App\Models\User;
use App\Models\Worker;
use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\PaidCheckoutFinalizer;
use App\Services\Payments\PaymentRefundService;
use App\Services\Payments\ShamCashAccount;
use App\Services\Payments\ShamCashJweService;
use App\Services\Payments\ShamCashProviderEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Cleaning\Http\Controllers\API\CleaningV3CashQuoteController;
use Modules\Cleaning\Http\Controllers\API\CleaningV3EventSchedulePreviewController;
use Modules\Cleaning\Http\Controllers\API\CleaningV3VisitPlanPreviewController;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningEventType;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningSpecialServiceEquipment;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
use Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService;
use Modules\Cleaning\Services\CleaningV3ClockTransitionException;
use Modules\Cleaning\Services\CleaningV3CustomerPreferences;
use Modules\Cleaning\Services\CleaningV3LiveExtensionService;
use Modules\Cleaning\Services\CleaningV3OperationalApprovalService;
use Modules\Cleaning\Services\CleaningV3OperationalFundingService;
use Modules\Cleaning\Services\CleaningV3WorkClockCommandService;
use Modules\Cleaning\Support\CleaningRuntimeSettings;
use Modules\User\Http\Controllers\API\UserCleaningOrderCancelController;
use Modules\User\Http\Requests\UserCleaningOrderCancelRequest;
use Modules\User\Models\UserAddress;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Process\Process;

function configureCleaningRaces(): void
{
    requireCondition(getenv('SHAM_CASH_WP03_PREPARED_SCHEMA') === '1', 'WP-04 race schema not prepared');
    config([
        'shamcash.cleaning_required' => true,
        'cleaning_v3_catalog.admin_publication_enabled' => true,
        'cleaning_v3_catalog.read_enabled' => true,
        'cleaning_v3_catalog.cash_quote_enabled' => false,
        'cleaning_v3_catalog.new_quote_archive_enabled' => true,
        'cleaning_v3_catalog.new_booking_admission_enabled' => true,
        'cleaning_v3_catalog.independent_daily_bookings_enabled' => true,
        'cleaning_v3_catalog.operational_approval_enabled' => true,
    ]);
}

function waitForCleaningRace(Closure $ready, string $message): void
{
    $deadline = hrtime(true) + 12_000_000_000;
    do {
        if ($ready()) {
            return;
        }
        usleep(20000);
    } while (hrtime(true) < $deadline);
    throw new RuntimeException($message);
}

function cleaningRaceProvider(ClientRequest $request, array $payload): Illuminate\Http\Client\Response|GuzzleHttp\Promise\PromiseInterface
{
    $bill = $payload['billNo'];
    DB::table('wp02_race_provider_calls')->insert(['bill_no' => $bill]);
    if (getenv('SHAM_CASH_WP04_INTERRUPT_CREATE') === '1') {
        exit(71);
    }
    $lookup = str_ends_with($request->url(), '/getBillInfo');
    $attempt = DB::table('customer_payment_attempts')->where('bill_no', $bill)->first();
    $checkout = DB::table('customer_payment_checkouts')->where('id', $attempt->checkout_id)->first();
    $transaction = null;
    if ($lookup) {
        if (getenv('SHAM_CASH_WP04_FALLBACK_BARRIER') === '1') {
            waitForCleaningRace(fn () => DB::table('customer_payment_events')->where('bill_no', $bill)
                ->where('state', 'processed')->exists(), 'Callback did not finish during fallback HTTP');
        }
        $transaction = (int) getenv('SHAM_CASH_WP04_FALLBACK_TRAN');
    }

    return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
        'billNo' => $bill, 'statusId' => $lookup ? 4 : 1, 'tranId' => $transaction,
        'amount' => (string) $checkout->amount, 'currencyId' => (int) $checkout->currency_id,
        'refunds' => [], 'paymentUrl' => 'https://checkout.example.test/pay',
    ]]);
}

function cleaningRaceOperation(array $args): mixed
{
    $payments = app(CustomerPaymentService::class);
    $finalizer = app(PaidCheckoutFinalizer::class);

    return match ($args[0]) {
        'initiate' => $payments->initiate((int) $args[1], 'cleaning', $args[2], $args[3]),
        'callback' => cleaningRaceCallback($args[1], (int) $args[2], (int) ($args[3] ?? 0) ?: null, $args[4] ?? null),
        'process-event' => $payments->processEvent((int) $args[1]),
        'fallback' => $payments->fallback($args[1]),
        'finalize' => $finalizer->finalize($args[1]),
        'cancel' => cleaningRaceCancel((int) $args[1], (int) $args[2]),
        'refund' => app(PaymentRefundService::class)->reserve($args[1], $args[2], $args[3], $args[4], 'race_test'),
        'admit' => app(CleaningV3OperationalApprovalService::class)->admitAutomatically((int) $args[1]),
        'reserve-funding' => importCleaningRaceFunding($args[1], (int) $args[2], $args[3]),
        'expire-extension' => expireCleaningRaceExtension($args[1], $args[2]),
        default => throw new RuntimeException('Unknown cleaning race operation'),
    };
}

function cleaningRaceCallback(string $bill, int $status, ?int $transaction, ?string $barrier = null): int
{
    if ($barrier === 'lookup') {
        waitForCleaningRace(fn () => DB::table('wp02_race_provider_calls')->where('bill_no', $bill)->count() === 2,
            'Fallback did not enter the provider mock');
    }
    $id = acceptCleaningRaceEvent($bill, $status, $transaction);
    app(CustomerPaymentService::class)->processEvent($id);

    return $id;
}

function acceptCleaningRaceEvent(string $bill, int $status, ?int $transaction): int
{
    $jwe = app(ShamCashJweService::class);
    $payload = ['billNo' => $bill, 'statusId' => $status, 'tranId' => $transaction];
    $event = ShamCashProviderEvent::decode($jwe, $jwe->encrypt($payload, TEST_KEY, now()->timestamp), TEST_KEY, now()->timestamp);
    $payments = app(CustomerPaymentService::class);
    $account = ShamCashAccount::sandbox();
    $payments->acceptEvent($event, $account);

    return (int) DB::table('customer_payment_events')->where('provider_account', $account)
        ->where('bill_no', $bill)->where('status_id', $status)->where('provider_tran_id', $transaction)->value('id');
}

function cleaningRaceCancel(int $userId, int $bookingId): int
{
    $request = UserCleaningOrderCancelRequest::create('/internal/race/cancel', 'POST', ['reason' => 'Concurrent QA cancellation']);
    $request->setContainer(app())->setUserResolver(fn () => User::findOrFail($userId));
    $request->validateResolved();

    $response = app()->call(app(UserCleaningOrderCancelController::class), ['request' => $request, 'order' => $bookingId]);
    if ($response->getStatusCode() === 409) {
        throw new ConflictHttpException($response->getData(true)['code']);
    }

    return $response->getStatusCode();
}

function cleaningRaceCatalog(): array
{
    DB::table('cleaning_v3_catalog_publication')->insertOrIgnore(['id' => 1]);
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    auth()->setUser($admin);
    $source = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY, 'code' => 'wp04_race', 'booking_value' => 'wp04_race',
        'title' => 'Race property', 'is_active' => true,
    ]);
    $version = CleaningV3CatalogVersion::query()->create(['title' => 'WP-04 race catalog']);
    $room = $version->items()->create([
        'item_key' => 'qa.room', 'source_type' => 'property', 'source_id' => $source->id,
        'label_ar' => 'QA room', 'measurement_mode' => 'count', 'required' => true,
        'input_rules' => ['min' => 1, 'max' => 5, 'step' => 1],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $room->tariffRules()->create([
            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
            'quantity_min' => '1', 'quantity_max' => '6', 'unit_price' => '100000.00',
            'unit_effort_minutes' => '30.00', 'is_enabled' => true,
        ]);
    }
    $asset = CleaningSpecialServiceEquipment::query()->create([
        'name' => 'Race equipment', 'asset_code' => 'WP04-RACE-ASSET', 'status' => 'available', 'is_active' => true,
        'buffer_before_minutes' => 15, 'buffer_after_minutes' => 15,
    ]);
    $version->items()->create([
        'item_key' => 'qa.tool', 'source_type' => 'equipment', 'source_id' => $asset->id,
        'label_ar' => 'Race equipment', 'measurement_mode' => 'piece', 'required' => false, 'is_enabled' => true,
        'input_rules' => ['equipmentUnitPriceSyp' => '7500.50'],
    ]);
    DB::table('cleaning_financial_settings')->delete();
    CleaningFinancialSetting::query()->create([
        ...CleaningRuntimeSettings::financialDefaults(), 'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'extension_rate_per_30_minutes' => 10000,
    ]);
    $version = app(CleaningV3AdminCatalogPublication::class)->publish(
        $version, app(CleaningV3CatalogReviewManifestService::class)->fingerprint($version),
    );

    return [$version, $asset];
}

function cleaningRaceCustomer(CleaningV3CatalogVersion $version, int $days): array
{
    $user = User::factory()->create(['is_active' => true]);
    $address = UserAddress::factory()->create([
        'user_id' => $user->id, 'street' => 'WP-04 race street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $preferences = app(CleaningV3CustomerPreferences::class)->addresses($user->id)[0];

    return [$user, [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key, 'catalogRevision' => $version->published_digest,
        'cleaningMode' => 'regular', 'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $preferences['revision'],
            'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDays($days)->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => 1,
        ]]]],
    ]];
}

function cleaningRaceQuote(User $user, array $draft, array $amendment = []): array
{
    $request = Request::create('/internal/race/preview', 'POST', $draft);
    $request->setUserResolver(fn () => $user);
    $preview = app()->call(app(CleaningV3VisitPlanPreviewController::class), ['request' => $request]);
    requireCondition($preview->getStatusCode() === 200, 'Cleaning preview failed: '.$preview->getContent());
    $request = Request::create('/internal/race/quote', 'POST', [
        ...$draft, ...$amendment, 'termsAccepted' => true, 'idempotencyKey' => (string) Str::uuid(),
        'expectedPricingFingerprint' => $preview->getData(true)['data']['commercialPricePreview']['pricingFingerprint'],
    ]);
    $request->setUserResolver(fn () => $user);
    $quote = app(CleaningV3CashQuoteController::class);
    $response = $quote($request);
    requireCondition($response->getStatusCode() === 200, 'Cleaning quote failed: '.$response->getContent());

    return $response->getData(true)['data'];
}

function cleaningRaceInitiation(User $user, array $quote): array
{
    return ['initiate', (string) $user->id, $quote['quoteId'], (string) Str::uuid()];
}

function cleaningRaceAttempt(string $checkoutId): object
{
    return DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->first()
        ?? throw new RuntimeException('Cleaning attempt missing');
}

function cleaningRacePaidBooking(User $user, array $draft, int $transaction): array
{
    $payment = cleaningRaceOperation(cleaningRaceInitiation($user, cleaningRaceQuote($user, $draft)));
    $attempt = cleaningRaceAttempt($payment['checkoutId']);
    cleaningRaceCallback($attempt->bill_no, 4, $transaction);
    $receipt = cleaningRaceOperation(['finalize', $payment['checkoutId']]);

    return [CleaningBooking::findOrFail($receipt['bookingId']), $payment];
}

function cleaningRaceOneWinner(array $results, string $code): array|int|string
{
    $success = array_values(array_filter($results, fn ($row) => $row['ok']));
    requireCondition(count($success) === 1 && ! isset($results[0]['error']) && ! isset($results[1]['error']),
        $code.' expected one winner: '.json_encode($results, JSON_THROW_ON_ERROR));

    return $success[0]['result'];
}

function runCleaningRaces(): void
{
    [$version, $asset] = cleaningRaceCatalog();
    [$user, $draft] = cleaningRaceCustomer($version, 2);
    $quote = cleaningRaceQuote($user, $draft);
    $start = cleaningRaceInitiation($user, $quote);
    [$a, $b] = race($start, $start, ['users', $user->id]);
    $id = $a['result']['checkoutId'] ?? null;
    $attempt = cleaningRaceAttempt($id);
    requireCondition($a['ok'] && $b['ok'] && $id === $b['result']['checkoutId']
        && DB::table('customer_payment_checkouts')->where('quote_id', $quote['quoteId'])->count() === 1
        && DB::table('wp02_race_provider_calls')->where('bill_no', $attempt->bill_no)->count() === 1, 'C01 duplicate checkout or bill');
    echo "PASS C01 one cleaning checkout and bill under simultaneous same-key initiation\n";

    [$owner, $form] = cleaningRaceCustomer($version, 3);
    $different = $form;
    $different['answers']['qa.room'] = 3;
    $one = cleaningRaceQuote($owner, $form);
    $two = cleaningRaceQuote($owner, $different);
    raceCleaningSingleHold($owner, $one, $owner, $two, ['users', $owner->id], 'C02');

    $paid = ['callback', $attempt->bill_no, '4', '920001'];
    [$a, $b] = race($paid, $paid, ['customer_payment_checkouts', $id]);
    requireCondition($a['ok'] && $b['ok'] && $a['result'] === $b['result']
        && DB::table('customer_payment_events')->where('bill_no', $attempt->bill_no)->where('state', 'processed')->count() === 1
        && cleaningRaceAttempt($id)->provider_tran_id === '920001', 'C03 incorrect callback deduplication');
    echo "PASS C03 one durable event and effective paid transition\n";

    [$owner, $form] = cleaningRaceCustomer($version, 4);
    $payment = cleaningRaceOperation(cleaningRaceInitiation($owner, cleaningRaceQuote($owner, $form)));
    $fallback = cleaningRaceAttempt($payment['checkoutId']);
    DB::table('customer_payment_attempts')->where('id', $fallback->id)->update(['fallback_due_at' => now()->subSecond()]);
    putenv('SHAM_CASH_WP04_FALLBACK_BARRIER=1');
    putenv('SHAM_CASH_WP04_FALLBACK_TRAN=920004');
    try {
        [$a, $b] = race(['fallback', $fallback->id], ['callback', $fallback->bill_no, '4', '920004', 'lookup']);
    } finally {
        putenv('SHAM_CASH_WP04_FALLBACK_BARRIER');
        putenv('SHAM_CASH_WP04_FALLBACK_TRAN');
    }
    $fallback = cleaningRaceAttempt($payment['checkoutId']);
    requireCondition($a['ok'] && $b['ok'] && $fallback->fallback_finished_at !== null && $fallback->provider_tran_id === '920004'
        && DB::table('wp02_race_provider_calls')->where('bill_no', $fallback->bill_no)->count() === 2, 'C04 fallback/callback did not converge');
    $checkouts = [$id => 'C05', $payment['checkoutId'] => 'C04'];
    foreach ($checkouts as $checkout => $code) {
        [$a, $b] = race(['finalize', $checkout], ['finalize', $checkout], ['customer_payment_checkouts', $checkout]);
        $receipt = $a['result'];
        $allocation = DB::table('customer_payment_allocations')->where('checkout_id', $checkout)->sole();
        requireCondition($a['ok'] && $b['ok'] && $receipt !== null && $receipt === $b['result']
            && DB::table('cleaning_bookings')->where('payment_checkout_id', $checkout)->count() === 1
            && CleaningBooking::findOrFail($receipt['bookingId'])->sessions()->count() === 1
            && (int) $allocation->cleaning_booking_id === $receipt['bookingId']
            && (string) $allocation->amount === (string) DB::table('customer_payment_checkouts')->where('id', $checkout)->value('amount'),
            $code.' unexpected booking, visit or allocation result');
        echo "PASS $code verified payment produced one booking, visit and exact allocation\n";
    }

    [$owner, $form] = cleaningRaceCustomer($version, 5);
    $form['answers']['qa.tool'] = 1;
    $quote = cleaningRaceQuote($owner, $form);
    $conflict = cleaningRaceOperation(cleaningRaceInitiation($owner, $quote));
    $attempt = cleaningRaceAttempt($conflict['checkoutId']);
    // Callback intake is already committed when inbox workers compete for the checkout lock.
    $expiryEvent = acceptCleaningRaceEvent($attempt->bill_no, 3, null);
    $paidEvent = acceptCleaningRaceEvent($attempt->bill_no, 4, 920006);
    requireCondition($expiryEvent > 0 && $paidEvent > 0 && $expiryEvent !== $paidEvent, 'C06 terminal events not persisted');
    [$a, $b] = race(['process-event', (string) $expiryEvent], ['process-event', (string) $paidEvent],
        ['customer_payment_checkouts', $conflict['checkoutId']]);
    $c06 = $a['ok'] && $b['ok'] && cleaningRaceAttempt($conflict['checkoutId'])->provider_tran_id === '920006'
        && DB::table('customer_payment_checkouts')->where('id', $conflict['checkoutId'])->value('state') === 'requires_reconciliation'
        && DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote['quoteId'])->where('status', 'reserved')->count() === 1
        && DB::table('cleaning_booking_quotes')->where('payment_hold_checkout_id', $conflict['checkoutId'])->count() === 1
        && cleaningRaceOperation(['finalize', $conflict['checkoutId']]) === null;
    echo ($c06 ? 'PASS' : 'FAIL')." C06 contradictory paid/expiry callbacks preserve verified payment and the intact hold\n";

    [$left, $form] = cleaningRaceCustomer($version, 6);
    [$right, $other] = cleaningRaceCustomer($version, 6);
    $form['answers']['qa.tool'] = $other['answers']['qa.tool'] = 1;
    $settings = ['cleaning_financial_settings', CleaningFinancialSetting::query()->sole()->id];
    raceCleaningSingleHold($left, cleaningRaceQuote($left, $form), $right, cleaningRaceQuote($right, $other),
        $settings, 'C07', $asset->id);

    $coupon = PlatformCoupon::query()->create([
        'code' => 'WP04RACE', 'title_ar' => 'QA coupon', 'description_ar' => 'Race fixture', 'section' => 'cleaning',
        'discount_type' => 'fixed', 'discount_value' => 20000, 'audience_type' => 'all_users', 'is_active' => true,
        'total_usage_limit' => 1, 'per_user_usage_limit' => 1, 'funding_type' => 'platform',
    ]);
    [$left, $form] = cleaningRaceCustomer($version, 7);
    [$right, $other] = cleaningRaceCustomer($version, 7);
    $form['couponCode'] = $other['couponCode'] = $coupon->code;
    raceCleaningSingleHold($left, cleaningRaceQuote($left, $form), $right, cleaningRaceQuote($right, $other),
        $settings, 'C08', $coupon->id);

    runCleaningRevisionRaces($version);
    runCleaningRefundRace($id);
    runCleaningTreasuryRace($version);
    runCleaningInterruption($version);
    runCleaningExtensionRace();
    requireCondition($c06, 'C06 verified payment or hold lost');
}

function raceCleaningSingleHold(User $left, array $one, User $right, array $two, array $lock, string $code, ?int $resourceId = null): void
{
    $before = DB::table('wp02_race_provider_calls')->count();
    $results = race(cleaningRaceInitiation($left, $one), cleaningRaceInitiation($right, $two), $lock);
    $winner = cleaningRaceOneWinner($results, $code);
    $quotes = [$one['quoteId'], $two['quoteId']];
    $hold = DB::table('cleaning_booking_quotes')->whereIn('id', $quotes)->whereNotNull('payment_hold_checkout_id')->sole();
    requireCondition($hold->payment_hold_checkout_id === $winner['checkoutId']
        && DB::table('customer_payment_checkouts')->whereIn('quote_id', $quotes)->count() === 1
        && DB::table('wp02_race_provider_calls')->count() === $before + 1, $code.' checkout, quote or bill mismatch');
    if ($code === 'C07') {
        requireCondition(DB::table('cleaning_equipment_reservations')->whereIn('payment_quote_id', $quotes)
            ->where('payment_quote_id', $hold->id)->where('cleaning_special_service_equipment_id', $resourceId)->count() === 1,
            'C07 exact equipment reservation missing');
    }
    if ($code === 'C08') {
        requireCondition((int) $hold->payment_coupon_id === $resourceId
            && DB::table('cleaning_booking_quotes')->where('payment_coupon_id', $resourceId)->count() === 1,
            'C08 coupon exceeded its single use');
    }
    echo "PASS $code one active checkout, bill and correctly owned hold\n";
}

function runCleaningRevisionRaces(CleaningV3CatalogVersion $version): void
{
    [$user, $form] = cleaningRaceCustomer($version, 8);
    [$booking, $initial] = cleaningRacePaidBooking($user, $form, 920009);
    $amendment = ['revisionBookingId' => $booking->id, 'expectedPriceRevision' => 1];
    $form['answers']['qa.room'] = 3;
    $quote = cleaningRaceQuote($user, $form, $amendment);
    $results = race(cleaningRaceInitiation($user, $quote), ['cancel', (string) $user->id, (string) $booking->id],
        ['cleaning_bookings', $booking->id]);
    cleaningRaceOneWinner($results, 'C09');
    $booking->refresh();
    $refunds = DB::table('customer_payment_refunds')->where('checkout_id', $initial['checkoutId']);
    requireCondition($booking->sessions()->sole()->price_revision === 1
        && ($results[0]['ok']
            ? $booking->payment_change_hold_id === $results[0]['result']['checkoutId']
                && $booking->status->value === 'pending' && $refunds->count() === 0
            : $booking->status->value === 'cancelled' && $booking->payment_change_hold_id === null
                && (string) $refunds->sole()->amount === $initial['amount']), 'C09 inconsistent state');
    echo "PASS C09 revision versus cancellation serialized on the booking\n";

    [$user, $form] = cleaningRaceCustomer($version, 9);
    [$booking, $initial] = cleaningRacePaidBooking($user, $form, 920010);
    $amendment = ['revisionBookingId' => $booking->id, 'expectedPriceRevision' => 1];
    $form['answers']['qa.room'] = 3;
    $one = cleaningRaceQuote($user, $form, $amendment);
    $form['answers']['qa.room'] = 4;
    $two = cleaningRaceQuote($user, $form, $amendment);
    $results = race(cleaningRaceInitiation($user, $one), cleaningRaceInitiation($user, $two), ['users', $user->id]);
    $winner = cleaningRaceOneWinner($results, 'C10');
    $attempt = cleaningRaceAttempt($winner['checkoutId']);
    cleaningRaceCallback($attempt->bill_no, 4, 920013);
    [$a, $b] = race(['finalize', $winner['checkoutId']], ['admit', (string) $booking->id],
        ['cleaning_bookings', $booking->id]);
    requireCondition($a['ok'] && $a['result']['bookingId'] === $booking->id
        && $booking->fresh()->payment_checkout_id === $initial['checkoutId']
        && $booking->fresh()->payment_change_hold_id === null
        && $booking->sessions()->sole()->price_revision === 2
        && DB::table('customer_payment_checkouts')->whereIn('quote_id', [$one['quoteId'], $two['quoteId']])->count() === 1
        && (string) DB::table('customer_payment_allocations')->where('checkout_id', $winner['checkoutId'])->sole()->amount === $winner['amount'],
        'C10 competing revision applied or delta changed');
    echo "PASS C10 only the winning revision changed the original booking and allocated its delta\n";
    requireCondition($b['ok'] && ! $b['result']['approved']
        && data_get($booking->fresh()->property_details, 'v3_admission_hold') === true
        && ! DB::table('cleaning_v3_operational_approvals')->where('booking_id', $booking->id)->exists()
        && ! DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $booking->sessions()->sole()->id)->exists(),
        'C13 unfunded booking admitted or dispatched');
    echo "PASS C13 revision finalization and admission overlap without unfunded release\n";
}

function runCleaningRefundRace(string $checkout): void
{
    $allocation = DB::table('customer_payment_allocations')->where('checkout_id', $checkout)->sole();
    $amount = (string) $allocation->amount;
    $results = race(['refund', $checkout, $allocation->id, $amount, 'wp04-refund-first'],
        ['refund', $checkout, $allocation->id, $amount, 'wp04-refund-second'], ['customer_payment_checkouts', $checkout]);
    $refundId = cleaningRaceOneWinner($results, 'C11');
    $refund = DB::table('customer_payment_refunds')->where('checkout_id', $checkout)->sole();
    requireCondition($refund->id === $refundId && $refund->state === 'reserved'
        && (string) $refund->amount === $amount, 'C11 refund ceiling or status incorrect');
    echo "PASS C11 exactly one refund reservation within verified allocation\n";
}

function importCleaningRaceFunding(string $publicKey, int $adminId, string $signedProof): array
{
    config([
        'cleaning_v3_catalog.treasury_provider' => 'wp04-isolated-custodian',
        'cleaning_v3_catalog.treasury_public_key' => $publicKey,
    ]);
    auth()->setUser(User::findOrFail($adminId));
    $proof = json_decode($signedProof, true, flags: JSON_THROW_ON_ERROR);
    try {
        return app(CleaningV3OperationalFundingService::class)->import(
            $proof['payload']['bookingId'], $proof['payload']['visitId'], $proof,
        );
    } catch (DomainException $exception) {
        if ($exception->getMessage() !== 'V3_TREASURY_INSUFFICIENT_CREDIT') {
            throw $exception;
        }

        throw new ConflictHttpException($exception->getMessage(), $exception);
    }
}

function runCleaningTreasuryRace(CleaningV3CatalogVersion $version): void
{
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $pair = sodium_crypto_sign_keypair();
    $publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
    $service = app(CleaningV3OperationalFundingService::class);
    $operations = [];
    $gross = null;
    foreach ([11, 12, 13] as $day) {
        [$user, $draft] = cleaningRaceCustomer($version, $day);
        [$booking] = cleaningRacePaidBooking($user, $draft, 921000 + $day);
        auth()->setUser($admin);
        $request = $service->review($booking->id, $booking->sessions()->sole()->id);
        $amount = $request['requiredFundingSyp'];
        $gross ??= bcmul($amount, '2', 2);
        requireCondition(bcmul($amount, '2', 2) === $gross, 'Treasury race obligations must be equal');
        $payload = array_intersect_key($request, array_flip(['bookingId', 'visitId', 'quoteId', 'pricingRevision', 'pricingDigest']));
        $payload += ['schemaVersion' => 1, 'provider' => 'wp04-isolated-custodian', 'owner' => 'cleaning_platform',
            'currency' => 'SYP', 'creditId' => 'wp04-shared-credit', 'allocationId' => (string) Str::uuid(),
            'grossCreditSyp' => $gross, 'reservedSyp' => $amount, 'state' => 'reserved', 'supersedesAllocationId' => null,
            'issuedAt' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => now('UTC')->addHour()->format('Y-m-d\TH:i:s\Z')];
        ksort($payload);
        $signature = base64_encode(sodium_crypto_sign_detached(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), sodium_crypto_sign_secretkey($pair),
        ));
        $operations[] = ['reserve-funding', $publicKey, (string) $admin->id,
            json_encode(['payload' => $payload, 'signature' => $signature], JSON_THROW_ON_ERROR)];
    }
    $first = cleaningRaceOperation($operations[0]);
    requireCondition($first['verified'], 'Initial treasury allocation was not verified');
    $source = DB::table('cleaning_platform_funding_sources')->where('external_credit_id', 'wp04-shared-credit')->sole();
    $results = race($operations[1], $operations[2], ['cleaning_platform_funding_sources', $source->id]);
    $winner = cleaningRaceOneWinner($results, 'C14 treasury prerequisite');
    $reservations = DB::table('cleaning_visit_funding_reservations')->where('funding_source_id', $source->id)->get();
    requireCondition($winner['verified'] && in_array('V3_TREASURY_INSUFFICIENT_CREDIT', array_column($results, 'conflict'), true)
        && $reservations->count() === 2 && $reservations->pluck('active_visit_id')->contains($winner['visitId'])
        && $reservations->reduce(fn (string $sum, object $row): string => bcadd($sum, (string) $row->reserved_amount, 2), '0.00') === $gross,
        'C14 treasury prerequisite exceeded the verified credit or lost the reservation');
    echo "PASS C14 treasury prerequisite: one of two signed visit allocations consumed the remaining credit\n";
}

function expireCleaningRaceExtension(string $checkoutId, string $when): bool
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse($when, 'UTC'));
    try {
        return app(CleaningV3LiveExtensionService::class)->compensateExpiredElectronicOffer($checkoutId);
    } finally {
        CarbonImmutable::setTestNow();
    }
}

function runCleaningExtensionRace(): void
{
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    auth()->setUser($admin);
    $version = CleaningV3CatalogVersion::query()->create(['title' => 'WP-04 event catalog']);
    $event = CleaningEventType::query()->create(['name' => 'Race event', 'slug' => 'wp04-race-event', 'is_active' => true]);
    $eventItem = $version->items()->create([
        'item_key' => 'event.qa', 'source_type' => 'event_type', 'source_id' => $event->id,
        'label_ar' => 'QA event', 'measurement_mode' => 'hour', 'is_enabled' => true, 'required' => false,
    ]);
    $eventItem->tariffRules()->create([
        'rule_key' => 'regular', 'cleaning_mode' => 'regular', 'scope_key' => 'whole',
        'quantity_min' => '1', 'quantity_max' => '471', 'unit_price' => '20000.00',
        'unit_effort_minutes' => '60.00', 'is_enabled' => true,
    ]);
    $publication = app(CleaningV3AdminCatalogPublication::class);
    $version = $publication->publish($version, app(CleaningV3CatalogReviewManifestService::class)->fingerprint($version));
    [$user, $draft] = cleaningRaceCustomer($version, 14);
    $draft['answers'] = [];
    unset($draft['cleaningMode']);
    $rule = ['catalogVersionKey' => $version->version_key, 'catalogRevision' => $version->published_digest,
        'appointmentKey' => 'race-event', 'eventItemKey' => 'event.qa', 'startDate' => now('Asia/Damascus')->addDays(14)->toDateString(),
        'startTime' => '08:00', 'durationMinutes' => 120, 'requiredWorkers' => 1];
    $preview = app()->call(app(CleaningV3EventSchedulePreviewController::class), ['request' => Request::create('/race/event', 'POST', $rule)]);
    requireCondition($preview->getStatusCode() === 200, 'C12 event schedule rejected: '.$preview->getContent());
    $draft['eventRule'] = $rule;
    $draft['appointments'] = array_map(fn (array $appointment): array => ['appointmentKey' => $appointment['appointmentKey'],
        'visits' => array_map(fn (array $visit): array => array_intersect_key($visit,
            array_flip(['occurrenceKey', 'scheduledDate', 'scheduledTime', 'durationMinutes', 'requiredWorkers'])), $appointment['visits'])],
        $preview->getData(true)['data']['appointments']);
    [$booking] = cleaningRacePaidBooking($user, $draft, 920120);
    $visit = $booking->sessions()->sole();
    auth()->setUser($admin);
    $request = app(CleaningV3OperationalFundingService::class)->review($booking->id, $visit->id);
    $pair = sodium_crypto_sign_keypair();
    $payload = array_intersect_key($request, array_flip(['bookingId', 'visitId', 'quoteId', 'pricingRevision', 'pricingDigest']));
    $payload += ['schemaVersion' => 1, 'provider' => 'wp04-isolated-custodian', 'owner' => 'cleaning_platform',
        'currency' => 'SYP', 'creditId' => 'wp04-extension-credit', 'allocationId' => (string) Str::uuid(),
        'grossCreditSyp' => $request['requiredFundingSyp'], 'reservedSyp' => $request['requiredFundingSyp'],
        'state' => 'reserved', 'supersedesAllocationId' => null,
        'issuedAt' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => now('UTC')->addHour()->format('Y-m-d\TH:i:s\Z')];
    ksort($payload);
    $signature = base64_encode(sodium_crypto_sign_detached(
        json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), sodium_crypto_sign_secretkey($pair),
    ));
    $funding = importCleaningRaceFunding(base64_encode(sodium_crypto_sign_publickey($pair)), $admin->id,
        json_encode(['payload' => $payload, 'signature' => $signature], JSON_THROW_ON_ERROR));
    requireCondition($funding['verified'], 'C12 starting visit funding was not verified');

    // The disposable runner starts from an already admitted visit to isolate extension behavior.
    $booking->forceFill(['property_details' => [...$booking->property_details, 'v3_admission_hold' => false]])->saveQuietly();
    DB::table('cleaning_v3_operational_approvals')->insert(['booking_id' => $booking->id, 'quote_id' => $request['quoteId'],
        'approved_by' => $admin->id, 'price_revision' => 1, 'visit_ids' => json_encode([$visit->id], JSON_THROW_ON_ERROR), 'approved_at' => now()]);
    $workerUser = User::factory()->create(['is_active' => true]);
    $worker = Worker::factory()->create(['user_id' => $workerUser->id]);
    $clockStart = CarbonImmutable::now('UTC')->subMinute()->startOfSecond();
    $visit->forceFill(['status' => 'in_progress', 'work_started_at' => $clockStart])->saveQuietly();
    $visit->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'in_progress',
        'accepted_at' => $clockStart, 'work_started_at' => $clockStart]);
    $clock = app(CleaningV3WorkClockCommandService::class);
    CarbonImmutable::setTestNow($clockStart);
    try {
        $clock->initializeApprovedVisit($booking->id, $visit->id);
        $pause = $clock->execute($booking->id, $visit->id, $user, 'request', 'race-event-pause', 1)['pauseRequestId'];
        CarbonImmutable::setTestNow($clockStart->addMilliseconds(500));
        try {
            $clock->execute($booking->id, $visit->id, $workerUser, 'approve', 'race-event-approve-pause', 2, $pause);
            throw new RuntimeException('Same-second approval closed a zero-length work interval');
        } catch (CleaningV3ClockTransitionException $e) {
            requireCondition($e->reasonCode === 'CLOCK_INTERVAL_NOT_READY', 'Unexpected same-second pause conflict');
        }
        requireCondition(DB::table('cleaning_work_intervals')->where('active_session_id', $visit->id)
            ->whereNull('ended_at')->exists() && (int) $visit->fresh()->clock_revision === 2,
            'Same-second approval changed the interval or consumed the command revision');
        CarbonImmutable::setTestNow($clockStart->addSecond());
        $clock->execute($booking->id, $visit->id, $workerUser, 'approve', 'race-event-approve-pause', 2, $pause);
    } finally {
        CarbonImmutable::setTestNow();
    }
    $extensions = app(CleaningV3LiveExtensionService::class);
    $offer = $extensions->quote($booking->id, $visit->id, $user, 30, 1, 3, 'race-event-extension');
    $extensions->confirm($booking->id, $visit->id, $offer['extensionId'], $user, $offer['signature'], $offer['newTotalSyp']);
    $extensions->decide($booking->id, $visit->id, $offer['extensionId'], $workerUser, 'approve');
    $checkout = cleaningRaceOperation(cleaningRaceInitiation($user, ['quoteId' => $offer['extensionId']]))['checkoutId'];
    $bill = cleaningRaceAttempt($checkout)->bill_no;
    requireCondition(cleaningRaceOperation(['finalize', $checkout]) === null, 'C12 finalized an unpaid extension');
    cleaningRaceCallback($bill, 4, 920121);
    $receipt = cleaningRaceOperation(['finalize', $checkout]);
    requireCondition($receipt['extensionStatus'] === 'awaiting_funding', 'C12 extension skipped replacement funding');
    $when = CarbonImmutable::parse(DB::table('cleaning_v3_live_extension_quotes')->where('id', $offer['extensionId'])
        ->value('expires_at'), 'UTC')->addSecond()->toIso8601String();

    // Recovery may find a duplicate paid event while the expired offer is being compensated.
    $eventId = acceptCleaningRaceEvent($bill, 4, 920121);
    DB::table('customer_payment_events')->where('id', $eventId)->update(['state' => 'pending']);
    [$callback, $expiry] = race(['process-event', (string) $eventId], ['expire-extension', $checkout, $when],
        ['customer_payment_checkouts', $checkout]);
    $refund = DB::table('customer_payment_refunds')->where('checkout_id', $checkout)->sole();
    requireCondition($callback['ok'] && $expiry['ok'] && $expiry['result'] === true
        && ! expireCleaningRaceExtension($checkout, $when)
        && $refund->state === 'reserved' && (string) $refund->amount === $offer['additionalAmountSyp']
        && (int) $visit->fresh()->price_revision === 1 && (float) $visit->fresh()->duration_hours === 2.0
        && $booking->fresh()->payment_change_hold_id === null, 'C12 changed execution or duplicated compensation');
    echo "PASS C12 paid extension inbox replay against offer expiry reserved one refund and preserved the original visit\n";
}

function runCleaningInterruption(CleaningV3CatalogVersion $version): void
{
    [$user, $form] = cleaningRaceCustomer($version, 10);
    $quote = cleaningRaceQuote($user, $form);
    $start = cleaningRaceInitiation($user, $quote);
    $process = new Process([PHP_BINARY, '-d', 'xdebug.mode=off', __DIR__.'/wp02_mysql_races.php', 'worker', ...$start],
        dirname(__DIR__, 2), ['SHAM_CASH_WP04_INTERRUPT_CREATE' => '1'], "GO\n", 30);
    requireCondition($process->run() === 71, 'C15 process did not stop at the simulated provider boundary');
    $checkout = DB::table('customer_payment_checkouts')->where('quote_id', $quote['quoteId'])->sole();
    $attempt = cleaningRaceAttempt($checkout->id);
    requireCondition($attempt->state === 'creating' && ! $attempt->mapping_verified
        && cleaningRaceOperation($start)['checkoutId'] === $checkout->id, 'C15 lost durable original identity');
    cleaningRaceCallback($attempt->bill_no, 4, 920015);
    DB::table('customer_payment_attempts')->where('id', $attempt->id)->update(['fallback_due_at' => now()->subSecond()]);
    putenv('SHAM_CASH_WP04_FALLBACK_TRAN=920015');
    try {
        cleaningRaceOperation(['fallback', $attempt->id]);
    } finally {
        putenv('SHAM_CASH_WP04_FALLBACK_TRAN');
    }
    cleaningRaceCallback($attempt->bill_no, 4, 920015);
    $receipt = cleaningRaceOperation(['finalize', $checkout->id]);
    requireCondition($receipt !== null && cleaningRaceAttempt($checkout->id)->provider_tran_id === '920015'
        && DB::table('cleaning_bookings')->where('payment_checkout_id', $checkout->id)->count() === 1
        && DB::table('customer_payment_allocations')->where('checkout_id', $checkout->id)->count() === 1
        && DB::table('wp02_race_provider_calls')->where('bill_no', $attempt->bill_no)->count() === 2, 'C15 interrupted checkout failed recovery');
    echo "PASS C15 interrupted create recovered original bill via one lookup and one booking\n";
}
