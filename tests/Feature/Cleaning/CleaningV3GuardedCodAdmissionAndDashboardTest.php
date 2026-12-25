<?php

declare(strict_types=1);

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use App\Filament\Resources\CleaningBookings\Pages\ViewCleaningBooking;
use App\Jobs\NotifyEligibleWorkersNewOrderJob;
use App\Models\CleaningDepositSetting;
use App\Models\CleaningFinancialSetting;
use App\Models\PlatformCoupon;
use App\Models\User;
use App\Models\Worker;
use App\Services\Payments\OperationalCustomerPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningDirtinessLevel;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningRoomType;
use Modules\Cleaning\Models\CleaningSpecialService;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
use Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService;
use Modules\Cleaning\Services\CleaningV3OperationalAdmissionPolicy;
use Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview;
use Modules\Cleaning\Services\CleaningV3OperationalApprovalService;
use Modules\Cleaning\Support\CleaningRuntimeSettings;
use Modules\User\Models\UserAddress;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function guardedCodTestFixture(bool $withCoupon = false): array
{
    app()->setLocale('ar');
    Queue::fake([NotifyEligibleWorkersNewOrderJob::class]);
    config()->set([
        'app.key' => 'base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=',
        'shamcash.cleaning_required' => true,
        'shamcash.checkout_enabled' => true,
        'cleaning_v3_catalog.dual_payment_enabled' => true,
        'cleaning_v3_catalog.admin_publication_enabled' => true,
        'cleaning_v3_catalog.read_enabled' => true,
        'cleaning_v3_catalog.cash_quote_enabled' => true,
        'cleaning_v3_catalog.new_quote_archive_enabled' => true,
        'cleaning_v3_catalog.new_booking_admission_enabled' => true,
        'cleaning_v3_catalog.cash_settlement_enabled' => true,
        'cleaning_v3_catalog.operational_approval_enabled' => true,
        'cleaning_worker_update.enabled' => false,
    ]);

    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    test()->actingAs($admin);

    CleaningDirtinessLevel::query()->updateOrCreate(
        ['slug' => 'heavy'],
        ['name' => 'اتساخ شديد', 'is_active' => true, 'sort_order' => 3],
    );

    $homeType = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY,
        'code' => 'cod_villa',
        'booking_value' => 'villa',
        'title' => 'فيلا سكنية',
        'is_active' => true,
    ]);
    $roomType = CleaningRoomType::query()->create([
        'name' => 'غرفة نوم رئيسية',
        'code' => 'cod_master_bedroom',
        'is_active' => true,
    ]);
    $service = CleaningSpecialService::query()->create([
        'name' => 'تنظيف نوافذ زجاجية',
        'pricing_unit' => 'piece',
        'base_unit_price' => 25000,
        'is_active' => true,
    ]);

    $draft = CleaningV3CatalogVersion::query()->create(['title' => 'Guarded COD Catalog']);
    $draft->items()->create([
        'item_key' => 'property.cod_villa',
        'source_type' => 'property',
        'source_id' => $homeType->id,
        'label_ar' => 'فيلا سكنية',
        'measurement_mode' => 'fixed',
        'required' => false,
        'is_enabled' => true,
    ]);
    $roomItem = $draft->items()->create([
        'item_key' => 'room.cod_master_bedroom',
        'source_type' => 'room',
        'source_id' => $roomType->id,
        'label_ar' => 'غرفة نوم رئيسية',
        'measurement_mode' => 'count',
        'required' => true,
        'is_enabled' => true,
        'input_rules' => [
            'min' => 1,
            'max' => 10,
            'step' => 1,
            'propertyKeys' => ['property.cod_villa'],
            'materialRoomSize' => 'large',
        ],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $roomItem->tariffRules()->create([
            'rule_key' => $mode,
            'cleaning_mode' => $mode,
            'scope_key' => 'whole',
            'quantity_min' => '1',
            'quantity_max' => '11',
            'unit_price' => '100000.00',
            'unit_effort_minutes' => '45.00',
            'is_enabled' => true,
        ]);
    }
    $serviceItem = $draft->items()->create([
        'item_key' => 'service.cod_windows',
        'source_type' => 'special_service',
        'source_id' => $service->id,
        'label_ar' => 'تنظيف نوافذ زجاجية',
        'measurement_mode' => 'count',
        'required' => false,
        'is_enabled' => true,
        'input_rules' => [
            'min' => 1,
            'max' => 10,
            'step' => 1,
            'propertyKeys' => ['property.cod_villa'],
        ],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $serviceItem->tariffRules()->create([
            'rule_key' => $mode,
            'cleaning_mode' => $mode,
            'scope_key' => 'whole',
            'quantity_min' => '1',
            'quantity_max' => '11',
            'unit_price' => '25000.00',
            'unit_effort_minutes' => '15.00',
            'is_enabled' => true,
        ]);
    }

    $publication = app(CleaningV3AdminCatalogPublication::class);
    $version = $publication->publish($draft, app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));

    DB::table('cleaning_financial_settings')->delete();
    CleaningFinancialSetting::query()->create([
        ...CleaningRuntimeSettings::financialDefaults(),
        'default_commission_rate' => 20,
        'travel_markup_type' => 'worker_allowance',
        'travel_markup_value' => 15000,
        'cleaning_minimum_order_price' => 10000,
        'supervisor_hourly_rate' => 5000,
        'extension_rate_per_30_minutes' => 10000,
    ]);

    $customer = User::factory()->create([
        'name' => 'أحمد العميل',
        'phone' => '0991112233',
        'is_active' => true,
    ]);
    $address = UserAddress::factory()->create([
        'user_id' => $customer->id,
        'label' => 'منزل العائلة',
        'city' => 'حلب',
        'neighborhood' => 'الفرقان',
        'street' => 'شارع الجامعة الرئيسي',
        'building' => 'بناء النور',
        'floor' => 'الطابق الثالث',
        'directions' => 'مقابل الصيدلية بوابة خضراء',
        'mobile' => '0994445566',
        'latitude' => '36.2021000',
        'longitude' => '37.1343000',
    ]);

    Sanctum::actingAs($customer);
    $revision = test()->getJson('/api/v1/cleaning/v3/customer-preferences')
        ->assertOk()
        ->json('data.addresses.0.revision');

    $form = [
        'contractVersion' => 3,
        'catalogVersionKey' => $version->version_key,
        'catalogRevision' => $version->published_digest,
        'propertyKey' => 'property.cod_villa',
        'cleaningMode' => 'deep',
        'answers' => [
            'room.cod_master_bedroom' => 2,
            'service.cod_windows' => 1,
        ],
        'customerNotes' => 'يرجى التركيز على النوافذ والشرفة الأمامية',
        'pricingPreviewRequested' => true,
        'preferences' => [
            'addressId' => $address->id,
            'addressRevision' => $revision,
            'genderPreference' => 'any',
            'excludedWorkerIds' => [],
        ],
        'appointments' => [[
            'appointmentKey' => 'appointment',
            'visits' => [[
                'occurrenceKey' => 'visit',
                'scheduledDate' => now('Asia/Damascus')->addDays(2)->toDateString(),
                'scheduledTime' => '10:00',
                'durationMinutes' => 120,
                'requiredWorkers' => 1,
            ]],
        ]],
    ];

    if ($withCoupon) {
        $coupon = PlatformCoupon::query()->create([
            'code' => 'CODSAVE',
            'title_ar' => 'خصم نقدي',
            'description_ar' => 'خصم اختبار',
            'section' => 'cleaning',
            'discount_type' => 'fixed',
            'discount_value' => 10000,
            'audience_type' => 'all_users',
            'is_active' => true,
            'total_usage_limit' => 5,
            'per_user_usage_limit' => 5,
            'funding_type' => 'platform',
            'cap_platform_funding_to_revenue' => true,
        ]);
        $form['couponCode'] = $coupon->code;
    }

    $preview = test()->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)->assertOk();
    $form['expectedPricingFingerprint'] = $preview->json('data.commercialPricePreview.pricingFingerprint');

    $quote = test()->postJson('/api/v1/cleaning/v3/quotes', [
        ...$form,
        'paymentMethod' => 'cash_on_delivery',
        'idempotencyKey' => (string) Str::uuid(),
    ])->assertOk()->json('data');

    $confirmation = [
        'quoteId' => $quote['quoteId'],
        'idempotencyKey' => $quote['idempotencyKey'],
        'requestHash' => $quote['requestHash'],
        'quoteSignature' => $quote['signature'],
        'acceptedTotalSyp' => $quote['snapshot']['totalWithAdditionalWorkerFees'],
        'pricingRevision' => 1,
        'pricingFingerprint' => $quote['snapshot']['commercialReview']['pricingFingerprint'],
        'draftFingerprint' => $quote['snapshot']['commercialReview']['draftFingerprint'],
    ];

    $created = test()->postJson('/api/v1/cleaning/v3/bookings', [
        'confirmation' => $confirmation,
        'draft' => $form,
        'termsAccepted' => true,
    ])->assertCreated()
        ->assertJsonPath('data.admissionStatus', 'pending_operational_review')
        ->assertJsonPath('data.paymentStatus', 'unpaid')
        ->assertJsonPath('data.paymentMethod', 'cash_on_delivery')
        ->assertJsonPath('data.canDispatch', false)
        ->json('data');

    $booking = CleaningBooking::query()->findOrFail($created['bookingId']);

    return [$admin, $customer, $booking];
}

