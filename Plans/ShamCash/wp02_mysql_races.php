<?php

declare(strict_types=1);

// WP-02 real-MySQL race evidence. Only the disposable server started by
// wp02_mysql_verify.ps1 is eligible. No existing local or production DB.
use App\Models\User;
use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\PaidCheckoutFinalizer;
use App\Services\Payments\PaymentCheckoutDomain;
use App\Services\Payments\PaymentRefundService;
use App\Services\Payments\ShamCashAccount;
use App\Services\Payments\ShamCashJweService;
use App\Services\Payments\ShamCashProviderEvent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

$commerce = getenv('SHAM_CASH_WP03_EPHEMERAL') === '1';
$cleaning = getenv('SHAM_CASH_WP04_RACES') === '1';
$refunds = getenv('SHAM_CASH_WP07_RACES') === '1';
$phase = $commerce ? 'WP03' : 'WP02';
$port = $commerce ? 33318 : 33317;
$database = $commerce ? 'shamcash_wp03_test' : 'shamcash_wp02_test';
if (PHP_SAPI !== 'cli' || getenv('SHAM_CASH_'.$phase.'_EPHEMERAL') !== '1') {
    exit(2);
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$cfg = config('database.connections.mysql');
if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || ($cfg['host'] ?? null) !== '127.0.0.1' || (int) ($cfg['port'] ?? 0) !== $port
    || ($cfg['database'] ?? null) !== $database || ! empty($cfg['url'])) {
    fwrite(STDERR, "BLOCKED: not the isolated payment verification database.\n");
    exit(2);
}
$server = DB::selectOne('SELECT DATABASE() AS db, @@port AS port, @@datadir AS datadir, VERSION() AS version');
$normalizePath = static fn (string $path): string => mb_strtolower(mb_rtrim(str_replace('\\', '/', $path), '/'));
if ($server->db !== $database || (int) $server->port !== $port
    || $normalizePath($server->datadir) !== $normalizePath((string) getenv('SHAM_CASH_'.$phase.'_DATADIR'))) {
    fwrite(STDERR, "BLOCKED: server identity mismatch.\n");
    exit(2);
}

