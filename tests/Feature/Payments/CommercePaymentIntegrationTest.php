<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\PlatformCoupon;
use App\Models\User;
use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\PaidCheckoutFinalizer;
use App\Services\Payments\ShamCashJweService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Resturants\Models\Cart;
use Modules\Resturants\Models\CartItem;
use Modules\Resturants\Models\InventoryItem;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Product;
use Modules\Resturants\Models\Restaurant;
use Modules\Resturants\Services\RestaurantInventoryConsumptionService;
use Modules\Resturants\Services\RestaurantOwnerOrderItemService;
use Modules\Supermarket\Models\SmCart;
use Modules\Supermarket\Models\SmCartItem;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmProduct;
use Modules\Supermarket\Models\SmStore;
use Modules\User\Models\UserAddress;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class CommercePaymentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    private User $customer;

    private bool $executeCompensationRefund = false;

    private static bool $preparedSchemaUsed = false;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        config([
            'shamcash.checkout_enabled' => true,
            'shamcash.commerce_required' => true,
            'shamcash.sandbox_enabled' => true,
            'shamcash.sandbox.base_url' => 'https://sandbox.example.test',
            'shamcash.sandbox.api_host' => 'sandbox.example.test',
            'shamcash.sandbox.payment_host' => 'checkout.example.test',
            'shamcash.sandbox.agent_key' => 'test-agent',
            'shamcash.sandbox.encryption_key' => self::KEY,
            'shamcash.sandbox.callback_url' => 'https://dllni.example.test/api/webhooks/shamcash',
            'shamcash.sandbox.redirect_url' => 'https://dllni.example.test/payments/shamcash/return',
            'telescope.enabled' => false,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://sandbox.example.test/*' => function (Request $request) {
            $payload = app(ShamCashJweService::class)->decrypt($request['encData'], self::KEY, now()->timestamp);

            if ($this->executeCompensationRefund && str_ends_with($request->url(), '/refundBill')) {
                self::assertSame('18000.00', \App\Services\Payments\ShamCashAmount::normalize((string) $payload['amount']));
                $refund = DB::table('customer_payment_refunds')->sole();
                self::assertSame($refund->provider_idempotency_key, $payload['idempotencyKey']);
                self::assertSame(DB::table('customer_payment_attempts')->sole()->bill_no, $payload['billNo']);

                return Http::response(['result' => 2500, 'succeeded' => true, 'data' => ['tranId' => 991235]]);
            }
            if ($this->executeCompensationRefund && str_ends_with($request->url(), '/getTransactions')) {
                $bill = DB::table('customer_payment_attempts')->sole()->bill_no;

                return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                    'list' => [
                        ['billNo' => $bill, 'tranId' => 991234, 'tranTypeId' => 1, 'amount' => '18000.00', 'currencyId' => 2],
                        ['billNo' => $bill, 'tranId' => 991235, 'tranTypeId' => 2, 'amount' => '18000.00', 'currencyId' => 2],
                    ],
                    'hasMore' => false, 'lastReturnedTranId' => 991235,
                ]]);
            }

            return Http::response([
                'result' => 2500, 'succeeded' => true, 'data' => [
                    'billNo' => $payload['billNo'], 'statusId' => 1, 'tranId' => null,
                    'amount' => number_format((float) $payload['amount'], 2, '.', ''),
                    'currencyId' => $payload['currencyId'], 'refunds' => [],
                    'paymentUrl' => 'https://checkout.example.test/pay',
                ],
            ]);
        }]);
        $this->customer = User::factory()->create();
        Sanctum::actingAs($this->customer);
    }

    public function test_restaurant_uses_real_writer_after_verified_payment_even_after_review_quote_expiry(): void
    {
        [$cart] = $this->restaurantCart();
        $quote = $this->quote('restaurant', $cart->id);
        $path = '/api/v1/user/restaurants/carts/'.$cart->id.'/orders';
        $this->postJson($path, ['fulfillmentType' => 'pickup', 'receiveMode' => 'immediate', 'quoteId' => $quote])->assertStatus(409);
        $payment = $this->start('restaurant', $quote);
        self::assertSame('awaiting_payment', $payment['state']);
        self::assertSame('12000.00', $payment['amount']);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('commerce_checkout_receipts', 0);
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
        $this->travel(6)->minutes();
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        self::assertNotNull($receipt);
        $order = Order::findOrFail($receipt['orderId']);
        self::assertSame('12000.00', $order->total_amount);
        self::assertSame($payment['checkoutId'], $order->payment_checkout_id);
        $projection = \App\Services\Payments\OperationalCustomerPayment::merchant($order);
        self::assertSame('sham_cash', $projection['method']);
        self::assertSame('paid', $projection['status']);
        self::assertFalse($projection['requiresCustomerCollection']);
        self::assertSame(['method', 'status', 'requiresCustomerCollection', 'labelAr'], array_keys($projection));
        self::assertSame($projection, \Modules\Resturants\Http\Resources\OrderResource::make($order)->resolve()['customerPayment']);
        $delivery = new \Modules\Delivery\Models\DeliveryOrder(['source_type' => 'restaurant_order', 'source_id' => $order->id]);
        $delivery->setRelation('source', $order);
        self::assertSame($projection, \App\Services\Payments\OperationalCustomerPayment::delivery($delivery));
        $delivery->setRelation('source', null);
        self::assertSame('review_required', \App\Services\Payments\OperationalCustomerPayment::delivery($delivery)['status']);
        self::assertSame('unknown', \App\Services\Payments\OperationalCustomerPayment::merchant(new Order)['status']);
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('commerce_checkout_receipts', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        $this->assertDatabaseMissing('carts', ['id' => $cart->id]);
        Http::assertSentCount(1);
    }

    public function test_supermarket_holds_stock_before_bill_transfers_once_and_replays(): void
    {
        [$cart, $product] = $this->supermarketCart();
        $quote = $this->quote('supermarket', $cart->id);
        $payment = $this->start('supermarket', $quote);
        self::assertSame('awaiting_payment', $payment['state']);
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('sm_orders', 0);
        $this->postJson('/api/v1/user/supermarket/carts/'.$cart->id.'/orders', [
            'fulfillmentType' => 'pickup', 'receiveMode' => 'immediate', 'quoteId' => $quote,
        ])->assertStatus(409);
        self::assertSame($payment['checkoutId'], $this->start('supermarket', $quote)['checkoutId']);
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        self::assertNotNull($receipt);
        self::assertSame('18000.00', SmOrder::findOrFail($receipt['orderId'])->total_amount);
        self::assertSame('paid', \Modules\Supermarket\Http\Resources\SmOrderResource::make(SmOrder::findOrFail($receipt['orderId']))->resolve()['customerPayment']['status']);
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('sm_orders', 1);
        $this->assertDatabaseCount('customer_payment_allocations', 1);
        Http::assertSentCount(1);
    }

    public function test_definitive_expiry_releases_held_stock_once(): void
    {
        [$cart, $product] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        $this->event($payment, 3, null);
        $this->event($payment, 3, null);
        self::assertSame(6, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('sm_orders', 0);
        $this->assertDatabaseHas('customer_payment_checkouts', ['id' => $payment['checkoutId'], 'state' => 'expired_unpaid']);
        $this->assertDatabaseHas('sm_carts', ['id' => $cart->id]);
    }

    public function test_cart_is_frozen_until_definitive_expiry(): void
    {
        [$cart, $product, $item] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        try {
            $item->update(['quantity' => 3]);
            self::fail('Held cart cannot be mutated.');
        } catch (ConflictHttpException $e) {
            self::assertSame('PAYMENT_CART_LOCKED', $e->getMessage());
        }
        self::assertSame(2, (int) $item->fresh()->quantity);
        self::assertSame($payment['checkoutId'], $cart->fresh()->payment_hold_checkout_id);
        $this->event($payment, 3, null);
        self::assertNull($cart->fresh()->payment_hold_checkout_id);
        $item->fresh()->update(['quantity' => 3]);
        self::assertSame(3, (int) $item->fresh()->quantity);
    }

    public function test_recipe_hold_transfers_to_existing_consumption_and_acceptance_never_deducts_twice(): void
    {
        [$cart, $product] = $this->restaurantCart();
        $ingredient = InventoryItem::query()->create([
            'restaurant_id' => $cart->restaurant_id, 'name' => 'Test ingredient', 'unit' => 'kg',
            'quantity' => '5.0000', 'minimum_limit' => '0.0000', 'unit_cost' => '1.00',
        ]);
        $product->inventoryItems()->attach($ingredient->id, ['quantity_used' => '0.7500']);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id));
        self::assertSame('4.2500', $ingredient->fresh()->quantity);
        $this->assertDatabaseCount('restaurant_order_inventory_consumptions', 0);
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        self::assertNotNull($receipt);
        $order = Order::findOrFail($receipt['orderId']);
        $this->assertDatabaseCount('restaurant_order_inventory_consumptions', 1);
        DB::transaction(fn () => app(RestaurantInventoryConsumptionService::class)->consume($order));
        self::assertSame('4.2500', $ingredient->fresh()->quantity);
        app(RestaurantInventoryConsumptionService::class)->restore($order);
        app(RestaurantInventoryConsumptionService::class)->restore($order);
        self::assertSame('5.0000', $ingredient->fresh()->quantity);
    }

    public function test_other_supermarket_sales_do_not_invalidate_held_stock_price(): void
    {
        [$cart, $product] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        // A different paid order consumes one of the unreserved units.
        $product->update(['stock_quantity' => 3]);
        $this->event($payment);
        self::assertNotNull(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
        self::assertSame(3, (int) $product->fresh()->stock_quantity);
    }

    public function test_changed_price_rolls_back_real_writer_and_retains_stock_hold(): void
    {
        [$cart, $product] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        $product->update(['price' => 10000]);
        $this->event($payment, inline: false);
        try {
            app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
            self::fail('Changed paid quote must not create an order.');
        } catch (ConflictHttpException $e) {
            self::assertSame('QUOTE_CHANGED', $e->getMessage());
        }
        $this->assertDatabaseCount('sm_orders', 0);
        $this->assertDatabaseCount('customer_payment_allocations', 0);
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('customer_payment_checkouts', ['id' => $payment['checkoutId'], 'state' => 'paid_pending_finalization']);
    }

    public function test_foreign_quote_and_expired_quote_never_call_provider(): void
    {
        [$cart] = $this->restaurantCart();
        $quote = $this->quote('restaurant', $cart->id);
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $quote, 'idempotencyKey' => 'commerce-payment-key-001',
        ])->assertStatus(409);
        Sanctum::actingAs($this->customer);
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $quote, 'idempotencyKey' => 'commerce-payment-key-001',
        ])->assertStatus(409);
        $this->assertDatabaseCount('customer_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_unpaid_generic_writer_and_paid_order_repricing_are_rejected(): void
    {
        [$cart, $product] = $this->restaurantCart();
        try {
            Order::query()->create([
                'user_id' => $this->customer->id, 'restaurant_id' => $product->restaurant_id,
                'order_number' => 'forged-order', 'total_amount' => '12000.00',
            ]);
            self::fail('Generic writer must not bypass payment.');
        } catch (ConflictHttpException $e) {
            self::assertSame('PAYMENT_REQUIRED', $e->getMessage());
        }
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id));
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        $order = Order::findOrFail($receipt['orderId']);
        try {
            $order->update(['total_amount' => '13000.00']);
            self::fail('Paid amount must not be changed.');
        } catch (ConflictHttpException $e) {
            self::assertSame('PAYMENT_ORDER_AMOUNT_IMMUTABLE', $e->getMessage());
        }
        self::assertSame('12000.00', $order->fresh()->total_amount);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(RestaurantOwnerOrderItemService::class)->addItem($order->fresh(), $product, 1);
    }

    public function test_disabled_cutover_refuses_provider_bill_and_leaves_existing_quote(): void
    {
        [$cart] = $this->restaurantCart();
        $quote = $this->quote('restaurant', $cart->id);
        config(['shamcash.commerce_required' => false]);
        $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $quote, 'idempotencyKey' => 'commerce-payment-key-001',
        ])->assertStatus(503);
        Http::assertNothingSent();
        $this->assertDatabaseCount('customer_payment_checkouts', 0);
    }

    public function test_supermarket_legacy_percent_coupon_quotes_and_redeems_with_cap(): void
    {
        [$cart] = $this->supermarketCart();
        $coupon = \Modules\Supermarket\Models\SmCoupon::query()->create([
            'store_id' => $cart->store_id, 'code' => 'QAPERCENT',
            'type' => 'percent', 'percent' => 10, 'max_discount_amount' => 1500,
            'is_active' => true, 'used_count' => 0, 'usage_limit' => 2,
        ]);
        $quote = $this->quote('supermarket', $cart->id, ['couponCode' => $coupon->code]);
        $payment = $this->start('supermarket', $quote);
        self::assertSame('16500.00', $payment['amount']);
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        self::assertNotNull($receipt);
        $order = SmOrder::findOrFail($receipt['orderId']);
        self::assertSame('16500.00', $order->total_amount);
        self::assertSame((int) $coupon->id, (int) $order->coupon_id);
        self::assertSame(1, (int) $coupon->fresh()->used_count);
    }

    public function test_unknown_coupon_is_rejected_before_a_commerce_quote_or_bill(): void
    {
        foreach (['restaurant', 'supermarket'] as $section) {
            [$cart] = $section === 'restaurant' ? $this->restaurantCart() : $this->supermarketCart();
            $this->postJson('/api/v1/user/commerce/checkout/quotes', [
                'section' => $section, 'cartId' => $cart->id,
                'fulfillmentType' => 'pickup', 'receiveMode' => 'immediate',
                'couponCode' => 'QA-NOT-A-COUPON',
            ])->assertUnprocessable()->assertJsonValidationErrors('couponCode');
            $this->assertDatabaseCount('commerce_checkout_quotes', 0);
            $this->assertDatabaseCount('customer_payment_checkouts', 0);
        }
        Http::assertNothingSent();
    }

    public function test_coupon_is_held_until_expiry_or_single_paid_redemption(): void
    {
        $coupon = $this->coupon('PAYHOLD', 1000);
        [$cart] = $this->restaurantCart();
        $quote = $this->quote('restaurant', $cart->id, ['couponCode' => $coupon->code]);
        $payment = $this->start('restaurant', $quote);
        self::assertSame('11000.00', $payment['amount']);
        self::assertSame(0, (int) $coupon->fresh()->used_count);
        $this->assertDatabaseHas('commerce_checkout_quotes', [
            'id' => $quote, 'payment_coupon_id' => $coupon->id,
            'payment_coupon_checkout_id' => $payment['checkoutId'],
        ]);
        $this->event($payment, 3, null);
        $this->assertDatabaseHas('commerce_checkout_quotes', [
            'id' => $quote, 'payment_coupon_checkout_id' => null,
        ]);
        $next = $this->start('restaurant', $this->quote('restaurant', $cart->id, ['couponCode' => $coupon->code]), 'commerce-payment-key-002');
        $this->event($next);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($next['checkoutId']);
        self::assertNotNull($receipt);
        self::assertSame('11000.00', Order::findOrFail($receipt['orderId'])->total_amount);
        self::assertSame(1, (int) $coupon->fresh()->used_count);
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($next['checkoutId']));
        self::assertSame(1, (int) $coupon->fresh()->used_count);
        Http::assertSentCount(2);
    }

    public function test_merchant_funded_zero_total_finalizes_without_provider_bill(): void
    {
        $coupon = $this->coupon('PAYFREE', 12000);
        [$cart] = $this->restaurantCart();
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id, ['couponCode' => $coupon->code]));
        self::assertSame('0.00', $payment['amount']);
        self::assertSame('completed', $payment['state']);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        self::assertNotNull($receipt);
        self::assertSame('0.00', Order::findOrFail($receipt['orderId'])->total_amount);
        self::assertSame('no_charge', \App\Services\Payments\OperationalCustomerPayment::merchant(Order::findOrFail($receipt['orderId']))['status']);
        self::assertSame(1, (int) $coupon->fresh()->used_count);
        $this->assertDatabaseCount('customer_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_platform_funded_zero_total_requires_separate_funding_evidence(): void
    {
        $coupon = $this->coupon('PAYPLATFORMFREE', 12000, 'platform');
        [$cart] = $this->restaurantCart();
        $quote = $this->quote('restaurant', $cart->id, ['couponCode' => $coupon->code]);
        $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $quote, 'idempotencyKey' => 'commerce-payment-key-001',
        ])->assertStatus(409);
        $this->assertDatabaseCount('customer_payment_checkouts', 0);
        $this->assertDatabaseHas('commerce_checkout_quotes', [
            'id' => $quote, 'payment_coupon_checkout_id' => null,
        ]);
        Http::assertNothingSent();
    }

    public function test_group_submit_cannot_auto_create_unpaid_order(): void
    {
        [$cart, $product] = $this->restaurantCart();
        $group = $this->postJson('/api/v1/user/restaurants/group-orders', [
            'restaurantId' => $cart->restaurant_id, 'durationMinutes' => 30,
        ])->assertCreated()->json('data.groupOrder.id');
        $this->postJson('/api/v1/user/restaurants/group-orders/'.$group.'/items', [
            'productId' => $product->id, 'quantity' => 1,
        ])->assertCreated();
        $this->postJson('/api/v1/user/restaurants/group-orders/'.$group.'/submit')->assertSuccessful();
        $this->postJson('/api/v1/user/restaurants/group-orders/'.$group.'/place')->assertStatus(409);
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_group_organizer_review_payment_expiry_and_finalization_preserve_personal_cart(): void
    {
        [$personal, $product, $personalItem] = $this->restaurantCart();
        $product->update(['stock_quantity' => 10]);
        DeliveryCompany::factory()->create(['is_active' => true, 'is_suspended' => false]);
        $address = UserAddress::factory()->create([
            'user_id' => $this->customer->id, 'latitude' => 36.202104, 'longitude' => 37.134260,
        ]);
        $group = $this->postJson('/api/v1/user/restaurants/group-orders', [
            'restaurantId' => $personal->restaurant_id, 'durationMinutes' => 30,
        ])->assertCreated()->json('data.groupOrder');
        $path = '/api/v1/user/restaurants/group-orders/'.$group['id'];
        $selection = ['fulfillmentType' => 'delivery', 'receiveMode' => 'immediate', 'addressId' => $address->id];
        $this->postJson($path.'/items', ['productId' => $product->id, 'quantity' => 1])->assertCreated();
        $guest = User::factory()->create();
        Sanctum::actingAs($guest);
        $this->postJson('/api/v1/user/restaurants/group-orders/join', ['shareToken' => $group['shareToken']])->assertSuccessful();
        $this->postJson($path.'/items', ['productId' => $product->id, 'quantity' => 2])->assertCreated();
        $this->postJson($path.'/checkout/quotes', $selection)->assertUnprocessable();
        $this->postJson($path.'/submit')->assertSuccessful();
        Sanctum::actingAs($this->customer);
        $this->postJson($path.'/submit')->assertSuccessful()->assertJsonPath('data.groupOrder.status', 'placing');
        $quote = $this->postJson($path.'/checkout/quotes', $selection)->assertCreated()->json('data');
        self::assertSame($group['id'], $quote['groupOrderId']);
        self::assertNotSame($personal->id, $quote['cartId']);
        self::assertGreaterThan(0, $quote['amounts']['deliveryFee']);
        self::assertSame(36000.0, (float) $quote['amounts']['subtotal']);
        Sanctum::actingAs($guest);
        $this->postJson($path.'/items', ['productId' => $product->id, 'quantity' => 1])->assertUnprocessable();
        $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $quote['quoteId'], 'idempotencyKey' => 'foreign-group-payment-01',
        ])->assertStatus(409);
        Sanctum::actingAs($this->customer);
        $payment = $this->start('restaurant', $quote['quoteId']);
        $this->postJson($path.'/cancel')->assertStatus(409);
        $this->postJson($path.'/checkout/quotes', $selection)->assertStatus(409);
        $this->assertDatabaseCount('orders', 0);
        $this->event($payment, 3, null);
        $next = $this->postJson($path.'/checkout/quotes', $selection)->assertCreated()->json('data');
        self::assertSame($quote['cartId'], $next['cartId']);
        $second = $this->start('restaurant', $next['quoteId'], 'group-payment-second-001');
        $this->event($second);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($second['checkoutId']);
        self::assertSame($group['id'], $receipt['groupOrderId']);
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($second['checkoutId']));
        $this->assertDatabaseCount('orders', 1);
        $order = Order::findOrFail($receipt['orderId']);
        self::assertSame($this->customer->id, $order->user_id);
        self::assertSame($second['amount'], $order->total_amount);
        self::assertSame(3, (int) $order->orderItems()->sum('quantity'));
        self::assertNotNull($order->deliveryOrder);
        $this->assertDatabaseHas('restaurant_group_orders', ['id' => $group['id'], 'status' => 'placed', 'placed_order_id' => $order->id]);
        $this->assertDatabaseMissing('carts', ['id' => $quote['cartId']]);
        $this->assertDatabaseHas('cart_items', ['id' => $personalItem->id, 'cart_id' => $personal->id, 'quantity' => 1]);
        Http::assertSentCount(2);
    }

    public function test_deadline_freezes_group_and_unpaid_review_can_be_cancelled_without_personal_cart_loss(): void
    {
        [$personal, $product] = $this->restaurantCart();
        $product->update(['stock_quantity' => 10]);
        $group = $this->postJson('/api/v1/user/restaurants/group-orders', [
            'restaurantId' => $personal->restaurant_id, 'durationMinutes' => 15,
        ])->assertCreated()->json('data.groupOrder.id');
        $path = '/api/v1/user/restaurants/group-orders/'.$group;
        $this->postJson($path.'/items', ['productId' => $product->id, 'quantity' => 1])->assertCreated();
        $this->travel(16)->minutes();
        $this->artisan('restaurants:process-group-orders')->assertSuccessful();
        \Illuminate\Support\Facades\Queue::assertNotPushed(\Modules\User\Jobs\ProcessExpiredRestaurantGroupOrdersJob::class);
        $this->assertDatabaseHas('restaurant_group_orders', ['id' => $group, 'status' => 'placing']);
        $this->assertDatabaseCount('orders', 0);
        $review = $this->postJson($path.'/checkout/quotes', [
            'fulfillmentType' => 'pickup', 'receiveMode' => 'immediate',
        ])->assertCreated()->json('data');
        config(['shamcash.commerce_required' => false]);
        $this->postJson($path.'/place')->assertStatus(409);
        $this->postJson('/api/v1/user/restaurants/carts/'.$review['cartId'].'/orders', [
            'fulfillmentType' => 'pickup', 'receiveMode' => 'immediate',
        ])->assertStatus(409);
        $this->postJson($path.'/cancel')->assertSuccessful();
        $this->assertDatabaseMissing('carts', ['id' => $review['cartId']]);
        $this->assertDatabaseHas('carts', ['id' => $personal->id]);
        $this->assertDatabaseHas('restaurant_group_orders', ['id' => $group, 'status' => 'cancelled']);
        Http::assertNothingSent();
    }

    public function test_paid_item_direct_mutation_is_rejected(): void
    {
        [$cart] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        self::assertNotNull($receipt);
        $item = \Modules\Supermarket\Models\SmOrderItem::query()->where('order_id', $receipt['orderId'])->firstOrFail();
        $this->expectException(ConflictHttpException::class);
        $item->update(['quantity' => 3]);
    }

    public function test_authorized_pending_merchant_rejection_reserves_exact_refund_once(): void
    {
        [$cart] = $this->restaurantCart();
        $seller = User::factory()->create(['module_type' => \App\Enums\UserModuleType::RestaurantSeller]);
        $cart->restaurant()->update(['user_id' => $seller->id]);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id));
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        $order = Order::findOrFail($receipt['orderId']);
        $service = app(\Modules\Resturants\Services\OrderService::class);
        $other = User::factory()->create(['module_type' => \App\Enums\UserModuleType::RestaurantSeller]);
        Restaurant::factory()->create(['user_id' => $other->id]);
        Sanctum::actingAs($other);
        try {
            $service->rejectPending($order, 'out_of_stock', 'Rejected');
            self::fail('Another seller cannot reject or refund this order.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertDatabaseCount('customer_payment_refunds', 0);
        }
        Sanctum::actingAs($seller);
        $rejected = $service->rejectPending($order, 'out_of_stock', 'Rejected');
        self::assertSame('cancelled', $rejected->status->value);
        $this->assertDatabaseHas('customer_payment_refunds', [
            'checkout_id' => $payment['checkoutId'], 'amount' => '12000.00',
            'state' => 'reserved', 'reason' => 'merchant_rejected_pending',
        ]);
        try {
            $service->rejectPending($order, 'out_of_stock', 'Repeated');
            self::fail('A cancelled order cannot be rejected again.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseCount('customer_payment_refunds', 1);
        }
        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/user/payments/'.$payment['checkoutId'])->assertOk()
            ->assertJsonPath('data.refundState', 'refund_pending')
            ->assertJsonPath('data.refundPendingAmount', '12000.00')
            ->assertJsonPath('data.refundedAmount', '0.00');
        Http::assertSentCount(1);
    }

    public function test_account_deletion_cannot_bulk_delete_pending_payment_resources(): void
    {
        [$cart, $product] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        try {
            app(\Modules\User\Services\UserAccountService::class)->deleteAccount($this->customer);
            self::fail('Unresolved payment resources must not be deleted.');
        } catch (ConflictHttpException $e) {
            self::assertSame('PAYMENT_ACCOUNT_DELETION_PENDING', $e->getMessage());
        }
        $this->assertDatabaseHas('sm_carts', ['id' => $cart->id, 'payment_hold_checkout_id' => $payment['checkoutId']]);
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        self::assertTrue((bool) $this->customer->fresh()->is_active);
        $this->event($payment, 3, null);
        self::assertSame(6, (int) $product->fresh()->stock_quantity);
    }

    public function test_customer_cancellation_after_acceptance_reserves_refund_once(): void
    {
        [$cart] = $this->restaurantCart();
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id));
        $this->event($payment);
        $order = Order::findOrFail(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId'])['orderId']);
        app(\Modules\Resturants\Services\OrderService::class)->accept($order, null, null, null);
        $hub = app(\Modules\User\Services\UserOrderHubService::class);
        $hub->cancel($this->customer->id, 'restaurant', $order->id, 'Customer cancellation');
        $hub->cancel($this->customer->id, 'restaurant', $order->id, 'Repeated');
        self::assertSame('cancelled', $order->fresh()->status->value);
        $this->assertDatabaseCount('customer_payment_refunds', 1);
        $this->assertDatabaseHas('customer_payment_refunds', [
            'checkout_id' => $payment['checkoutId'], 'amount' => '12000.00',
            'state' => 'reserved', 'reason' => 'customer_cancelled',
        ]);
        $this->getJson('/api/v1/user/payments/'.$payment['checkoutId'])->assertOk()
            ->assertJsonPath('data.refundPendingAmount', '12000.00');
    }

    public function test_paid_reduction_reserves_exact_delta_preserves_fee_and_releases_ingredients(): void
    {
        [$cart, $product, $item] = $this->restaurantCart();
        $seller = User::factory()->create(['module_type' => \App\Enums\UserModuleType::RestaurantSeller]);
        $cart->restaurant()->update(['user_id' => $seller->id]);
        $item->update(['quantity' => 3, 'total_price' => 36000]);
        $ingredient = InventoryItem::query()->create([
            'restaurant_id' => $cart->restaurant_id, 'name' => 'Reduction ingredient', 'unit' => 'kg',
            'quantity' => '5.0000', 'minimum_limit' => '0.0000', 'unit_cost' => '1.00',
        ]);
        $product->inventoryItems()->attach($ingredient->id, ['quantity_used' => '0.7500']);
        DeliveryCompany::factory()->create(['is_active' => true, 'is_suspended' => false]);
        $address = UserAddress::factory()->create(['user_id' => $this->customer->id, 'latitude' => 36.202104, 'longitude' => 37.134260]);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id, ['fulfillmentType' => 'delivery', 'addressId' => $address->id]));
        $this->event($payment);
        $order = Order::findOrFail(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId'])['orderId']);
        $line = $order->orderItems()->firstOrFail();
        $fee = (string) $order->deliveryOrder->delivery_fee;
        self::assertSame('2.7500', $ingredient->fresh()->quantity);
        Sanctum::actingAs($seller);
        $service = app(RestaurantOwnerOrderItemService::class);
        $reduced = $service->updateItem($order, $line, 2);
        self::assertSame('24000.00', $reduced->subtotal);
        self::assertSame((float) $payment['amount'] - 12000, (float) $reduced->total_amount);
        self::assertSame($fee, (string) $reduced->deliveryOrder->delivery_fee);
        self::assertSame('3.5000', $ingredient->fresh()->quantity);
        $service->updateItem($order, $line, 2);
        $this->assertDatabaseCount('customer_payment_refunds', 1);
        $this->assertDatabaseHas('customer_payment_refunds', [
            'checkout_id' => $payment['checkoutId'], 'amount' => '12000.00',
            'state' => 'reserved', 'reason' => 'merchant_item_reduction',
        ]);
        try {
            $service->updateItem($order, $line, 3);
            self::fail('Merchant cannot increase a paid order.');
        } catch (ConflictHttpException $e) {
            self::assertSame('PAYMENT_ORDER_AMOUNT_IMMUTABLE', $e->getMessage());
        }
        DB::transaction(fn () => app(RestaurantInventoryConsumptionService::class)->consume($reduced));
        self::assertSame('3.5000', $ingredient->fresh()->quantity);
        Sanctum::actingAs($this->customer);
        app(\Modules\User\Services\UserOrderHubService::class)->cancel($this->customer->id, 'restaurant', $order->id, 'Cancel remaining order');
        self::assertSame('5.0000', $ingredient->fresh()->quantity);
        self::assertSame((float) $payment['amount'], (float) DB::table('customer_payment_refunds')->sum('amount'));
        $this->assertDatabaseCount('customer_payment_refunds', 2);
    }

    public function test_exhausted_paid_checkout_releases_holds_and_reserves_full_refund_without_order(): void
    {
        [$cart, $product] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        $this->event($payment, inline: false);
        $product->update(['price' => 9100]);
        for ($i = 0; $i < 8; $i++) {
            (new \App\Jobs\FinalizePaidCheckoutJob($payment['checkoutId']))->handle(app(PaidCheckoutFinalizer::class));
            $this->travel(61)->minutes();
        }
        $this->assertDatabaseHas('customer_payment_checkouts', [
            'id' => $payment['checkoutId'], 'state' => 'requires_reconciliation',
            'exception_code' => 'FINALIZATION_RETRY_EXHAUSTED',
        ]);
        self::assertTrue(app(PaidCheckoutFinalizer::class)->compensateUnfulfilled($payment['checkoutId']));
        self::assertFalse(app(PaidCheckoutFinalizer::class)->compensateUnfulfilled($payment['checkoutId']));
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
        $this->assertDatabaseCount('sm_orders', 0);
        $this->assertDatabaseCount('customer_payment_refunds', 1);
        $this->assertDatabaseHas('customer_payment_refunds', [
            'checkout_id' => $payment['checkoutId'], 'amount' => '18000.00',
            'state' => 'reserved', 'reason' => 'paid_checkout_unfulfilled',
        ]);
        self::assertSame(6, (int) $product->fresh()->stock_quantity);
        self::assertNull($cart->fresh()->payment_hold_checkout_id);
        $this->getJson('/api/v1/user/payments/'.$payment['checkoutId'])->assertOk()
            ->assertJsonPath('data.state', 'unfulfilled_refund_pending')
            ->assertJsonPath('data.receipt', null)
            ->assertJsonPath('data.refundPendingAmount', '18000.00');
        $this->executeCompensationRefund = true;
        config(['shamcash.refunds_enabled' => true, 'shamcash.reconciliation_enabled' => true]);
        app(\App\Services\Payments\PaymentRefundExecutor::class)->run();
        $this->assertDatabaseHas('customer_payment_checkouts', ['id' => $payment['checkoutId'], 'state' => 'unfulfilled_refund_pending']);
        $this->assertDatabaseHas('customer_payment_refunds', ['checkout_id' => $payment['checkoutId'], 'state' => 'submitted']);
        self::assertSame(2, app(\App\Services\Payments\PaymentReconciliationService::class)->run());
        $this->assertDatabaseHas('customer_payment_checkouts', [
            'id' => $payment['checkoutId'], 'state' => 'refunded', 'active_subject' => null, 'receipt' => null,
        ]);
        $this->getJson('/api/v1/user/payments/'.$payment['checkoutId'])->assertOk()
            ->assertJsonPath('data.state', 'refunded')
            ->assertJsonPath('data.refundPendingAmount', '0.00')
            ->assertJsonPath('data.refundedAmount', '18000.00');
        self::assertNull(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
        $this->assertDatabaseCount('sm_orders', 0);
        self::assertSame(6, (int) $product->fresh()->stock_quantity);
    }

    public function test_held_and_paid_restaurant_catalog_and_raw_line_writes_are_protected(): void
    {
        [$cart, $product, $line] = $this->restaurantCart();
        $ingredient = InventoryItem::query()->create([
            'restaurant_id' => $cart->restaurant_id, 'name' => 'Protected ingredient', 'unit' => 'kg',
            'quantity' => '5.0000', 'minimum_limit' => '0.0000', 'unit_cost' => '1.00',
        ]);
        $product->inventoryItems()->attach($ingredient->id, ['quantity_used' => '0.7500']);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id));
        $mutations = [
            fn () => DB::table('products')->where('id', $product->id)->delete(),
            fn () => DB::table('inventory_items')->where('id', $ingredient->id)->delete(),
            fn () => DB::table('cart_items')->where('id', $line->id)->delete(),
            fn () => DB::table('cart_items')->where('id', $line->id)->update(['quantity' => 9]),
            fn () => DB::table('carts')->where('id', $cart->id)->update(['payment_hold_checkout_id' => null]),
        ];
        foreach ($mutations as $mutation) {
            $this->assertPaymentMutationRejected($mutation);
        }
        $this->assertDatabaseHas('cart_items', ['id' => $line->id, 'quantity' => 1]);
        $this->event($payment);
        $order = Order::findOrFail(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId'])['orderId']);
        $item = $order->orderItems()->firstOrFail();
        foreach ([
            fn () => DB::table('products')->where('id', $product->id)->delete(),
            fn () => DB::table('inventory_items')->where('id', $ingredient->id)->delete(),
            fn () => DB::table('order_items')->where('id', $item->id)->delete(),
            fn () => DB::table('order_items')->where('id', $item->id)->update(['quantity' => 9]),
            fn () => DB::table('orders')->where('id', $order->id)->update(['total_amount' => 1]),
            fn () => DB::table('orders')->where('id', $order->id)->update(['cancellation_fee_amount' => 1]),
            fn () => DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']),
        ] as $mutation) {
            $this->assertPaymentMutationRejected($mutation);
        }
        $this->assertDatabaseHas('order_items', ['id' => $item->id, 'quantity' => 1]);
        $this->assertDatabaseHas('customer_payment_checkouts', ['id' => $payment['checkoutId'], 'commerce_write_phase' => null]);
        $this->assertDatabaseCount('customer_payment_refunds', 0);
    }

    public function test_coupon_and_markdown_reduction_reuses_original_funding_and_exact_customer_delta(): void
    {
        [$cart, $product, $item] = $this->restaurantCart();
        $seller = User::factory()->create(['module_type' => \App\Enums\UserModuleType::RestaurantSeller]);
        $cart->restaurant()->update(['user_id' => $seller->id]);
        $product->update(['discounted_price' => 10000]);
        $item->update(['quantity' => 3, 'unit_price' => 10000, 'total_price' => 30000]);
        $coupon = $this->coupon('REDUCTION', 15000, 'shared');
        $coupon->update(['platform_funding_percent' => 40, 'merchant_funding_percent' => 60]);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id, ['couponCode' => $coupon->code]));
        self::assertSame('15000.00', $payment['amount']);
        $this->assertPaymentMutationRejected(fn () => DB::table('platform_coupons')->where('id', $coupon->id)->delete());
        $this->event($payment);
        $order = Order::findOrFail(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId'])['orderId']);
        $line = $order->orderItems()->firstOrFail();
        $coupon->update(['platform_funding_percent' => 90, 'merchant_funding_percent' => 10]);
        Sanctum::actingAs($seller);
        $service = app(RestaurantOwnerOrderItemService::class);
        $reduced = $service->updateItem($order, $line, 2);
        self::assertSame('20000.00', $reduced->subtotal);
        self::assertSame('24000.00', $reduced->original_items_subtotal);
        self::assertSame('15000.00', $reduced->discount_amount);
        self::assertSame('5000.00', $reduced->total_amount);
        self::assertSame('6000.00', $reduced->coupon_platform_funded_amount);
        $reduced = $service->updateItem($reduced, $line, 1);
        self::assertSame('10000.00', $reduced->subtotal);
        self::assertSame('12000.00', $reduced->original_items_subtotal);
        self::assertSame('10000.00', $reduced->discount_amount);
        self::assertSame('0.00', $reduced->total_amount);
        self::assertSame('4000.00', $reduced->coupon_platform_funded_amount);
        self::assertSame('6000.00', $reduced->coupon_merchant_funded_amount);
        self::assertSame(1, (int) $coupon->fresh()->used_count);
        self::assertSame(15000.0, (float) DB::table('customer_payment_refunds')->sum('amount'));
        $this->assertDatabaseCount('customer_payment_refunds', 2);
        $this->assertDatabaseHas('platform_coupon_redemptions', ['platform_coupon_id' => $coupon->id,
            'discount_amount' => '10000.00', 'platform_funded_amount' => '4000.00']);
        self::assertSame(30000.0, (float) $reduced->financial_snapshot['payment_original']['subtotal']);
        Sanctum::actingAs($this->customer);
        app(\Modules\User\Services\UserOrderHubService::class)->cancel($this->customer->id, 'restaurant', $order->id, 'Cancel remaining order');
        $this->assertDatabaseCount('customer_payment_refunds', 2);
    }

    public function test_merchant_funded_zero_charge_reduction_does_not_create_a_refund_bill(): void
    {
        [$cart, $product, $item] = $this->restaurantCart();
        $seller = User::factory()->create(['module_type' => \App\Enums\UserModuleType::RestaurantSeller]);
        $cart->restaurant()->update(['user_id' => $seller->id]);
        $item->update(['quantity' => 2, 'total_price' => 24000]);
        $coupon = $this->coupon('ZERODELTA', 24000);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id, ['couponCode' => $coupon->code]));
        self::assertSame('0.00', $payment['amount']);
        $order = Order::findOrFail(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId'])['orderId']);
        Sanctum::actingAs($seller);
        $reduced = app(RestaurantOwnerOrderItemService::class)->updateItem($order, $order->orderItems()->firstOrFail(), 1);
        self::assertSame('12000.00', $reduced->subtotal);
        self::assertSame('12000.00', $reduced->discount_amount);
        self::assertSame('0.00', $reduced->total_amount);
        $this->assertDatabaseCount('customer_payment_refunds', 0);
        $this->assertDatabaseCount('customer_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_paid_scheduled_restaurant_pickup_preserves_requested_window(): void
    {
        [$cart] = $this->restaurantCart();
        $at = now()->addDay()->setTimezone('Asia/Damascus')->setTime(12, 0);
        $cart->restaurant->operatingHours()->create([
            'day_of_week' => mb_strtolower($at->englishDayOfWeek),
            'open_time' => '08:00:00', 'close_time' => '20:00:00', 'is_closed' => false,
        ]);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart->id, [
            'receiveMode' => 'scheduled', 'scheduledAt' => $at->toIso8601String(),
        ]));
        $this->assertDatabaseCount('orders', 0);
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        $order = Order::findOrFail($receipt['orderId']);
        self::assertSame('scheduled_pickup', $order->pickup_mode->value);
        self::assertSame($at->timestamp, $order->pickup_scheduled_for->timestamp);
        self::assertSame('12000.00', $order->total_amount);
    }

    public function test_paid_supermarket_preserves_substitution_and_reserves_only_original_stock(): void
    {
        [$cart, $product, $line] = $this->supermarketCart();
        $substitute = SmProduct::factory()->create([
            'store_id' => $cart->store_id, 'price' => 8000, 'discounted_price' => null,
            'stock_quantity' => 7, 'is_available' => true,
        ]);
        $line->update(['substitute_product_id' => $substitute->id, 'note' => 'Allowed substitution']);
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        self::assertSame('18000.00', $payment['amount']);
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        self::assertSame(7, (int) $substitute->fresh()->stock_quantity);
        $this->assertPaymentMutationRejected(fn () => DB::table('sm_products')->where('id', $substitute->id)->delete());
        $this->event($payment);
        $order = SmOrder::findOrFail(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId'])['orderId']);
        $item = $order->items()->firstOrFail();
        self::assertSame($substitute->id, $item->substitute_product_id);
        self::assertSame('Allowed substitution', $item->note);
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
        self::assertSame(7, (int) $substitute->fresh()->stock_quantity);
    }

    public function test_payment_references_prevent_raw_cart_and_paid_order_cascade_deletion(): void
    {
        [$cart, $product] = $this->supermarketCart();
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart->id));
        $this->assertDatabaseHas('customer_payment_checkouts', ['id' => $payment['checkoutId'], 'held_supermarket_cart_id' => $cart->id]);
        if (config('database.default') === 'sqlite') {
            self::assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys, 'Foreign keys must be enforced for this test.');
        }
        foreach (['sm_carts' => $cart->id, 'sm_stores' => $cart->store_id] as $table => $id) {
            try {
                DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
                self::fail('Held cart must survive bulk or cascading deletion: '.$table.' / '.json_encode(\Illuminate\Support\Facades\Schema::getForeignKeys('customer_payment_checkouts')));
            } catch (\Illuminate\Database\QueryException) {
                $this->assertDatabaseHas('sm_carts', ['id' => $cart->id, 'payment_hold_checkout_id' => $payment['checkoutId']]);
            }
        }
        $this->event($payment);
        $order = SmOrder::findOrFail(app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId'])['orderId']);
        foreach (['sm_orders' => $order->id, 'sm_stores' => $order->store_id] as $table => $id) {
            try {
                DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
                self::fail('Paid order must survive bulk or cascading deletion: '.$table);
            } catch (\Illuminate\Database\QueryException) {
                $this->assertDatabaseHas('sm_orders', ['id' => $order->id, 'payment_checkout_id' => $payment['checkoutId']]);
            }
        }
        self::assertSame(4, (int) $product->fresh()->stock_quantity);
    }

    public function test_paid_restaurant_advanced_promotion_modifier_and_coupon_use_existing_pricing(): void
    {
        config(['restaurant-promotions.enabled' => true, 'restaurant_v2.enabled' => true]);
        $this->withHeader('X-Restaurant-Promotions', '1');
        $seller = User::factory()->create(['module_type' => \App\Enums\UserModuleType::RestaurantSeller]);
        $restaurant = Restaurant::factory()->create(['user_id' => $seller->id, 'is_active' => true]);
        $product = Product::factory()->create(['restaurant_id' => $restaurant->id, 'price' => 12000,
            'discounted_price' => null, 'catalog_role' => 'independent', 'is_available' => true]);
        $group = \Modules\Resturants\Models\ModifierGroup::create(['restaurant_id' => $restaurant->id, 'name' => 'QA extras',
            'is_required' => false, 'min_selections' => 0, 'max_selections' => 1]);
        $group->products()->attach($product->id);
        $modifier = \Modules\Resturants\Models\Modifier::create(['modifier_group_id' => $group->id, 'name' => 'QA cheese',
            'price' => 500, 'sort_order' => 1]);
        Sanctum::actingAs($seller);
        $this->postJson('/api/v1/restaurant-owner/offers', [
            'name' => 'Paid reward', 'offerType' => 'buy_x_get_y', 'productIds' => [$product->id],
            'buyQuantity' => 2, 'rewardQuantity' => 1, 'rewardType' => 'same_product',
            'rewardDiscountPercent' => 100, 'isRepeatable' => true, 'isActive' => true,
            'startsAt' => now()->subHour()->toIso8601String(), 'endsAt' => now()->addHour()->toIso8601String(),
        ])->assertCreated();
        Sanctum::actingAs($this->customer);
        $cart = $this->postJson('/api/v1/user/restaurants/cart/items', [
            'productId' => $product->id, 'quantity' => 3, 'modifierIds' => [$modifier->id],
        ])->assertCreated()->json('data');
        $coupon = $this->coupon('PAIDCOMBO', 1000);
        $payment = $this->start('restaurant', $this->quote('restaurant', $cart['id'], ['couponCode' => $coupon->code]));
        self::assertSame('24500.00', $payment['amount']);
        $this->withHeader('X-Restaurant-Promotions', '0');
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        $order = Order::findOrFail($receipt['orderId']);
        self::assertSame('24500.00', $order->total_amount);
        self::assertSame(3, (int) $order->orderItems()->sum('quantity'));
        self::assertSame(1, (int) $order->orderItems()->sum('reward_quantity'));
        self::assertSame(1, (int) $coupon->fresh()->used_count);
        self::assertSame(1, $order->promotionApplications()->count());
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
    }

    public function test_paid_supermarket_reward_and_decimal_modifier_hold_all_units(): void
    {
        config(['supermarket-promotions.enabled' => true]);
        $this->withHeader('X-Supermarket-Promotions', '1');
        $seller = User::factory()->create(['module_type' => \App\Enums\UserModuleType::SupermarketSeller]);
        $store = SmStore::factory()->create(['owner_user_id' => $seller->id, 'is_active' => true, 'is_temporarily_closed' => false, 'suspension_until' => null]);
        $product = SmProduct::factory()->create(['store_id' => $store->id, 'price' => 100, 'discounted_price' => null,
            'stock_quantity' => 30, 'is_available' => true, 'expires_at' => null]);
        $group = \Modules\Supermarket\Models\SmModifierGroup::create(['store_id' => $store->id, 'name' => 'Size',
            'is_required' => true, 'is_active' => true, 'min_selections' => 1, 'max_selections' => 1]);
        $group->products()->attach($product->id);
        $modifier = \Modules\Supermarket\Models\SmModifier::create(['modifier_group_id' => $group->id, 'name' => 'Large',
            'price' => 2.5, 'is_available' => true]);
        Sanctum::actingAs($seller);
        $this->postJson('/api/v1/sm-offers', [
            'name' => 'Paid reward', 'promotionType' => 'buy_x_get_y', 'buyQuantity' => 2, 'rewardQuantity' => 1,
            'rewardType' => 'same_product', 'rewardDiscountPercent' => 100, 'isRepeatable' => true, 'isActive' => true,
            'startsAt' => now()->subHour()->toIso8601String(), 'endsAt' => now()->addHour()->toIso8601String(),
            'offerProducts' => [['productId' => $product->id]],
        ])->assertCreated();
        Sanctum::actingAs($this->customer);
        $cart = $this->postJson('/api/v1/user/supermarket/cart/items', [
            'productId' => $product->id, 'quantity' => 3, 'modifierIds' => [$modifier->id],
        ])->assertCreated()->json('data');
        $payment = $this->start('supermarket', $this->quote('supermarket', $cart['id']));
        self::assertSame('207.50', $payment['amount']);
        self::assertSame(27, (int) $product->fresh()->stock_quantity);
        $this->withHeader('X-Supermarket-Promotions', '0');
        $this->event($payment);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        $order = SmOrder::findOrFail($receipt['orderId']);
        self::assertSame('207.50', $order->total_amount);
        self::assertSame(3, (int) $order->items()->sum('quantity'));
        self::assertSame(1, (int) $order->items()->sum('reward_quantity'));
        self::assertSame(27, (int) $product->fresh()->stock_quantity);
    }

    public function test_paid_delivery_orders_include_existing_delivery_fee_and_task(): void
    {
        DeliveryCompany::factory()->create(['is_active' => true, 'is_suspended' => false]);
        $address = UserAddress::factory()->create([
            'user_id' => $this->customer->id, 'latitude' => 36.202104, 'longitude' => 37.134260,
        ]);
        foreach (['restaurant', 'supermarket'] as $i => $section) {
            [$cart] = $section === 'restaurant' ? $this->restaurantCart() : $this->supermarketCart();
            $quote = $this->quote($section, $cart->id, [
                'fulfillmentType' => 'delivery', 'addressId' => $address->id,
            ]);
            $payment = $this->start($section, $quote, 'commerce-payment-delivery-00'.$i);
            $this->assertDatabaseCount($section === 'restaurant' ? 'orders' : 'sm_orders', 0);
            $this->event($payment, 4, 991250 + $i);
            $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
            self::assertNotNull($receipt);
            $order = $section === 'restaurant' ? Order::findOrFail($receipt['orderId']) : SmOrder::findOrFail($receipt['orderId']);
            self::assertSame($payment['amount'], $order->total_amount);
            self::assertNotNull($order->deliveryOrder);
            self::assertGreaterThan(0, (float) $order->deliveryOrder->delivery_fee);
            self::assertSame((float) $order->total_amount, (float) $order->subtotal + (float) $order->deliveryOrder->delivery_fee);
        }
        Http::assertSentCount(2);
    }

    public function test_delivery_returns_preserve_reason_and_require_financial_review_without_inventing_refund(): void
    {
        DeliveryCompany::factory()->create(['is_active' => true, 'is_suspended' => false]);
        $address = UserAddress::factory()->create([
            'user_id' => $this->customer->id, 'latitude' => 36.202104, 'longitude' => 37.134260,
        ]);
        foreach (['restaurant', 'supermarket'] as $i => $section) {
            [$cart] = $section === 'restaurant' ? $this->restaurantCart() : $this->supermarketCart();
            $payment = $this->start($section, $this->quote($section, $cart->id, [
                'fulfillmentType' => 'delivery', 'addressId' => $address->id,
            ]), 'commerce-return-test-00'.$i);
            $this->event($payment, 4, 991300 + $i);
            $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
            self::assertNotNull($receipt);
            $order = $section === 'restaurant' ? Order::findOrFail($receipt['orderId']) : SmOrder::findOrFail($receipt['orderId']);
            if ($section === 'supermarket') {
                try {
                    app(\Modules\User\Services\UserOrderHubService::class)->cancel($this->customer->id, $section, $order->id, 'Not allowed');
                    self::fail('Supermarket orders remain final.');
                } catch (ConflictHttpException $e) {
                    self::assertSame('SUPERMARKET_ORDERS_ARE_FINAL_NO_CANCELLATION', $e->getMessage());
                }
            }
            $sync = app(\Modules\Delivery\Services\DeliverySourceOrderSyncService::class);
            $delivery = $order->deliveryOrder;
            self::assertNotNull($delivery);
            DB::transaction(function () use ($sync, $delivery): void {
                $sync->sync($delivery->fresh('source'), \Modules\Delivery\Enums\DeliveryOrderStatus::PickedUp);
                $sync->sync($delivery->fresh('source'), \Modules\Delivery\Enums\DeliveryOrderStatus::ReturnedToMerchant, 'Verified return reason');
            });
            self::assertSame('cancelled', $order->fresh()->status->value);
            self::assertSame('Verified return reason', $order->fresh()->cancellation_reason);
            $this->getJson('/api/v1/user/payments/'.$payment['checkoutId'])->assertOk()
                ->assertJsonPath('data.exceptionCode', 'DELIVERY_CANCELLATION_REFUND_REVIEW')
                ->assertJsonPath('data.refundState', 'none')
                ->assertJsonPath('data.refundedAmount', '0.00');
        }
        $this->assertDatabaseCount('customer_payment_refunds', 0);
    }

    protected function beforeRefreshingDatabase(): void
    {
        if (app()->environment('testing') && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:') {
            return;
        }
        $cfg = config('database.connections.mysql');
        if (! app()->environment('testing') || getenv('SHAM_CASH_WP03_EPHEMERAL') !== '1'
            || config('database.default') !== 'mysql' || ($cfg['host'] ?? null) !== '127.0.0.1'
            || (int) ($cfg['port'] ?? 0) !== 33318 || ($cfg['database'] ?? null) !== 'shamcash_wp03_test'
            || ! empty($cfg['url'])) {
            $this->markTestSkipped('Only the disposable payment verification database is permitted.');
        }
        $server = DB::selectOne('SELECT DATABASE() AS db, @@port AS port, @@datadir AS datadir');
        $normalize = static fn (string $path): string => mb_strtolower(mb_rtrim(str_replace('\\', '/', $path), '/'));
        if ($server->db !== 'shamcash_wp03_test' || (int) $server->port !== 33318
            || $normalize($server->datadir) !== $normalize((string) getenv('SHAM_CASH_WP03_DATADIR'))) {
            $this->markTestSkipped('Payment verification MySQL server identity mismatch.');
        }
        // The guarded runner may apply migrations explicitly, so migration
        // errors are reported once rather than rebuilding for every test.
        if (getenv('SHAM_CASH_WP03_PREPARED_SCHEMA') === '1') {
            $migrator = app('migrator');
            $available = array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')])));
            $applied = DB::table('migrations')->pluck('migration')->all();
            self::assertSame([], array_values(array_diff($available, $applied)), 'Prepared schema has pending migrations.');
            if (self::$preparedSchemaUsed && ! \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated) {
                self::fail('The previous test lost its database transaction; refusing to reuse dirty verification data.');
            }
            if (! self::$preparedSchemaUsed) {
                self::assertSame(0, DB::table('customer_payment_checkouts')->count());
                self::assertSame(0, DB::table('orders')->count());
                self::assertSame(0, DB::table('sm_orders')->count());
                \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = true;
                self::$preparedSchemaUsed = true;
            }
        }
    }

    private function assertPaymentMutationRejected(Closure $mutation): void
    {
        try {
            DB::transaction($mutation);
            self::fail('Raw mutation must not bypass the payment lifecycle.');
        } catch (\Illuminate\Database\QueryException) {
            self::assertTrue(true);
        }
    }

    public function test_customer_fine_is_collected_separately_and_cancellation_refunds_only_order(): void
    {
        DB::table('customer_fines')->insert([
            'user_id' => $this->customer->id, 'section' => 'cleaning', 'order_id' => '315',
            'incident_key' => 'cleaning:315:cancel', 'reason' => 'إلغاء', 'description' => 'مراجعة الإلغاء',
            'amount' => '1000.00', 'source' => 'manual', 'status' => 'due', 'deferrals' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        [$cart] = $this->restaurantCart();
        $quote = $this->quote('restaurant', $cart->id);
        $review = $this->postJson('/api/v1/user/fines/quote', [
            'section' => 'restaurant', 'quoteId' => $quote, 'decision' => 'pay',
        ])->assertOk()->assertJsonPath('data.total', '13000.00')->json('data');
        $payment = $this->postJson('/api/v1/user/payments', [
            'section' => 'restaurant', 'quoteId' => $quote, 'idempotencyKey' => 'fine-payment-key-001',
            'fineToken' => $review['token'],
        ])->assertStatus(202)->assertJsonPath('data.amount', '13000.00')->json('data');
        $this->event($payment, inline: false);
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        self::assertNotNull($receipt);
        $order = Order::findOrFail($receipt['orderId']);
        self::assertSame('12000.00', $order->total_amount);
        $this->assertDatabaseHas('customer_payment_allocations', ['checkout_id' => $payment['checkoutId'],
            'target_type' => 'customer_fine', 'amount' => '1000.00']);
        $this->assertDatabaseHas('customer_fines', ['user_id' => $this->customer->id, 'status' => 'paid']);
        app(\Modules\Resturants\Services\OrderService::class)->accept($order, null, null, null);
        app(\Modules\User\Services\UserOrderHubService::class)->cancel($this->customer->id, 'restaurant', $order->id, null);
        $this->assertDatabaseHas('customer_payment_refunds', ['checkout_id' => $payment['checkoutId'], 'amount' => '12000.00']);
        self::assertSame($receipt, app(PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']));
        $this->assertDatabaseCount('customer_payment_refunds', 1);
    }

    public function test_expired_payment_does_not_consume_fine_deferral(): void
    {
        DB::table('customer_fines')->insert([
            'user_id' => $this->customer->id, 'section' => 'cleaning', 'order_id' => '316',
            'incident_key' => 'cleaning:316:cancel', 'reason' => 'إلغاء', 'description' => 'مراجعة الإلغاء',
            'amount' => '1000.00', 'source' => 'manual', 'status' => 'due', 'deferrals' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        [$cart] = $this->supermarketCart();
        $quote = $this->quote('supermarket', $cart->id);
        $review = $this->postJson('/api/v1/user/fines/quote', [
            'section' => 'supermarket', 'quoteId' => $quote, 'decision' => 'defer',
        ])->assertOk()->json('data');
        $payment = $this->postJson('/api/v1/user/payments', [
            'section' => 'supermarket', 'quoteId' => $quote, 'idempotencyKey' => 'fine-payment-key-002',
            'fineToken' => $review['token'],
        ])->assertStatus(202)->json('data');
        $this->event($payment, 3, null);
        $this->assertDatabaseHas('customer_fines', ['user_id' => $this->customer->id,
            'deferrals' => 0, 'reserved_checkout_id' => null, 'status' => 'due']);
    }

    private function restaurantCart(): array
    {
        $restaurant = Restaurant::factory()->create(['latitude' => 36.21, 'longitude' => 37.15]);
        $product = Product::factory()->create([
            'restaurant_id' => $restaurant->id, 'price' => 12000, 'discounted_price' => null,
        ]);
        $cart = Cart::query()->create(['user_id' => $this->customer->id, 'restaurant_id' => $restaurant->id]);
        $item = CartItem::query()->create([
            'cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => 1,
            'unit_price' => 12000, 'total_price' => 12000, 'signature_hash' => 'payment-'.$cart->id,
        ]);

        return [$cart, $product, $item];
    }

    private function supermarketCart(): array
    {
        $store = SmStore::factory()->create(['latitude' => 36.22, 'longitude' => 37.17]);
        $product = SmProduct::factory()->create([
            'store_id' => $store->id, 'price' => 9000, 'discounted_price' => null,
            'stock_quantity' => 6, 'is_available' => true,
        ]);
        $cart = SmCart::query()->create(['user_id' => $this->customer->id, 'store_id' => $store->id]);
        $item = SmCartItem::query()->create(['cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 9000]);

        return [$cart, $product, $item];
    }

    private function quote(string $section, int $cartId, array $extra = []): string
    {
        return $this->postJson('/api/v1/user/commerce/checkout/quotes', [
            'section' => $section, 'cartId' => $cartId,
            'fulfillmentType' => 'pickup', 'receiveMode' => 'immediate', ...$extra,
        ])->assertCreated()->json('data.quoteId');
    }

    private function start(string $section, string $quote, string $key = 'commerce-payment-key-001'): array
    {
        return $this->postJson('/api/v1/user/payments', [
            'section' => $section, 'quoteId' => $quote, 'idempotencyKey' => $key,
        ])->assertStatus(202)->json('data');
    }

    private function event(array $checkout, int $status = 4, ?int $tranId = 991234, bool $inline = true): void
    {
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkout['checkoutId'])->first();
        $token = app(ShamCashJweService::class)->encrypt([
            'billNo' => $attempt->bill_no, 'statusId' => $status, 'tranId' => $tranId,
        ], self::KEY, now()->timestamp);
        if ($inline) {
            $this->postJson('/api/webhooks/shamcash', ['encData' => $token])->assertOk();
        } else {
            $event = \App\Services\Payments\ShamCashProviderEvent::decode(app(ShamCashJweService::class), $token, self::KEY, now()->timestamp);
            $id = app(CustomerPaymentService::class)->acceptEvent($event, \App\Services\Payments\ShamCashAccount::sandbox());
            app(CustomerPaymentService::class)->processEvent($id);
        }
    }

    private function coupon(string $code, int $amount, string $funding = 'merchant'): PlatformCoupon
    {
        return PlatformCoupon::query()->create([
            'code' => $code, 'title_ar' => 'Commerce test coupon',
            'description_ar' => 'Commerce test coupon',
            'section' => 'restaurant', 'discount_type' => 'fixed',
            'discount_value' => $amount, 'audience_type' => 'all_users',
            'funding_type' => $funding, 'total_usage_limit' => 1,
            'per_user_usage_limit' => 1, 'used_count' => 0, 'is_active' => true,
        ]);
    }
}