it('shows full V3 booking details before admission and allows admin approval and worker acceptance for guarded COD bookings', function (bool $withCoupon): void {
    [$admin, , $booking] = guardedCodTestFixture($withCoupon);
    $visit = $booking->sessions()->sole();

    // 1. Admin dashboard displays complete booking details BEFORE operational admission.
    $this->actingAs($admin);
    $view = Livewire::test(ViewCleaningBooking::class, ['record' => $booking->getRouteKey()])
        ->assertOk()
        ->assertSee('بانتظار الاعتماد وبدء البحث عن العمال')
        ->assertSee('أحمد العميل')
        ->assertSee('0991112233')
        ->assertSee('منزل العائلة')
        ->assertSee('حلب')
        ->assertSee('الفرقان')
        ->assertSee('شارع الجامعة الرئيسي')
        ->assertSee('بناء النور')
        ->assertSee('الطابق الثالث')
        ->assertSee('مقابل الصيدلية بوابة خضراء')
        ->assertSee('فيلا')
        ->assertSee('تنظيف عميق')
        ->assertSee('غرفة نوم رئيسية')
        ->assertSee('كبيرة')
        ->assertSee('تنظيف نوافذ زجاجية')
        ->assertSee('يرجى التركيز على النوافذ والشرفة الأمامية')
        ->assertSee('الدفع عند التسليم (نقدي)')
        ->assertSee('الدفع عند التسليم — المبلغ غير محصّل')
        ->assertSee('200,000 ل.س')
        ->assertSee('25,000 ل.س')
        ->assertSee('15,000 ل.س')
        ->assertSee($withCoupon ? '230,000 ل.س' : '240,000 ل.س');
    if ($withCoupon) {
        $view->assertSee('CODSAVE')->assertSee('10,000 ل.س');
    }

    // 2. Admission review succeeds for guarded COD without requiring deployment-only APK/release gates or external treasury proofs.
    $review = app(CleaningV3OperationalAdmissionReview::class)->review($booking->id);
    expect($review['signedPriceVerified'])->toBeTrue()
        ->and($review['paymentPolicyReady'])->toBeTrue()
        ->and($review['canDispatch'])->toBeTrue()
        ->and($review['blockers'])->toBe([])
        ->and($review['releaseChecksApplicable'])->toBeFalse()
        ->and($review['fundingRequests'][0]['collectionMode'])->toBe('cash_on_delivery');

    // 3. Payment & signed-price controls are NEVER bypassed: tampering price or pausing cash settlement blocks admission.
    $originalTotal = $visit->getRawOriginal('total_price');
    $visit->forceFill(['total_price' => '1.00'])->saveQuietly();
    $tampered = app(CleaningV3OperationalAdmissionReview::class)->review($booking->id);
    expect($tampered['canDispatch'])->toBeFalse()
        ->and($tampered['blockers'])->toContain('SIGNED_PRICE_OR_VISIT_MISMATCH');
    $visit->forceFill(['total_price' => $originalTotal])->saveQuietly();

    config()->set('cleaning_v3_catalog.cash_settlement_enabled', false);
    $paused = app(CleaningV3OperationalAdmissionReview::class)->review($booking->id);
    expect($paused['canDispatch'])->toBeFalse()
        ->and($paused['blockers'])->toContain('CUSTOMER_CASH_COLLECTION_RETIRED')
        ->and($paused['blockers'])->toContain('V3_CASH_SETTLEMENT_PAUSED');
    config()->set('cleaning_v3_catalog.cash_settlement_enabled', true);

    // 4. Admin approves booking via Filament action -> opens dispatch search & notifies eligible workers.
    Livewire::test(ViewCleaningBooking::class, ['record' => $booking->getRouteKey()])
        ->assertActionVisible('reviewV3OperationalAdmission')
        ->assertActionVisible('approveV3OperationalAdmission')
        ->callAction('approveV3OperationalAdmission')
        ->assertHasNoActionErrors();

    $booking->refresh();
    expect(app(CleaningV3OperationalAdmissionPolicy::class)->approved($booking, $visit->fresh()))->toBeTrue()
        ->and(data_get($booking->property_details, 'v3_admission_hold'))->toBeFalse()
        ->and(DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $visit->id)->count())->toBe(1);
    Queue::assertPushed(NotifyEligibleWorkersNewOrderJob::class);

    // 5. Eligible worker discovers and accepts the admitted COD booking.
    CleaningDepositSetting::query()->updateOrCreate(['id' => CleaningDepositSetting::query()->value('id') ?? 1], [
        'minimum_deposit_amount' => 0,
        'restriction_threshold_percent' => 100,
        'allowance_warning_threshold_percent' => 10,
        'trust_minimum_for_dispatch' => 50,
    ]);
    $workerUser = User::factory()->create(['is_active' => true]);
    Worker::factory()->financiallyEligible()->create([
        'user_id' => $workerUser->id,
        'trust_score' => 90,
        'is_active' => true,
        'is_suspended' => false,
    ]);
    $headers = ['X-Cleaning-V3-Capabilities' => 'visit-v3-r1'];
    Sanctum::actingAs($workerUser);
    $this->getJson('/api/v1/cleaning/v3/worker/visits', $headers)
        ->assertOk()
        ->assertJsonPath('data.0.bookingId', $booking->id);
    $this->postJson('/api/v1/cleaning-bookings/'.$booking->id.'/sessions/accept-selected', [
        'sessionIds' => [$visit->id],
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.acceptance.acceptedSessionIds.0', $visit->id);
    expect($visit->fresh()->status->value)->toBe('worker_assigned');
})->with([false, true]);

it('keeps historic untagged cash bookings retired even when dual payment is enabled', function (): void {
    [$admin, , $booking] = guardedCodTestFixture(false);

    // Remove the server-recorded COD tag to simulate a historic untagged cash booking.
    $details = $booking->property_details;
    unset($details['v3_payment_method']);
    $booking->forceFill(['property_details' => $details])->saveQuietly();

    $this->actingAs($admin);
    expect(OperationalCustomerPayment::isGuardedV3CashOnDelivery($booking->fresh()))->toBeFalse()
        ->and(OperationalCustomerPayment::legacyCashRetired($booking->fresh()))->toBeTrue();

    $review = app(CleaningV3OperationalAdmissionReview::class)->review($booking->id);
    expect($review['canDispatch'])->toBeFalse()
        ->and($review['blockers'])->toContain('CUSTOMER_CASH_COLLECTION_RETIRED')
        ->and($review['blockers'])->toContain('V3_COMMERCIAL_RELEASE_NOT_READY');

    $approval = app(CleaningV3OperationalApprovalService::class)->approve($booking->id);
    expect($approval['approved'])->toBeFalse();
});

it('displays measured rooms, dirtiness levels, deep scopes, preferred and excluded workers before approval', function (): void {
    [$admin, , $booking] = guardedCodTestFixture(false);
    $visit = $booking->sessions()->sole();

    $preferredUser = User::factory()->create(['name' => 'خالد المفضل', 'is_active' => true]);
    $preferredWorker = Worker::factory()->create(['user_id' => $preferredUser->id, 'first_name' => 'خالد']);
    $excludedUser = User::factory()->create(['name' => 'سامر المستبعد', 'is_active' => true]);
    $excludedWorker = Worker::factory()->create(['user_id' => $excludedUser->id, 'first_name' => 'سامر']);

    $details = $booking->property_details;
    $details['v3_preferred_worker_ids'] = [$preferredWorker->id];
    $details['v3_excluded_worker_ids'] = [$excludedWorker->id];
    $booking->forceFill(['property_details' => $details])->saveQuietly();

    $snapshot = $visit->pricing_snapshot;
    $snapshot['taskGroups'][] = [
        'itemKey' => 'room.cod_master_bedroom',
        'scopeKey' => 'walls',
        'label' => 'صالة استقبال واسعة',
        'measurementMode' => 'count',
        'quantity' => '1.00',
        'effortMinutes' => 75,
        'cleaningMode' => 'regular',
        'estimatedBaseAmountSyp' => '120000.00',
        'roomMeasurement' => [
            'roomInstanceId' => 'room-1',
            'componentKey' => 'room-1',
            'measurementMode' => 'oversize',
            'actualAreaSqm' => '48.50',
            'cleaningMode' => 'regular',
            'dirtLevelKey' => 'heavy',
            'scopeKeys' => ['floors', 'walls', 'windows'],
        ],
    ];
    $visit->forceFill(['pricing_snapshot' => $snapshot])->saveQuietly();

    $this->actingAs($admin);
    Livewire::test(ViewCleaningBooking::class, ['record' => $booking->getRouteKey()])
        ->assertOk()
        ->assertSee('مختلط (عادي وعميق)')
        ->assertSee('اتساخ شديد')
        ->assertSee('صالة استقبال واسعة')
        ->assertSee('48.5 م²')
        ->assertSee('الأرضيات، الجدران، النوافذ')
        ->assertSee('خالد المفضل')
        ->assertSee('سامر المستبعد');
});
