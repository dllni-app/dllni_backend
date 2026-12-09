<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Seeders;

use App\Enums\DisputeCategory;
use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Enums\UserModuleType;
use App\Models\Dispute;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Delivery\Models\DeliveryAssignmentAttempt;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryCompanyStaff;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryCompanyGovernanceService;
use Modules\Delivery\Services\DeliveryOrderService;
use Modules\Delivery\Services\DriverDispatchService;
use Modules\Delivery\Services\FinancialLedgerService;
use Modules\Delivery\Services\FinancialSuspensionService;
use Modules\Delivery\Services\MerchantOrderDeliveryService;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Models\Cart;
use Modules\Resturants\Models\CartItem;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Product;
use Modules\Resturants\Services\OrderService;
use Modules\Supermarket\Models\SmCart;
use Modules\Supermarket\Models\SmCartItem;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmProduct;
use Modules\Supermarket\Services\SmOrderService;
use Modules\User\Models\UserAddress;
use RuntimeException;

/**
 * A fresh, explicitly isolated business dataset; no independent delivery
 * creation, live notifications, real payments or edits to a shared database.
 */
final class DeliveryBusinessDemoSeeder extends Seeder
{
    private const COMPANIES = [
        ['دليلني للتوصيل السريع', 8],
        ['مسارات المدينة', 8],
        ['جسر الشام للتوصيل', 4],
        ['وصل حلب', 3],
        ['أمان للنقل المحلي', 2],
    ];

    private const GIVEN_NAMES = ['كريم', 'رامي', 'عمر', 'رنا', 'مؤيد', 'لؤي', 'سارة', 'نور', 'باسل', 'مريم'];

    private const FAMILY_NAMES = ['خليل', 'شاهين', 'بركات', 'مصطفى', 'العلي', 'الحمد', 'حسن', 'عباس', 'صالح', 'إبراهيم'];

    private array $companies = [];

    private array $customers = [];

    private array $reservedOffers = [];

    private int $identity = 0;