const TEST_KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';
config([
    'shamcash.checkout_enabled' => true, 'shamcash.sandbox_enabled' => true,
    'shamcash.sandbox.base_url' => 'https://sandbox.example.test',
    'shamcash.sandbox.api_host' => 'sandbox.example.test',
    'shamcash.sandbox.payment_host' => 'checkout.example.test',
    'shamcash.sandbox.agent_key' => 'race-test-agent',
    'shamcash.sandbox.encryption_key' => TEST_KEY,
    'shamcash.sandbox.callback_url' => 'https://dllni.example.test/api/webhooks/shamcash',
    'shamcash.sandbox.redirect_url' => 'https://dllni.example.test/payments/shamcash/return',
    'telescope.enabled' => false,
    'services.dallelni_search.meal_index_enabled' => false,
    'shamcash.commerce_required' => $commerce,
    'shamcash.refunds_enabled' => $refunds,
    'shamcash.reconciliation_enabled' => $refunds,
    'restaurant-promotions.enabled' => false,
    'supermarket-promotions.enabled' => false,
]);
if ($cleaning) {
    require __DIR__.'/wp04_mysql_races.php';
    configureCleaningRaces();
}
Illuminate\Support\Facades\Queue::fake();
Illuminate\Support\Facades\Notification::fake();
if (! $commerce) {
    app()->instance('customer-payment.domain.restaurant', new class implements PaymentCheckoutDomain
    {
        public function prepare(int $userId, string $quoteId, string $checkoutId): array
        {
            // Deliberately overlap both initiations while the real owner row is locked.
            usleep(150000);

            return ['subject' => 'race-cart', 'purpose' => 'initial', 'fingerprint' => hash('sha256', $quoteId),
                'amount' => '12.30', 'currencyId' => 2, 'reservation' => ['id' => $checkoutId]];
        }

        public function finalize(object $checkout): array
        {
            usleep(150000);
            $id = (string) Str::uuid();
            DB::table('wp02_race_orders')->insert(['id' => $id, 'checkout_id' => $checkout->id]);

            return ['receipt' => ['orderIds' => [$id]], 'allocations' => [['type' => 'test', 'id' => $id, 'amount' => '12.30']]];
        }

        public function release(object $checkout): void {}
    });
}
Http::preventStrayRequests();
Http::fake(['https://sandbox.example.test/*' => function (Request $request) {
    $payload = app(ShamCashJweService::class)->decrypt($request['encData'], TEST_KEY, now()->timestamp);
    if (getenv('SHAM_CASH_WP04_RACES') === '1') {
        return cleaningRaceProvider($request, $payload);
    }
    if (getenv('SHAM_CASH_WP07_RACES') === '1') {
        if (str_ends_with($request->url(), '/refundBill')) {
            $refund = DB::table('customer_payment_refunds')->sole();
            requireCondition($payload['idempotencyKey'] === $refund->provider_idempotency_key
                && App\Services\Payments\ShamCashAmount::normalize((string) $payload['amount']) === '12000.00',
                'Refund wire identity/amount mismatch');
            DB::table('wp02_race_provider_calls')->insert(['bill_no' => $payload['billNo']]);
            usleep(300000);

            return Http::response(['result' => 2500, 'succeeded' => true, 'data' => ['tranId' => 99170002]]);
        }
        if (str_ends_with($request->url(), '/getTransactions')) {
            $bill = DB::table('customer_payment_attempts')->sole()->bill_no;
            $rows = [
                ['billNo' => $bill, 'tranId' => 99170001, 'tranTypeId' => 1, 'amount' => '12000.00', 'currencyId' => 2],
                ['billNo' => $bill, 'tranId' => 99170002, 'tranTypeId' => 2, 'amount' => '12000.00', 'currencyId' => 2],
            ];
            $rows = array_values(array_filter($rows, fn ($row) => $row['tranId'] > ($payload['afterTranId'] ?? 0)));
            usleep(300000);

            return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                'list' => $rows, 'hasMore' => false, 'lastReturnedTranId' => $rows === [] ? 0 : end($rows)['tranId'],
            ]]);
        }
    }
    DB::table('wp02_race_provider_calls')->insert(['bill_no' => $payload['billNo']]);
    usleep(200000);

    return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
        'billNo' => $payload['billNo'], 'statusId' => 1, 'tranId' => null,
        'amount' => number_format((float) $payload['amount'], 2, '.', ''), 'currencyId' => $payload['currencyId'], 'refunds' => [],
        'paymentUrl' => 'https://checkout.example.test/pay',
    ]]);
}]);

