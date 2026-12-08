<?php

declare(strict_types=1);

namespace Modules\Cleaning\Database\Seeders;

use App\Models\User;
use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\PaidCheckoutFinalizer;
use App\Services\Payments\ShamCashAccount;
use App\Services\Payments\ShamCashAmount;
use App\Services\Payments\ShamCashJweService;
use App\Services\Payments\ShamCashProviderEvent;
use Illuminate\Database\Seeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Cleaning\Http\Controllers\API\CleaningV3CashQuoteController;
use Modules\Cleaning\Http\Controllers\API\CleaningV3VisitPlanPreviewController;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3CustomerPreferences;
use Modules\Cleaning\Services\CleaningV3MaterialPreparation;
use Modules\User\Models\UserAddress;
use RuntimeException;
use Symfony\Component\HttpFoundation\InputBag;

/** Seed only through the real signed quote, verified payment and inventory services.
 * The offline provider exists solely within this local seeder, never at runtime.
 */
final class CleaningV3InventoryBookingDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! CleaningV3InventoryDemoSeeder::isTarget()) {
            return;
        }
        $catalog = CleaningV3CatalogVersion::query()->where('version_key', CleaningV3InventoryDemoSeeder::VERSION_KEY)
            ->where('status', 'published')->first();
        if ($catalog === null || DB::table('cleaning_v3_catalog_publication')->where('id', 1)->value('digest') !== $catalog->published_digest) {
            return;
        }

        $key = base64_encode(random_bytes(32));
        $configuration = [
            'shamcash.checkout_enabled' => true,
            'shamcash.cleaning_required' => true,
            'shamcash.sandbox_enabled' => true,
            'shamcash.sandbox.base_url' => 'https://cleaning-demo.invalid',
            'shamcash.sandbox.api_host' => 'cleaning-demo.invalid',
            'shamcash.sandbox.payment_host' => 'cleaning-checkout.invalid',
            'shamcash.sandbox.agent_key' => 'local-cleaning-inventory-demo',
            'shamcash.sandbox.encryption_key' => $key,
            'shamcash.sandbox.callback_url' => 'https://cleaning-demo.invalid/webhook',
            'shamcash.sandbox.redirect_url' => 'https://cleaning-demo.invalid/return',
            'telescope.enabled' => false,
        ];
        $previous = [];
        foreach ($configuration as $name => $value) {
            $previous[$name] = config($name);
        }
        $facades = [Http::class, Queue::class, Notification::class, Mail::class];
        $roots = [];
        foreach ($facades as $facade) {
            $roots[$facade] = $facade::getFacadeRoot();
        }
        $actor = Auth::user();

        try {
            config($configuration);
            Http::swap(new Factory());
            Http::preventStrayRequests();
            Http::fake(['https://cleaning-demo.invalid/*' => function ($request) use ($key) {
                if (! str_ends_with($request->url(), '/createBill')) {
                    throw new RuntimeException('Unexpected cleaning demo payment operation.');
                }
                $body = app(ShamCashJweService::class)->decrypt($request['encData'], $key, now()->timestamp);
                return Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
                    'billNo' => $body['billNo'], 'statusId' => 1, 'tranId' => null,
                    'amount' => ShamCashAmount::normalize((string) $body['amount']), 'currencyId' => $body['currencyId'],
                    'refunds' => [], 'paymentUrl' => 'https://cleaning-checkout.invalid/pay',
                ]]);
            }]);
            Queue::fake();
            Notification::fake();
            Mail::fake();

            $customer = User::query()->where('email', 'cleaning.customer@dllni.sy')->firstOrFail();
            UserAddress::query()->updateOrCreate(['user_id' => $customer->id, 'label' => 'Cleaning demo home'], [
                'street' => 'Demo home - Midan', 'city' => 'Aleppo', 'latitude' => 36.2132, 'longitude' => 37.1595,
                'is_default' => true,
            ]);
            $address = collect(app(CleaningV3CustomerPreferences::class)->addresses($customer->id))->firstWhere('label', 'Cleaning demo home');
            if ($address === null) {
                throw new RuntimeException('Cleaning demo address unavailable.');
            }
            $scenarios = [
                ['service.carpet-wash', 5, 'platform_all', 1],
                ['service.sofa-steam', 2, 'platform_all', 2],
                ['service.window-cleaning', 2, 'customer_all', 1],
                ['service.oven-interior', 1, 'platform_all', 1],
            ];
            foreach ($scenarios as $i => [$item, $quantity, $choice, $workers]) {
                $idempotencyKey = 'cleaning-inventory-demo-'.($i + 1);
                $existing = DB::table('customer_payment_checkouts')->where('section', 'cleaning')
                    ->where('user_id', $customer->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    if ($existing->state !== 'completed') {
                        throw new RuntimeException('Incomplete cleaning demo checkout; review before reseeding.');
                    }
                    $receipt = json_decode((string) $existing->receipt, true, flags: JSON_THROW_ON_ERROR);
                    $this->finishScenario($receipt, $customer);
                    continue;
                }
                Auth::setUser($customer);
                $date = now('Asia/Damascus')->addDays($i + 2)->toDateString();
                $form = [
                    'contractVersion' => 3, 'catalogVersionKey' => $catalog->version_key,
                    'catalogRevision' => $catalog->published_digest, 'propertyKey' => 'property.apartment',
                    'cleaningMode' => 'regular', 'answers' => [$item => $quantity],
                    'materials' => ['choice' => $choice, 'materialTypeIds' => []],
                    'pricingPreviewRequested' => true, 'customerNotes' => 'Local demo - '.$item,
                    'preferences' => ['addressId' => $address['addressId'], 'addressRevision' => $address['revision'],
                        'genderPreference' => 'any', 'excludedWorkerIds' => []],
                    'appointments' => [['appointmentKey' => 'inventory-demo-'.($i + 1), 'visits' => [[
                        'occurrenceKey' => 'inventory-demo-visit-'.($i + 1),
                        'scheduledDate' => $date, 'scheduledTime' => '09:00', 'durationMinutes' => 180,
                        'requiredWorkers' => $workers,
                    ]]]],
                ];
                $preview = $this->data(app()->call(app(CleaningV3VisitPlanPreviewController::class), ['request' => $this->request($form, $customer)]));
                $quote = $this->data(app(CleaningV3CashQuoteController::class)($this->request([
                    ...$form, 'expectedPricingFingerprint' => $preview['commercialPricePreview']['pricingFingerprint'],
                    'idempotencyKey' => (string) Str::uuid(), 'termsAccepted' => true,
                ], $customer)));
                $payments = app(CustomerPaymentService::class);
                $checkout = $payments->initiate($customer->id, 'cleaning', $quote['quoteId'], $idempotencyKey);
                $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $checkout['checkoutId'])->first();
                if ($attempt === null) {
                    throw new RuntimeException('Cleaning demo payment attempt missing.');
                }
                $jwe = app(ShamCashJweService::class);
                $token = $jwe->encrypt(['billNo' => $attempt->bill_no, 'statusId' => 4, 'tranId' => 870000001 + $i], $key, now()->timestamp);
                $event = ShamCashProviderEvent::decode($jwe, $token, $key, now()->timestamp);
                $payments->processEvent($payments->acceptEvent($event, ShamCashAccount::sandbox()));
                $receipt = app(PaidCheckoutFinalizer::class)->finalize($checkout['checkoutId']);
                if (! isset($receipt['bookings'][0]['bookingId'])) {
                    $state = DB::table('customer_payment_checkouts')->where('id', $checkout['checkoutId'])->value('state');
                    throw new RuntimeException('Cleaning demo booking finalization failed: '.$state);
                }
                $this->finishScenario($receipt, $customer);
            }
        } finally {
            config($previous);
            foreach ($facades as $facade) {
                $facade::swap($roots[$facade]);
            }
            if ($actor !== null) {
                Auth::setUser($actor);
            } else {
                Auth::forgetGuards();
            }
        }
    }

    private function finishScenario(array $receipt, User $customer): void
    {
        $booking = CleaningBooking::query()->where('customer_id', $customer->id)
            ->whereKey($receipt['bookings'][0]['bookingId'] ?? 0)->firstOrFail();
        if ($booking->status->value !== 'pending' || $booking->workerAssignments()->exists()) {
            return;
        }
        // New checkouts allocate during finalization. On reseed, retry only
        // unallocated paid bookings without changing their signed requirements.
        if ($booking->payment_change_hold_id === null && $booking->materialKit()->where('status', 'preparing')->exists()) {
            app(CleaningV3MaterialPreparation::class)->allocate($booking);
        }
        $admission = app(\Modules\Cleaning\Services\CleaningV3OperationalApprovalService::class)
            ->admitAutomatically((int) $booking->id);
        if (! $admission['approved']) {
            $this->command?->warn('Cleaning demo admission held: '.implode(', ', $admission['blockers']));
            return;
        }
    }

    private function request(array $payload, User $customer): Request
    {
        $request = Request::create('/api/v1/cleaning/v3/visit-plan/preview', 'POST', $payload);
        $request->headers->set('Content-Type', 'application/json');
        $request->setJson(new InputBag($payload));
        $request->setUserResolver(fn () => $customer);
        return $request;
    }

    private function data(\Illuminate\Http\JsonResponse $response): array
    {
        $payload = $response->getData(true);
        if ($response->getStatusCode() !== 200 || ! is_array($payload['data'] ?? null)) {
            throw new RuntimeException('Cleaning demo request failed: '.$response->getStatusCode().' '.($payload['code'] ?? 'UNKNOWN'));
        }
        return $payload['data'];
    }
}