    public function run(): void
    {
        DeliverySeedTarget::assertFreshDemo();
        $restaurants = $this->catalog('restaurant');
        $supermarkets = $this->catalog('supermarket');
        $admin = User::role('admin')->firstOrFail();
        $reference = now()->copy()->startOfMinute();
        $originalClock = Carbon::getTestNow();
        $originalActor = auth()->user();

        try {
            $manifest = app(DeliveryDemoCheckout::class)->run(function (DeliveryDemoCheckout $checkout) use ($restaurants, $supermarkets, $admin, $reference): array {
                Carbon::setTestNow($reference->copy()->subDays(90));
                $this->seedPeopleAndCompanies();

                return $this->generateJourneys($checkout, $restaurants, $supermarkets, $admin, $reference);
            });
            $path = storage_path('app/delivery-demo/manifest.json');
            File::ensureDirectoryExists(dirname($path));
            File::put($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } finally {
            Carbon::setTestNow($originalClock);
            if ($originalActor !== null) {
                auth()->setUser($originalActor);
            } else {
                auth()->forgetUser();
            }
        }
    }

    /**
     * Create new journeys only. The normal entry point always starts with an
     * empty dataset; a local diagnostic can retain verified earlier rows.
     */
    private function generateJourneys(DeliveryDemoCheckout $checkout, Collection $restaurants, Collection $supermarkets, User $admin, CarbonInterface $reference, array $rows = []): array
    {
        $states = $this->scenarios();
        foreach (array_slice($states, count($rows), null, true) as $position => [$target, $companyIndex]) {
            $index = $position + 1;
            // History has varied age, but all transitions precede the
            // reference time; today's live orders use shorter journeys.
            $at = match (true) {
                $position < 65 => $reference->copy()->subDays(88 - intdiv($position * 87, 65))->subHours(4),
                $position < 72 => $reference->copy()->subHours(12)->addMinutes(($position - 65) * 70),
                $position >= 97 => $reference->copy()->subMinutes(15 - ($position - 97) * 5),
                default => $reference->copy()->subHours(3)->addMinutes(($position - 72) * 5),
            };
            Carbon::setTestNow($at);
            $section = $index % 2 === 1 ? 'restaurant' : 'supermarket';
            $catalog = $section === 'restaurant' ? $restaurants : $supermarkets;
            $group = $catalog->values()->get(intdiv($position, 2) % 5);
            $customer = $this->customers[$position % count($this->customers)];
            auth()->setUser($customer);
            $product = $this->pickProduct($group, $section);
            $merchant = $section === 'restaurant' ? $product->restaurant : $product->store;
            $driver = $this->prepareCandidate($companyIndex, $merchant);
            $address = $this->address($customer, $merchant, $section);
            $cart = $this->cart($customer, $product, $section, $index);
            $delivery = $checkout->place($index, $customer->id, $section, $cart->id, $address->id);
            if ((int) $delivery->company_id !== (int) $this->companies[$companyIndex]->id) {
                throw new RuntimeException('Canonical dispatch selected an unexpected demo company.');
            }
            $delivery = $this->advance($delivery, $driver, $target, $at, $index);
            if ($delivery->status !== $target) {
                throw new RuntimeException(sprintf('Demo journey %d expected %s, got %s.', $index, $target, $delivery->status));
            }
            $rows[] = [
                'sequence' => $index, 'id' => $delivery->id,
                'order_number' => $delivery->order_number, 'source_type' => $delivery->source_type,
                'source_id' => $delivery->source_id, 'company_id' => $delivery->company_id,
                'status' => $delivery->status,
            ];
        }

        Carbon::setTestNow($reference);
        auth()->setUser($admin);
        $this->finishFleet($admin);
        $this->seedDisputes($admin);
        $this->seedSupportCase();
        app(\App\Services\DeliverySystemAlertGenerator::class)->handle();

        return [
            'dataset' => 'delivery-business-v3',
            'database' => DeliverySeedTarget::DEMO_DATABASE,
            'reference_at' => $reference->toIso8601String(),
            'payment_evidence' => 'offline synthetic provider; never actual customer funds',
            'companies' => DeliveryCompany::count(),
            'drivers' => DeliveryDriver::count(),
            'customers' => count($this->customers),
            'delivery_orders' => DeliveryOrder::count(),
            'source_counts' => DeliveryOrder::query()->selectRaw('source_type, count(*) as total')->groupBy('source_type')->pluck('total', 'source_type')->all(),
            'status_counts' => DeliveryOrder::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all(),
            'company_counts' => DeliveryOrder::query()->selectRaw('company_id, count(*) as total')->groupBy('company_id')->pluck('total', 'company_id')->all(),
            'disputes' => Dispute::query()->where('booking_type', 'delivery_order')->count(),
            'support_cases' => \App\Models\SupportCase::query()->where('booking_type', 'delivery_order')->count(),
            'alerts' => \App\Models\SystemAlert::query()->where('booking_type', 'delivery_order')->count(),
            'orders' => $rows,
        ];
    }

    /** Reuse actual, normalized, purchasable merchant catalogue records. */
    private function catalog(string $section): Collection
    {
        $relation = $section === 'restaurant' ? 'restaurant' : 'store';
        $query = $section === 'restaurant'
            ? Product::query()->independentlyOrderable()->whereDoesntHave('inventoryItems')
            : SmProduct::query();
        $products = $query->where('is_available', true)->where('price', '>', 0)
            ->where(fn ($q) => $q->whereNull('stock_quantity')->orWhere('stock_quantity', '>=', 20))
            ->whereDoesntHave('modifierGroups')
            ->whereHas($relation, fn ($q) => $q->where('is_active', true)
                ->where('is_temporarily_closed', false)->whereNull('suspension_until')
                ->whereNotNull('latitude')->whereNotNull('longitude'))
            ->with($relation)->orderBy('id')->get()
            ->groupBy($section === 'restaurant' ? 'restaurant_id' : 'store_id');
        if ($products->count() < 5) {
            throw new RuntimeException('Delivery demo requires at least five eligible, stocked '.$section.' catalogues.');
        }

        return $products->take(5);
    }

    private function pickProduct(Collection $products, string $section): Product|SmProduct
    {
        foreach ($products as $candidate) {
            $product = $candidate->fresh();
            if ($product !== null && $product->is_available && ($product->stock_quantity === null || $product->stock_quantity >= 2)) {
                return $product;
            }
        }
        throw new RuntimeException('The seeded merchant has insufficient orderable stock: '.$section);
    }

    private function person(string $key, ?UserModuleType $type = null): User
    {
        $n = $this->identity++;
        $name = self::GIVEN_NAMES[$n % 10].' '.self::FAMILY_NAMES[intdiv($n, 10) % 10];

        return User::query()->create([
            'name' => $name,
            'email' => 'delivery-demo-'.$key.'@example.invalid',
            'phone' => sprintf('+96300000%04d', $n + 1),
            'module_type' => $type?->value,
            'password' => Hash::make(Str::random(48)),
            'is_active' => true,
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ]);
    }

    private function seedPeopleAndCompanies(): void
    {
        foreach (self::COMPANIES as $index => [$name, $count]) {
            // The isolated business dataset should be explorable using the
            // same dedicated company/courier logins as the ordinary DEV seed.
            // All other business fixture identities remain randomly secured.
            if ($index === 0) {
                $this->call(DeliveryCompanyLoginSeeder::class);
                $owner = User::query()->where('email', DeliveryCompanyLoginSeeder::OWNER_EMAIL)->sole();
                $company = DeliveryCompany::query()->where('owner_user_id', $owner->id)->sole();
                $company->update(['financial_limit' => 0]);
                $firstDriverIndex = 1;
            } else {
                $owner = $this->person('owner-'.($index + 1));
                $owner->assignRole('delivery_company_admin');
                $company = DeliveryCompany::query()->create([
                    'owner_user_id' => $owner->id, 'name' => $name,
                    'legal_name' => 'شركة '.$name, 'phone' => $owner->phone,
                    'email' => $owner->email, 'address' => 'سوريا، حلب',
                    'latitude' => 36.20 + $index * 0.003, 'longitude' => 37.13 + $index * 0.003,
                    'is_active' => $index !== 4, 'is_suspended' => false,
                    'financial_limit' => 0,
                ]);
                DeliveryCompanyStaff::create(['company_id' => $company->id, 'user_id' => $owner->id, 'role_key' => 'admin', 'is_active' => true]);
                $firstDriverIndex = 0;
            }
            $staff = $this->person('staff-'.($index + 1));
            $staff->assignRole('delivery_company_staff');
            $this->companies[] = $company;
            DeliveryCompanyStaff::create(['company_id' => $company->id, 'user_id' => $staff->id, 'role_key' => 'operations', 'is_active' => true]);
            for ($j = $firstDriverIndex; $j < $count; $j++) {
                $user = $this->person('driver-'.($index + 1).'-'.($j + 1), UserModuleType::DeliveryDriver);
                DeliveryDriver::query()->create([
                    'company_id' => $company->id, 'user_id' => $user->id,
                    'first_name' => $user->name, 'phone' => $user->phone,
                    'vehicle_type' => $j % 3 === 0 ? 'car' : 'motorcycle',
                    'plate_number' => sprintf('DEMO-%02d-%02d', $index + 1, $j + 1),
                    'availability_status' => 'offline', 'is_active' => true,
                    'is_suspended' => false, 'trust_score' => 100, 'open_disputes_count' => 0,
                ]);
            }
            app(FinancialLedgerService::class)->accountForCompany($company, 'SYP');
        }
        for ($i = 1; $i <= 25; $i++) {
            $this->customers[] = $this->person('customer-'.$i);
        }
    }

    private function scenarios(): array
    {
        $rows = [];
        foreach (['completed' => 50, 'cancelled' => 11, 'returned_to_merchant' => 4, 'recent_completed' => 7] as $state => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [$state === 'recent_completed' ? 'completed' : $state, $i % 4];
            }
        }
        foreach (['stopped' => 5, 'waiting_merchant_ready' => 5, 'searching_for_driver' => 5] as $state => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [$state, $i % 2];
            }
        }
        foreach ([0, 1, 0] as $company) {
            $rows[] = ['accepted', $company];
        }
        foreach ([1, 0, 1] as $company) {
            $rows[] = ['in_progress', $company];
        }
        foreach ([0, 1, 2] as $company) {
            $rows[] = ['picked_up', $company];
        }
        $rows[] = ['returning_to_merchant', 3];
        foreach ([0, 1, 1] as $company) {
            $rows[] = ['offered', $company];
        }