function requireCondition(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? '') === 'worker') {
    echo 'READY '.DB::selectOne('SELECT CONNECTION_ID() AS id')->id."\n";
    flush();
    if (mb_trim((string) fgets(STDIN)) !== 'GO') {
        exit(2);
    }
    try {
        $mode = $argv[2];
        $result = $cleaning ? cleaningRaceOperation(array_slice($argv, 2)) : match ($mode) {
            'initiate' => app(CustomerPaymentService::class)->initiate((int) $argv[3], $argv[6] ?? 'restaurant', $argv[4], $argv[5]),
            'callback' => (function (): array {
                global $argv;
                $jwe = app(ShamCashJweService::class);
                $event = ShamCashProviderEvent::decode($jwe, $jwe->encrypt(
                    ['billNo' => $argv[3], 'statusId' => 4, 'tranId' => (int) ($argv[4] ?? 50001)], TEST_KEY, now()->timestamp,
                ), TEST_KEY, now()->timestamp);
                $service = app(CustomerPaymentService::class);
                $service->acceptEvent($event, ShamCashAccount::sandbox());
                $id = DB::table('customer_payment_events')->where('bill_no', $argv[3])->value('id');
                $service->processEvent((int) $id);

                return ['eventId' => $id];
            })(),
            'finalize' => app(PaidCheckoutFinalizer::class)->finalize($argv[3]),
            'refund' => ['refundId' => app(PaymentRefundService::class)->reserve($argv[3], $argv[4], '7.00', $argv[5], 'test_cancel')],
            'execute-refund' => app(App\Services\Payments\PaymentRefundExecutor::class)->execute($argv[3]),
            'reconcile-transactions' => app(App\Services\Payments\PaymentReconciliationService::class)->run(),
            'customer-cancel' => app(Modules\User\Services\UserOrderHubService::class)->cancel((int) $argv[3], 'restaurant', (int) $argv[4], 'Race cancellation'),
            default => throw new RuntimeException('Unknown race mode'),
        };
        echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (HttpException $e) {
        echo json_encode(['ok' => false, $e->getStatusCode() === 409 ? 'conflict' : 'error' => $e->getMessage()], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Illuminate\Validation\ValidationException $e) {
        echo json_encode(['ok' => false, 'validation' => array_keys($e->errors())], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e::class, 'message' => $e->getMessage()], JSON_THROW_ON_ERROR).PHP_EOL;
        exit(1);
    }
    exit(0);
}

/** Run two independent PHP processes and release a start barrier together. */
function race(array $one, array $two, ?array $lock = null): array
{
    $workers = [];
    $connections = [];
    try {
        if ($lock !== null) {
            DB::beginTransaction();
            requireCondition(DB::table($lock[0])->where('id', $lock[1])->lockForUpdate()->first() !== null,
                'Missing row for transaction barrier');
        }
        foreach ([$one, $two] as $args) {
            $pipes = [];
            $proc = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, 'worker', ...$args],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
            requireCondition(is_resource($proc), 'Could not start race process');
            $workers[] = [$proc, $pipes];
        }
        foreach ($workers as [$proc, $pipes]) {
            stream_set_timeout($pipes[1], 25);
            requireCondition(preg_match('/^READY (\d+)$/', mb_trim((string) fgets($pipes[1])), $match) === 1,
                'Worker did not reach barrier');
            $connections[] = (int) $match[1];
        }
        requireCondition(count(array_unique($connections)) === 2, 'Workers shared a MySQL connection');
        foreach ($workers as [$proc, $pipes]) {
            fwrite($pipes[0], "GO\n");
            fclose($pipes[0]);
        }
        if ($lock !== null) {
            waitForCleaningRace(static function () use ($connections): bool {
                $waiters = DB::selectOne('SELECT COUNT(DISTINCT t.PROCESSLIST_ID) AS total
                    FROM performance_schema.data_lock_waits w
                    JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID
                    WHERE t.PROCESSLIST_ID IN (?, ?)', $connections);

                return (int) $waiters->total === 2;
            }, 'Both workers must be waiting on InnoDB locks simultaneously');
            DB::commit();
        }
        $results = [];
        foreach ($workers as [$proc, $pipes]) {
            $line = fgets($pipes[1]);
            requireCondition(is_string($line), 'Worker did not return result');
            $results[] = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        if ($lock !== null && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($workers as [$proc, $pipes]) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($proc)) {
                if (proc_get_status($proc)['running']) {
                    proc_terminate($proc);
                }
                proc_close($proc);
            }
        }
    }
}

function commerceQuote(User $user, string $section, int $cartId, ?string $coupon = null): string
{
    $selection = ['fulfillmentType' => 'pickup', 'receiveMode' => 'immediate', 'scheduledAt' => null,
        'couponCode' => $coupon, 'note' => null, 'addressId' => null];
    $pipeline = $section === 'restaurant'
        ? app(Modules\User\Services\UserRestaurantCheckoutPipelineService::class)
        : app(Modules\User\Services\UserSupermarketCheckoutPipelineService::class);
    $preview = $pipeline->preview((int) $user->id, $cartId, ...$selection);

    return app(Modules\User\Services\CommerceCheckoutQuoteService::class)->issue(
        (int) $user->id, $section, $cartId, $selection, $preview['amounts'], $preview['pricingFingerprint'] ?? null,
    )['quoteId'];
}

function supermarketRaceCart(User $user, Modules\Supermarket\Models\SmProduct $product, int $quantity): int
{
    $cart = Modules\Supermarket\Models\SmCart::query()->create(['user_id' => $user->id, 'store_id' => $product->store_id]);
    Modules\Supermarket\Models\SmCartItem::query()->create([
        'cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $product->price,
    ]);

    return (int) $cart->id;
}

function restaurantRaceCart(User $user, Modules\Resturants\Models\Product $product): int
{
    $cart = Modules\Resturants\Models\Cart::query()->create(['user_id' => $user->id, 'restaurant_id' => $product->restaurant_id]);
    Modules\Resturants\Models\CartItem::query()->create([
        'cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => 1,
        'unit_price' => $product->price, 'total_price' => $product->price, 'signature_hash' => 'race-'.$cart->id,
    ]);

    return (int) $cart->id;
}

function runCommerceRaces(): void
{
    $owner = User::factory()->create();
    $store = Modules\Supermarket\Models\SmStore::factory()->create(['is_active' => true, 'is_temporarily_closed' => false, 'suspension_until' => null]);
    $product = Modules\Supermarket\Models\SmProduct::factory()->create([
        'store_id' => $store->id, 'price' => 9000, 'discounted_price' => null,
        'stock_quantity' => 3, 'is_available' => true, 'expires_at' => null,
    ]);
    $cartId = supermarketRaceCart($owner, $product, 2);
    $quote = commerceQuote($owner, 'supermarket', $cartId);
    $identity = ['initiate', (string) $owner->id, $quote, 'wp03-same-key-0001', 'supermarket'];
    [$one, $two] = race($identity, $identity);
    requireCondition($one['ok'] && $two['ok'] && $one['result']['checkoutId'] === $two['result']['checkoutId'], 'Commerce same-key race failed');
    $checkout = $one['result']['checkoutId'];
    requireCondition((int) $product->fresh()->stock_quantity === 1, 'Duplicate commerce stock hold');
    requireCondition(DB::table('wp02_race_provider_calls')->count() === 1, 'Duplicate commerce bill call');
    echo "PASS WP03 actual supermarket same-key initiation and stock hold\n";
    $bill = DB::table('customer_payment_attempts')->where('checkout_id', $checkout)->value('bill_no');
    [$one, $two] = race(['callback', $bill, '99130001'], ['callback', $bill, '99130001']);
    requireCondition($one['ok'] && $two['ok'], 'Commerce callback race failed');
    [$one, $two] = race(['finalize', $checkout], ['finalize', $checkout]);
    requireCondition($one['ok'] && $two['ok'] && $one['result'] !== null && $one['result'] === $two['result'], 'Commerce finalizer race failed');
    requireCondition(DB::table('sm_orders')->where('payment_checkout_id', $checkout)->count() === 1
        && (int) $product->fresh()->stock_quantity === 1, 'Commerce duplicated paid order or stock decrement');
    echo "PASS WP03 actual supermarket callback and concurrent finalization\n";

    $product2 = Modules\Supermarket\Models\SmProduct::factory()->create([
        'store_id' => $store->id, 'price' => 9000, 'discounted_price' => null,
        'stock_quantity' => 3, 'is_available' => true, 'expires_at' => null,
    ]);
    $a = User::factory()->create();
    $b = User::factory()->create();
    $qa = commerceQuote($a, 'supermarket', supermarketRaceCart($a, $product2, 2));
    $qb = commerceQuote($b, 'supermarket', supermarketRaceCart($b, $product2, 2));
    [$one, $two] = race(['initiate', (string) $a->id, $qa, 'wp03-stock-race-001', 'supermarket'],
        ['initiate', (string) $b->id, $qb, 'wp03-stock-race-002', 'supermarket']);
    requireCondition((int) $one['ok'] + (int) $two['ok'] === 1
        && (int) $product2->fresh()->stock_quantity === 1, 'Last-stock race not serialized');
    requireCondition(DB::table('wp02_race_provider_calls')->count() === 2, 'Unexpected bill call for insufficient stock');
    echo "PASS WP03 two customers competing for last supermarket stock\n";

    $restaurant = Modules\Resturants\Models\Restaurant::factory()->create(['is_active' => true]);
    $meal = Modules\Resturants\Models\Product::factory()->create([
        'restaurant_id' => $restaurant->id, 'price' => 12000, 'discounted_price' => null,
        'catalog_role' => 'independent', 'is_available' => true,
    ]);
    $coupon = App\Models\PlatformCoupon::query()->create([
        'code' => 'WP03RACECOUPON', 'title_ar' => 'Race', 'description_ar' => 'Race',
        'section' => 'restaurant', 'discount_type' => 'fixed', 'discount_value' => 1000,
        'audience_type' => 'all_users', 'funding_type' => 'merchant', 'total_usage_limit' => 1,
        'per_user_usage_limit' => 1, 'used_count' => 0, 'is_active' => true,
    ]);
    $a = User::factory()->create();
    $b = User::factory()->create();
    $qa = commerceQuote($a, 'restaurant', restaurantRaceCart($a, $meal), $coupon->code);
    $qb = commerceQuote($b, 'restaurant', restaurantRaceCart($b, $meal), $coupon->code);
    [$one, $two] = race(['initiate', (string) $a->id, $qa, 'wp03-coupon-race-01', 'restaurant'],
        ['initiate', (string) $b->id, $qb, 'wp03-coupon-race-02', 'restaurant']);
    requireCondition((int) $one['ok'] + (int) $two['ok'] === 1, 'Coupon capacity race not serialized');
    $winner = $one['ok'] ? $one : $two;
    $payer = $one['ok'] ? $a : $b;
    $checkout = $winner['result']['checkoutId'];
    requireCondition(DB::table('wp02_race_provider_calls')->count() === 3, 'Duplicate coupon bill');
    echo "PASS WP03 real coupon last-use reservation race\n";
    $bill = DB::table('customer_payment_attempts')->where('checkout_id', $checkout)->value('bill_no');
    [$one, $two] = race(['callback', $bill, '99130002'], ['callback', $bill, '99130002']);
    requireCondition($one['ok'] && $two['ok'], 'Restaurant callback race failed');
    $receipt = app(PaidCheckoutFinalizer::class)->finalize($checkout);
    requireCondition($receipt !== null && (int) $coupon->fresh()->used_count === 1, 'Restaurant paid coupon finalization failed');
    $cancel = ['customer-cancel', (string) $payer->id, (string) $receipt['orderId']];
    [$one, $two] = race($cancel, $cancel);
    requireCondition($one['ok'] && $two['ok']
        && DB::table('customer_payment_refunds')->where('checkout_id', $checkout)->count() === 1,
        'Concurrent cancellation/refund failed');
    echo "PASS WP03 real restaurant cancellation/refund race\n";
}

try {
    // All tables are created only inside the ephemeral DB by the guarded runner.
    Schema::create('wp02_race_orders', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->uuid('checkout_id')->unique();
    });
    Schema::create('wp02_race_provider_calls', function (Blueprint $table): void {
        $table->id();
        $table->string('bill_no', 100);
    });
    if ($cleaning) {
        runCleaningRaces();
        echo 'MySQL '.$server->version." cleaning race suite passed.\n";
        exit(0);
    }
    if ($refunds) {
        $owner = User::factory()->create();
        $restaurant = Modules\Resturants\Models\Restaurant::factory()->create(['is_active' => true]);
        $meal = Modules\Resturants\Models\Product::factory()->create([
            'restaurant_id' => $restaurant->id, 'price' => 12000, 'discounted_price' => null,
            'catalog_role' => 'independent', 'is_available' => true,
        ]);
        $quote = commerceQuote($owner, 'restaurant', restaurantRaceCart($owner, $meal));
        $payment = app(CustomerPaymentService::class)->initiate((int) $owner->id, 'restaurant', $quote, 'wp07-refund-race-key');
        $checkout = $payment['checkoutId'];
        $bill = DB::table('customer_payment_attempts')->where('checkout_id', $checkout)->value('bill_no');
        [$one, $two] = race(['callback', $bill, '99170001'], ['callback', $bill, '99170001']);
        requireCondition($one['ok'] && $two['ok'], 'WP07 paid callback fixture failed');
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($checkout);
        requireCondition($receipt !== null, 'WP07 order fixture failed');
        app(Modules\User\Services\UserOrderHubService::class)->cancel((int) $owner->id, 'restaurant', (int) $receipt['orderId'], 'Race refund cancellation');
        $refund = DB::table('customer_payment_refunds')->where('checkout_id', $checkout)->sole();
        [$one, $two] = race(['execute-refund', $refund->id], ['execute-refund', $refund->id]);
        requireCondition($one['ok'] && $two['ok']
            && DB::table('wp02_race_provider_calls')->count() === 2
            && DB::table('customer_payment_refunds')->where('id', $refund->id)->value('state') === 'submitted',
            'Duplicate refund submission or invalid claim');
        echo "PASS WP07 two-process refund claim: one provider refund call\n";
        [$one, $two] = race(['reconcile-transactions'], ['reconcile-transactions']);
        requireCondition($one['ok'] && $two['ok']
            && DB::table('customer_payment_provider_transactions')->where('state', 'matched')->count() === 2
            && DB::table('customer_payment_refunds')->where('id', $refund->id)->value('state') === 'confirmed',
            'Concurrent reconciliation failed');
        requireCondition(app(PaidCheckoutFinalizer::class)->finalize($checkout) === $receipt
            && DB::table('orders')->where('payment_checkout_id', $checkout)->count() === 1,
            'Refund reconciliation changed original order receipt');
        echo "PASS WP07 two-process transaction reconciliation: one confirmed refund and immutable receipt\n";
        echo 'MySQL '.$server->version." refund race suite passed.\n";
        exit(0);
    }
    if ($commerce) {
        runCommerceRaces();
        echo 'MySQL '.$server->version.": 5 commerce race groups passed.\n";
        exit(0);
    }
    $owner = User::factory()->create();
    $quote = (string) Str::uuid();
    $identity = ['initiate', (string) $owner->id, $quote, 'race-initiate-key-001'];
    [$first, $second] = race($identity, $identity);
    requireCondition($first['ok'] && $second['ok'], 'Duplicate initiation failed');
    $checkoutId = $first['result']['checkoutId'];
    requireCondition($checkoutId === $second['result']['checkoutId'], 'Different checkout IDs');
    requireCondition(DB::table('customer_payment_attempts')->count() === 1, 'Duplicate bill rows');
    requireCondition(DB::table('wp02_race_provider_calls')->count() === 1, 'Duplicate provider calls');
    echo "PASS MySQL concurrent same-key initiation: one bill, one provider call\n";

    $bill = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->value('bill_no');
    [$first, $second] = race(['callback', $bill], ['callback', $bill]);
    requireCondition($first['ok'] && $second['ok'], 'Callback race failed');
    requireCondition(DB::table('customer_payment_events')->count() === 1, 'Duplicate callback evidence');
    requireCondition(DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->value('state') === 'paid', 'Paid not recorded');
    echo "PASS MySQL concurrent duplicate callbacks: one inbox event, paid once\n";

    [$first, $second] = race(['finalize', $checkoutId], ['finalize', $checkoutId]);
    requireCondition($first['ok'] && $second['ok'] && $first['result'] !== null
        && $first['result'] === $second['result'], 'Finalizer receipt mismatch');
    requireCondition(DB::table('wp02_race_orders')->count() === 1, 'Duplicate order');
    requireCondition(DB::table('customer_payment_allocations')->count() === 1, 'Duplicate allocation');
    echo "PASS MySQL concurrent finalization: one test order, allocation and receipt\n";

    $allocation = DB::table('customer_payment_allocations')->where('checkout_id', $checkoutId)->value('id');
    [$first, $second] = race(['refund', $checkoutId, $allocation, 'race-refund-intent-001'],
        ['refund', $checkoutId, $allocation, 'race-refund-intent-002']);
    requireCondition((int) $first['ok'] + (int) $second['ok'] === 1, 'Refund ceiling race not serialized');
    requireCondition(DB::table('customer_payment_refunds')->where('checkout_id', $checkoutId)->count() === 1, 'Duplicate refund intent');
    echo "PASS MySQL concurrent refund reservations: one accepted, one ceiling conflict\n";

    $owner2 = User::factory()->create();
    [$first, $second] = race(['initiate', (string) $owner2->id, (string) Str::uuid(), 'race-new-quote-key-01'],
        ['initiate', (string) $owner2->id, (string) Str::uuid(), 'race-new-quote-key-02']);
    requireCondition((int) $first['ok'] + (int) $second['ok'] === 1, 'Concurrent subject guard failed');
    requireCondition(DB::table('customer_payment_checkouts')->where('user_id', $owner2->id)->count() === 1, 'Duplicate active subject');
    requireCondition(DB::table('wp02_race_provider_calls')->count() === 2, 'Unexpected provider calls');
    echo "PASS MySQL concurrent different-key/different-quote initiation: one active subject\n";
    echo 'MySQL '.$server->version.": 5 races passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL MySQL race: '.$e->getMessage().PHP_EOL);
    exit(1);
}
