<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Seeders;

use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\OperationalCustomerPayment;
use App\Services\Payments\PaidCheckoutFinalizer;
use App\Services\Payments\ShamCashAccount;
use App\Services\Payments\ShamCashAmount;
use App\Services\Payments\ShamCashJweService;
use App\Services\Payments\ShamCashProviderEvent;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Resturants\Models\Order;
use Modules\Supermarket\Models\SmOrder;
use Modules\User\Services\CommerceCheckoutQuoteService;
use Modules\User\Services\UserRestaurantCheckoutPipelineService;
use Modules\User\Services\UserSupermarketCheckoutPipelineService;
use RuntimeException;

/**
 * Offline, seeder-only transport. Orders still go through the real quote,
 * payment evidence validation and merchant checkout finalization services.
 * No synthetic payment writer is exposed to HTTP, jobs or production code.
 */
final class DeliveryDemoCheckout
{
    private string $key;

    public function run(callable $seed): mixed
    {
        DeliverySeedTarget::assertDemo();
        $this->key = base64_encode(random_bytes(32));
        $configuration = [
            'shamcash.checkout_enabled' => true,
            'shamcash.commerce_required' => true,
            'shamcash.sandbox_enabled' => true,
            'shamcash.sandbox.base_url' => 'https://delivery-demo.invalid',
            'shamcash.sandbox.api_host' => 'delivery-demo.invalid',
            'shamcash.sandbox.payment_host' => 'delivery-checkout.invalid',
            'shamcash.sandbox.agent_key' => 'local-delivery-demo-v3',
            'shamcash.sandbox.encryption_key' => $this->key,
            'shamcash.sandbox.callback_url' => 'https://delivery-demo.invalid/webhook',
            'shamcash.sandbox.redirect_url' => 'https://delivery-demo.invalid/return',
            'telescope.enabled' => false,
        ];
        $previous = [];
        foreach ($configuration as $name => $value) {
            $previous[$name] = config($name);
        }
        $http = Http::getFacadeRoot();
        $queue = Queue::getFacadeRoot();
        $notification = Notification::getFacadeRoot();
        $mail = Mail::getFacadeRoot();

        try {
            config($configuration);
            Http::swap(new Factory());
            Http::preventStrayRequests();
            Http::fake(['https://delivery-demo.invalid/*' => function (Request $request) {
                if (! str_ends_with($request->url(), '/createBill')) {
                    throw new RuntimeException('Unexpected demo payment operation.');
                }
                $payload = app(ShamCashJweService::class)->decrypt(
                    $request['encData'], $this->key, now()->timestamp,
                );

                return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                    'billNo' => $payload['billNo'],
                    'statusId' => 1,
                    'tranId' => null,
                    'amount' => ShamCashAmount::normalize((string) $payload['amount']),
                    'currencyId' => $payload['currencyId'],
                    'refunds' => [],
                    'paymentUrl' => 'https://delivery-checkout.invalid/pay',
                ]]);
            }]);
            Queue::fake();
            Notification::fake();
            Mail::fake();

            return $seed($this);
        } finally {
            config($previous);
            Http::swap($http);
            Queue::swap($queue);
            Notification::swap($notification);
            Mail::swap($mail);
            unset($this->key);
        }
    }

    public function place(int $index, int $userId, string $section, int $cartId, int $addressId): DeliveryOrder
    {
        DeliverySeedTarget::assertDemo();
        if (! isset($this->key) || DB::transactionLevel() !== 0) {
            throw new RuntimeException('The demo checkout requires the isolated transport and its own transactions.');
        }
        $selection = [
            'fulfillmentType' => 'delivery',
            'receiveMode' => 'immediate',
            'scheduledAt' => null,
            'couponCode' => null,
            'note' => 'يرجى الاتصال عند الوصول',
            'addressId' => $addressId,
        ];
        $pipeline = $section === 'restaurant'
            ? app(UserRestaurantCheckoutPipelineService::class)
            : app(UserSupermarketCheckoutPipelineService::class);
        $preview = $pipeline->preview($userId, $cartId, ...$selection);
        $quote = app(CommerceCheckoutQuoteService::class)->issue(
            $userId, $section, $cartId, $selection, $preview['amounts'],
            $preview['pricingFingerprint'] ?? null,
        );
        $service = app(CustomerPaymentService::class);
        $checkout = $service->initiate($userId, $section, $quote['quoteId'], sprintf('delivery-demo-v3-%03d', $index));
        $checkoutId = $checkout['checkoutId'];
        $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkoutId)->first();
        if ($attempt !== null) {
            $jwe = app(ShamCashJweService::class);
            $token = $jwe->encrypt([
                'billNo' => $attempt->bill_no,
                'statusId' => 4,
                'tranId' => 860000000 + $index,
            ], $this->key, now()->timestamp);
            $event = ShamCashProviderEvent::decode($jwe, $token, $this->key, now()->timestamp);
            $service->processEvent($service->acceptEvent($event, ShamCashAccount::sandbox()));
        }
        $receipt = app(PaidCheckoutFinalizer::class)->finalize($checkoutId);
        $sourceId = (int) ($receipt['orderId'] ?? 0);
        $source = $section === 'restaurant' ? Order::findOrFail($sourceId) : SmOrder::findOrFail($sourceId);
        if (! in_array(OperationalCustomerPayment::merchant($source)['status'], ['paid', 'no_charge'], true)) {
            throw new RuntimeException('Demo merchant payment did not finalize.');
        }

        return DeliveryOrder::query()->where('source_type', $section.'_order')
            ->where('source_id', $sourceId)->sole();
    }
}