        return $rows;
    }

    private function prepareCandidate(int $companyIndex, $merchant): DeliveryDriver
    {
        // Only the intended company has a free, online candidate at checkout.
        // Canonical company selection and the dispatch service still make the
        // real eligibility/assignment decisions.
        DeliveryDriver::query()->where('availability_status', 'available')->update(['availability_status' => 'offline']);
        $driver = DeliveryDriver::query()->where('company_id', $this->companies[$companyIndex]->id)
            ->where('availability_status', 'offline')->where('is_active', true)->where('is_suspended', false)
            ->whereNotIn('id', $this->reservedOffers)->orderBy('id')->firstOrFail();
        $driver->update(['availability_status' => 'available', 'last_seen_at' => now()]);
        $driver->locations()->create([
            'latitude' => $merchant->latitude, 'longitude' => $merchant->longitude,
            'accuracy' => 15, 'speed' => 0, 'heading' => 0, 'recorded_at' => now(),
        ]);

        return $driver->fresh();
    }

    private function address(User $customer, $merchant, string $section): UserAddress
    {
        $city = $merchant->city ?: 'حلب';
        $neighborhood = $section === 'restaurant' ? $merchant->district : $merchant->neighborhood;

        return UserAddress::query()->firstOrCreate(
            ['user_id' => $customer->id, 'label' => 'المنزل - '.$city.' - '.$section.'-'.$merchant->id],
            [
                'mobile' => $customer->phone, 'city' => $city,
                'neighborhood' => $neighborhood ?: 'وسط المدينة',
                'street' => 'الشارع الرئيسي', 'building' => '12', 'floor' => '2',
                'directions' => 'المدخل بجوار المحلات',
                'latitude' => (float) $merchant->latitude + 0.012,
                'longitude' => (float) $merchant->longitude + 0.008,
                'is_default' => ! UserAddress::where('user_id', $customer->id)->exists(),
            ],
        );
    }

    private function cart(User $customer, Product|SmProduct $product, string $section, int $index): Cart|SmCart
    {
        $price = $product->effectivePrice();
        if ($section === 'restaurant') {
            $cart = Cart::query()->personal()->firstOrCreate(['user_id' => $customer->id], ['restaurant_id' => $product->restaurant_id]);
            if ($cart->items()->exists()) {
                throw new RuntimeException('Demo customer already has a nonempty restaurant cart.');
            }
            $cart->update(['restaurant_id' => $product->restaurant_id]);
            CartItem::create(['cart_id' => $cart->id, 'product_id' => $product->id,
                'quantity' => 1, 'unit_price' => $price, 'total_price' => $price,
                'signature_hash' => hash('sha256', 'delivery-demo-v3-'.$index)]);
        } else {
            $cart = SmCart::query()->firstOrCreate(['user_id' => $customer->id], ['store_id' => $product->store_id]);
            if ($cart->items()->exists()) {
                throw new RuntimeException('Demo customer already has a nonempty supermarket cart.');
            }
            $cart->update(['store_id' => $product->store_id]);
            SmCartItem::create(['cart_id' => $cart->id, 'product_id' => $product->id,
                'quantity' => 1, 'unit_price' => $price, 'modifier_ids' => []]);
        }

        return $cart->fresh();
    }

    private function advance(DeliveryOrder $delivery, DeliveryDriver $driver, string $target, CarbonInterface $at, int $index): DeliveryOrder
    {
        if ($target === 'waiting_merchant_ready') {
            return $delivery;
        }
        $source = $delivery->source;
        $service = app(DeliveryOrderService::class);
        Carbon::setTestNow($at->copy()->addMinutes(2));
        if ($target === 'cancelled') {
            return $service->cancel($delivery, 'طلب العميل إلغاء الطلب قبل الاستلام', $delivery->created_by_user_id);
        }
        $merchantActor = $source instanceof Order ? $source->restaurant->user_id : $source->store->owner_user_id;
        if ($source instanceof Order) {
            $source = app(OrderService::class)->accept($source, 20 + $index % 15, null, null);
        } elseif ($source instanceof SmOrder) {
            $source = app(SmOrderService::class)->acceptOrder($source, $merchantActor, 20 + $index % 15);
        } else {
            throw new RuntimeException('Missing merchant source in demo journey.');
        }
        if ($target === 'searching_for_driver') {
            return $delivery->fresh();
        }
        Carbon::setTestNow($at->copy()->addMinutes(5));
        $driver->update(['last_seen_at' => now()]);
        $this->refreshDemoLocation($driver, $driver->company, now());
        $dispatch = app(DriverDispatchService::class);
        $dispatch->dispatchByOrderId($delivery->id, false);
        $delivery = $delivery->fresh();
        $attempt = DeliveryAssignmentAttempt::query()->where('order_id', $delivery->id)
            ->where('driver_id', $driver->id)->where('status', 'open')->firstOrFail();
        if ($target === 'stopped') {
            $dispatch->rejectAttempt($attempt->id, $driver->fresh(), 'تعذر قبول الطلب');

            return $service->markStopped($delivery->fresh(), 'لم يتوفر مندوب مناسب بعد محاولة الإسناد');
        }
        if ($target === 'offered') {
            $this->reservedOffers[] = $driver->id;

            return $delivery;
        }
        $delivery = $dispatch->acceptAttempt($attempt->id, $driver->fresh());
        if ($target === 'accepted') {
            return $delivery;
        }
        Carbon::setTestNow($at->copy()->addMinutes(8));
        $delivery = $service->start($delivery, $driver->id);
        if ($target === 'in_progress') {
            return $delivery;
        }
        Carbon::setTestNow($at->copy()->addMinutes(24));
        if ($source instanceof Order) {
            // Restaurant readiness currently lives in its owner controller.
            // Mirror its two legal state transitions only inside this isolated
            // fixture, retaining source logs and canonical coordination.
            DB::transaction(function () use ($source): void {
                $source->update(['status' => OrderStatus::Preparing, 'preparing_at' => now()->subMinutes(12)]);
                $source->orderStatusLogs()->create(['from_status' => 'accepted', 'to_status' => 'preparing']);
                app(MerchantOrderDeliveryService::class)->statusUpdated($source);
                $source->update(['status' => OrderStatus::ReadyForPickup, 'ready_for_pickup_at' => now()]);
                $source->orderStatusLogs()->create(['from_status' => 'preparing', 'to_status' => 'ready_for_pickup']);
                app(MerchantOrderDeliveryService::class)->ready($source);
            });
        } else {
            app(SmOrderService::class)->markPreparing($source, $merchantActor);
            $source = app(SmOrderService::class)->markReadyForPickup($source->fresh(), $merchantActor);
            app(SmOrderService::class)->handOverToCourier($source, $merchantActor);
        }
        Carbon::setTestNow($at->copy()->addMinutes(26));
        $delivery = $service->pickup($delivery->fresh(), $driver->id);
        if ($target === 'picked_up') {
            return $delivery;
        }
        Carbon::setTestNow($at->copy()->addMinutes(40 + $index % 20));
        if (in_array($target, ['returned_to_merchant', 'returning_to_merchant'], true)) {
            $delivery = $service->reportDeliveryFailure($delivery, $driver->id, 'CUSTOMER_UNAVAILABLE', 'تعذر التواصل مع العميل عند الوصول');
            if ($target === 'returning_to_merchant') {
                return $delivery;
            }
            Carbon::setTestNow(now()->addMinutes(15));

            return $service->confirmReturnedToMerchant($delivery, $driver->id);
        }

        return $service->deliver($delivery, $driver->id);
    }

    private function finishFleet(User $admin): void
    {
        foreach ($this->companies as $index => $company) {
            $idle = 0;
            foreach ($company->drivers()->orderBy('id')->get() as $driver) {
                if ($driver->availability_status === 'busy') {
                    // One stale active courier is intentional: the UI must
                    // distinguish current assignment from location freshness.
                    if ($index !== 2) {
                        $driver->update(['last_seen_at' => now()->subMinutes(2)]);
                        $this->refreshDemoLocation($driver, $company, now()->subMinutes(2));
                    }

                    continue;
                }
                $available = $index < 2 && (in_array($driver->id, $this->reservedOffers, true) || $idle++ < 2);
                $driver->update(['availability_status' => $available ? 'available' : 'offline',
                    'last_seen_at' => $available ? now()->subMinutes(1) : $driver->last_seen_at]);
                if ($available) {
                    $this->refreshDemoLocation($driver, $company, now()->subMinute());
                }
                if ($index === 4) {
                    $driver->update(['is_active' => false]);
                }
            }
        }
        // Synthetic company settlement through the existing reviewed-evidence
        // writer, never a claim that a provider transferred real funds.
        $healthy = $this->companies[0]->fresh();
        $healthyAccount = app(FinancialLedgerService::class)->accountForCompany($healthy, 'SYP');
        $minor = \App\Services\Payments\ShamCashAmount::minorUnits((string) $healthyAccount->current_balance);
        if ($minor > 1) {
            app(\Modules\Delivery\Services\DeliveryCollectionService::class)->recordManualCollection(
                company: $healthy,
                amount: \App\Services\Payments\ShamCashAmount::fromMinorUnits(intdiv($minor, 2)),
                note: 'تسوية محلية افتراضية لعرض كشف الحساب',
                recordedByUserId: $admin->id,
                settlementIntent: '7d32c398-6df8-4c69-adea-3d9017634ea1',
                expectedBalance: (string) $healthyAccount->current_balance,
                currency: 'SYP',
                evidenceReference: 'LOCAL-DEMO-V3:STATEMENT-001',
                evidenceReviewed: true,
            );
        }
        $restricted = $this->companies[2]->fresh();
        $account = app(FinancialLedgerService::class)->accountForCompany($restricted, 'SYP');
        if ((float) $account->current_balance <= 0) {
            throw new RuntimeException('Financial restriction demo requires a real positive ledger balance.');
        }
        $restricted->update(['financial_limit' => $account->current_balance]);
        $account = app(FinancialLedgerService::class)->accountForCompany($restricted->fresh(), 'SYP');
        app(FinancialSuspensionService::class)->evaluateCompanyAccount($account, $restricted->fresh());
        app(DeliveryCompanyGovernanceService::class)->setDispatchPaused($this->companies[3]->fresh(), true, 'إيقاف الإسناد مؤقتاً لمراجعة العمليات');
    }

    private function refreshDemoLocation(DeliveryDriver $driver, DeliveryCompany $company, CarbonInterface $at): void
    {
        $location = $driver->latestLocation()->first();
        if ($location !== null && $location->recorded_at->gte($at)) {
            return;
        }
        $driver->locations()->create([
            'latitude' => $location?->latitude ?? $company->latitude,
            'longitude' => $location?->longitude ?? $company->longitude,
            'accuracy' => 15,
            'speed' => 0,
            'heading' => 0,
            'recorded_at' => $at,
        ]);
    }

    private function seedDisputes(User $admin): void
    {
        $orders = DeliveryOrder::query()->whereNotNull('driver_id')
            ->whereIn('status', ['completed', 'picked_up', 'returned_to_merchant', 'returning_to_merchant'])
            ->latest('id')->limit(10)->get();
        foreach ($orders as $index => $order) {
            $dispute = Dispute::create([
                'booking_type' => 'delivery_order', 'booking_id' => $order->id,
                'ticket_number' => 'DSP-'.mb_strtoupper(Str::random(8)),
                'description' => 'طلب مراجعة تفاصيل التسليم والتواصل مع المندوب',
                'category' => DisputeCategory::Other->value,
                'status' => DisputeStatus::Open->value,
            ]);
            $dispute->messages()->create(['sender_id' => $order->created_by_user_id, 'sender_type' => 'user', 'body' => 'أرجو مراجعة وقت التسليم وتوضيح حالة الطلب.']);
            if ($index >= 3) {
                $dispute->update(['status' => DisputeStatus::UnderReview->value]);
                $message = $dispute->messages()->create(['sender_id' => $admin->id, 'sender_type' => 'user', 'body' => 'تتم مراجعة سجل الطلب والتسليم.']);
                activity('delivery_disputes_admin')->performedOn($dispute)->causedBy($admin)
                    ->withProperties(['from' => 'open', 'to' => 'under_review', 'resolution' => null, 'message_id' => $message->id])
                    ->log('delivery_dispute_status_changed');
            }
            if ($index >= 6 && $order->status === 'completed') {
                $penalty = $index === 9 && \Modules\Delivery\Services\DeliveryDisputeService::hasVerifiedParticipant($dispute);
                $status = $penalty ? DisputeStatus::Resolved : DisputeStatus::Rejected;
                $resolution = $penalty ? DisputeResolution::WorkerPenalty : DisputeResolution::Dismissed;
                DB::transaction(function () use ($dispute, $admin, $status, $resolution, $penalty): void {
                    $dispute->update(['status' => $status->value, 'resolution' => $resolution->value]);
                    $message = $dispute->messages()->create(['sender_id' => $admin->id, 'sender_type' => 'user',
                        'body' => $penalty ? 'ثبتت مخالفة قواعد التواصل وفق سجل الواقعة وتم تطبيق الجزاء المعتمد.' : 'تمت مراجعة سجل التسليم ولم يثبت وجود مخالفة.']);
                    activity('delivery_disputes_admin')->performedOn($dispute)->causedBy($admin)
                        ->withProperties(['from' => 'under_review', 'to' => $status->value, 'resolution' => $resolution->value, 'message_id' => $message->id])
                        ->log('delivery_dispute_status_changed');
                });
            }
        }
    }

    private function seedSupportCase(): void
    {
        // Exercise the existing, distinct emergency support path. Delivery
        // complaints remain in the canonical delivery dispute workflow.
        $order = DeliveryOrder::query()->where('status', 'picked_up')
            ->whereHas('company', fn ($company) => $company->where('is_suspended', true))
            ->firstOrFail();
        $reporter = User::query()->findOrFail($order->created_by_user_id);
        app(\App\Services\SupportCaseService::class)->create($reporter, [
            'bookingType' => 'delivery_order',
            'bookingId' => $order->id,
            'kind' => \App\Enums\SupportCaseKind::Emergency->value,
            'emergencyType' => \App\Enums\EmergencyType::SevereConflict->value,
            'description' => 'بلاغ محلي افتراضي: يطلب العميل المساعدة في حل خلاف أثناء التسليم.',
            'clientRequestId' => 'delivery-demo-v3-emergency-001',
            'latitude' => $order->dropoff_latitude,
            'longitude' => $order->dropoff_longitude,
        ]);
    }
}
