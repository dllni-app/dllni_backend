<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Cleaning\Models\CleaningHomeType;
use Modules\Cleaning\Models\CleaningV3CatalogVersion;
use Modules\Cleaning\Services\CleaningOperationsReportingService;
use Modules\Cleaning\Services\CleaningV3AdminCatalogPublication;
use Modules\Cleaning\Services\CleaningV3CatalogReviewManifestService;
use Modules\Cleaning\Services\CleaningV3SignedQuoteEnvelope;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function adminCashCatalogFixture(): array
{
    config()->set([
        'shamcash.cleaning_required' => false,
        'cleaning_v3_catalog.admin_publication_enabled' => true,
        'cleaning_v3_catalog.read_enabled' => true,
        'cleaning_v3_catalog.cash_quote_enabled' => true,
        'cleaning_v3_catalog.new_quote_archive_enabled' => true,
        'app.key' => 'base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=',
    ]);
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    test()->actingAs($admin);
    $source = CleaningHomeType::query()->create([
        'section' => CleaningHomeType::SECTION_PROPERTY, 'code' => 'qa_admin_cash',
        'booking_value' => 'qa_admin_cash', 'title' => 'QA property', 'is_active' => true,
    ]);
    $version = CleaningV3CatalogVersion::query()->create(['title' => 'Cash catalog']);
    $item = $version->items()->create([
        'item_key' => 'qa.room', 'source_type' => 'property', 'source_id' => $source->id,
        'label_ar' => 'QA room', 'measurement_mode' => 'count', 'required' => true,
        'input_rules' => ['min' => 1, 'max' => 5, 'step' => 1],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $item->tariffRules()->create([
            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
            'quantity_min' => '1', 'quantity_max' => '6', 'unit_price' => '100000.00',
            'unit_effort_minutes' => '30.00', 'is_enabled' => true,
        ]);
    }

    return [$admin, $version, $item];
}

/** Equipment is selected only by a linked special-service answer. */
function adminCashEquipmentService(CleaningV3CatalogVersion $draft): void
{
    $service = \Modules\Cleaning\Models\CleaningSpecialService::query()->create([
        'name' => 'QA equipment service', 'pricing_unit' => 'piece',
        'base_unit_price' => 100000, 'is_active' => true,
    ]);
    $item = $draft->items()->where('item_key', 'qa.room')->firstOrFail();
    $draft->items()->create([
        'item_key' => 'qa.property', 'source_type' => 'property', 'source_id' => $item->source_id,
        'label_ar' => 'QA property', 'measurement_mode' => 'fixed', 'required' => false, 'is_enabled' => true,
    ]);
    $item->update([
        'source_type' => 'special_service', 'source_id' => $service->id,
        'input_rules' => [...$item->input_rules, 'propertyKeys' => ['qa.property'], 'materialServiceQuantities' => []],
    ]);
}

it('derives new material tariff snapshots from the material type and preserves published prices', function (): void {
    [, $draft] = adminCashCatalogFixture();
    $unit = Modules\Cleaning\Models\CleaningMaterialUnit::query()->create([
        'name' => 'Material pricing liter', 'code' => 'qa-price-liter', 'symbol' => 'l', 'is_active' => true,
    ]);
    $type = Modules\Cleaning\Models\CleaningMaterialType::query()->create([
        'name' => 'Canonical price type', 'cleaning_material_unit_id' => $unit->id,
        'price_per_unit' => 125.25, 'is_active' => true,
    ]);
    $material = $draft->items()->create([
        'item_key' => 'qa.canonical-material', 'source_type' => 'material', 'source_id' => $type->id,
        'label_ar' => 'Canonical material', 'measurement_mode' => 'count', 'required' => false,
        'input_rules' => ['min' => 1, 'max' => 5, 'step' => 1],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $rule = $material->tariffRules()->create([
            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
            'quantity_min' => '1', 'quantity_max' => '6', 'unit_price' => '9999.00',
            'unit_effort_minutes' => '5.00', 'is_enabled' => true,
        ]);
        expect($rule->fresh()->unit_price)->toBe('125.25');
    }
    $publisher = app(CleaningV3AdminCatalogPublication::class);
    $manifest = app(CleaningV3CatalogReviewManifestService::class);
    expect($publisher->issues($draft))->toBeEmpty();
    $type->update(['price_per_unit' => 200.50]);
    expect($publisher->issues($draft))->toContain('MATERIAL_TYPE_PRICE_CHANGED:qa.canonical-material');
    expect(fn () => $publisher->publish($draft, $manifest->fingerprint($draft)))
        ->toThrow(ValidationException::class);

    foreach ($material->tariffRules()->get() as $rule) {
        $rule->save();
        expect($rule->fresh()->unit_price)->toBe('200.50');
    }
    $published = $publisher->publish($draft, $manifest->fingerprint($draft));
    $digest = $published->published_digest;
    $type->update(['price_per_unit' => 350]);
    expect($manifest->fingerprint($published))->toBe($digest)
        ->and($material->tariffRules()->pluck('unit_price')->all())->toBe(['200.50', '200.50']);
    expect(fn () => $material->tariffRules()->first()->update(['unit_price' => '350.00']))
        ->toThrow(LogicException::class);
});

test('admin publishes the exact reviewed priced catalog and copies it without mutating history', function (): void {
    [$admin, $draft, $item] = adminCashCatalogFixture();
    $publication = app(CleaningV3AdminCatalogPublication::class);
    $manifest = app(CleaningV3CatalogReviewManifestService::class);
    $this->getJson('/api/v1/cleaning/catalog/v3')->assertStatus(503);
    $oldHash = $manifest->fingerprint($draft);
    $item->tariffRules()->first()->update(['unit_price' => '110000.00']);
    expect(fn () => $publication->publish($draft, $oldHash))->toThrow(DomainException::class, 'V3_CATALOG_REVIEW_CHANGED');
    $hash = $manifest->fingerprint($draft);
    $published = $publication->publish($draft, $hash);
    expect($published->status)->toBe('published')
        ->and((int) $published->published_by)->toBe($admin->id)
        ->and(CleaningV3AdminCatalogPublication::digest())->toBe($hash);
    $this->getJson('/api/v1/cleaning/catalog/v3')->assertOk()
        ->assertJsonPath('data.catalogRevision', $hash)
        ->assertJsonPath('data.capabilities.createEnabled', false);
    expect(fn () => $item->update(['label_ar' => 'tampered']))->toThrow(LogicException::class);
    $copy = $publication->duplicate($published);
    expect($copy->status)->toBe('draft')->and($copy->items()->count())->toBe(1);
    $copy->items()->first()->tariffRules()->first()->update(['unit_price' => '120000.00']);
    expect($published->items()->first()->tariffRules()->first()->unit_price)->toBe('110000.00');
    $newHash = $manifest->fingerprint($copy);
    $publication->publish($copy, $newHash);
    $this->getJson('/api/v1/cleaning/catalog/v3')->assertOk()->assertJsonPath('data.catalogRevision', $newHash);
    expect($published->fresh()->published_digest)->toBe($hash);
    // Raw SQL corruption must fail closed, even if the activation pointer is intact.
    DB::table('cleaning_v3_catalog_items')->where('catalog_version_id', $copy->id)->update(['label_ar' => 'tampered']);
    $this->getJson('/api/v1/cleaning/catalog/v3')->assertStatus(503);
});

test('cost-only V3 materials are server-derived, frozen per day and automatically allocated after verified payment', function (bool $shortage, bool $mixed = false): void {
    [$admin, $draft] = adminCashCatalogFixture();
    Illuminate\Support\Facades\Queue::fake();
    Illuminate\Support\Facades\Notification::fake();
    config()->set([
        'cleaning_v3_catalog.new_booking_admission_enabled' => true,
        'cleaning_v3_catalog.operational_approval_enabled' => true,
        'cleaning_v3_catalog.independent_daily_bookings_enabled' => true,
        'cleaning_v3_catalog.cash_settlement_enabled' => true,
        'cleaning_worker_update.enabled' => true,
        'cleaning_worker_update.min_supported_version_code' => 1,
        'cleaning_worker_update.latest_version_code' => 1,
        'cleaning_worker_update.apk_sha256' => str_repeat('a', 64),
        'cleaning_worker_update.signing_certificate_sha256' => str_repeat('b', 64),
        'cleaning_worker_update.allowed_download_host' => 'updates.example.test',
        'cleaning_worker_update.download_url' => 'https://updates.example.test/worker.apk',
    ]);
    app()->instance(Modules\Cleaning\Services\CleaningV3ReleaseReadiness::class,
        new class implements Modules\Cleaning\Services\CleaningV3ReleaseReadiness
        {
            public function audit(): array
            {
                return ['readyForCommercialLaunch' => true, 'blockerCodes' => []];
            }
        });
    $room = Modules\Cleaning\Models\CleaningRoomType::query()->create([
        'code' => 'qa_supply_room', 'name' => 'Supply room', 'is_active' => true,
    ]);
    $roomItem = $draft->items()->create([
        'item_key' => 'qa.supply-room', 'source_type' => 'room', 'source_id' => $room->id,
        'label_ar' => 'Supply room', 'measurement_mode' => 'count', 'required' => false,
        'input_rules' => ['min' => 1, 'max' => 5, 'step' => 1, 'materialRoomSize' => 'medium'],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $roomItem->tariffRules()->create([
            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole', 'quantity_min' => '1', 'quantity_max' => '6',
            'unit_price' => $mixed && $mode === 'deep' ? '2000.00' : '1000.00', 'unit_effort_minutes' => '10.00', 'is_enabled' => true,
        ]);
    }
    $units = [];
    $types = [];
    $stock = [];
    foreach ([['qa-supply-liter', 100.50, 0.125], ['pack', 50, 0.200]] as $index => [$code, $price, $quantity]) {
        $unit = Modules\Cleaning\Models\CleaningMaterialUnit::query()->create([
            'name' => 'Unit '.$index, 'code' => $code, 'symbol' => 'u'.$index, 'is_active' => true,
        ]);
        $type = Modules\Cleaning\Models\CleaningMaterialType::query()->create([
            'name' => 'Supply '.$index, 'cleaning_material_unit_id' => $unit->id, 'price_per_unit' => $price, 'is_active' => true,
        ]);
        $rule = Modules\Cleaning\Models\CleaningMaterialTypeQuantityRule::query()->create([
            'cleaning_material_type_id' => $type->id, 'room_type' => $room->code, 'room_size' => 'medium',
            'cleaning_mode' => $mixed ? null : 'regular', 'quantity_per_room' => $quantity, 'is_active' => true,
        ]);
        $draft->items()->create([
            'item_key' => 'qa.material-'.$index, 'source_type' => 'material', 'source_id' => $type->id,
            'label_ar' => $type->name, 'measurement_mode' => 'fixed', 'required' => false,
            'input_rules' => ['materialSupply' => true],
        ]);
        $stock[] = Modules\Cleaning\Models\CleaningMaterial::query()->create([
            'name' => 'Stock '.$index, 'cleaning_material_type_id' => $type->id,
            'stock_quantity' => 10, 'low_stock_threshold' => 0, 'is_active' => true,
        ]);
        $units[] = $unit;
        $types[] = $type;
    }
    $pub = app(CleaningV3AdminCatalogPublication::class);
    $manifest = app(CleaningV3CatalogReviewManifestService::class);
    expect($pub->issues($draft))->toBeEmpty();
    $version = $pub->publish($draft, $manifest->fingerprint($draft));
    $types[0]->update(['price_per_unit' => 200]);
    $types[0]->quantityRules()->first()->update(['quantity_per_room' => 0.500]);
    expect($manifest->fingerprint($version))->toBe($version->published_digest);

    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'v3_supervisor_visit_compensation' => 15000,
        'commission_type' => 'percent', 'default_commission_rate' => 10,
    ]);
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    $identity = ['catalogVersionKey' => $version->version_key, 'catalogRevision' => $version->published_digest];
    $answers = ['qa.room' => 1, 'qa.supply-room' => 3];
    $roomModes = $mixed ? ['qa.supply-room' => ['regular' => 1, 'deep' => 2]] : null;
    $work = app(Modules\Cleaning\Services\CleaningV3PublishedWorkloadPreviewService::class)->previewForm(
        $version, $version->published_digest, $answers, 'regular', requestedWorkers: 1, roomModeCounts: $roomModes,
    );
    expect($work['estimatedEffortMinutes'])->toBe('60.00')
        ->and($work['materialsPreview']['items'][0]['quantity'])->toBe('0.375')
        ->and($work['materialsPreview']['items'][0]['totalPriceSyp'])->toBe('37.69')
        ->and($work['materialsPreview']['items'][1]['quantity'])->toBe('1.000');
    $start = now('Asia/Damascus')->addDays(2);
    $rule = [
        ...$identity, 'seriesKey' => 'supply-series', 'startDate' => $start->toDateString(), 'startTime' => '09:00',
        'weekdays' => [(int) $start->dayOfWeekIso], 'intervalWeeks' => 1, 'occurrenceCount' => 2,
        'durationMinutes' => 90, 'requiredWorkers' => 2, 'exceptions' => [],
    ];
    $recurrence = app(Modules\Cleaning\Services\CleaningV3WeeklyRecurrencePreviewService::class)->preview($rule);
    $form = [
        ...$identity, 'contractVersion' => 3, 'cleaningMode' => 'regular', 'answers' => $answers, 'pricingPreviewRequested' => true,
        ...($roomModes === null ? [] : ['roomModeCounts' => $roomModes]),
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision, 'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'recurrenceRule' => $rule,
        'appointments' => array_map(fn ($appointment) => [
            'appointmentKey' => $appointment['appointmentKey'],
            'visits' => array_map(fn ($visit) => array_intersect_key($visit, array_flip(['occurrenceKey', 'scheduledDate', 'scheduledTime', 'durationMinutes', 'requiredWorkers'])), $appointment['visits']),
        ], $recurrence['appointments']),
    ];
    $previewUrl = '/api/v1/cleaning/v3/visit-plan/preview';
    $this->postJson($previewUrl, $form)->assertStatus(422)->assertJsonPath('code', 'V3_MATERIAL_SELECTION_REQUIRED');
    $this->postJson($previewUrl, [...$form, 'materials' => ['choice' => 'platform_missing', 'materialTypeIds' => [999999]]])->assertStatus(422);
    $this->postJson($previewUrl, [...$form, 'answers' => [...$answers, 'qa.material-0' => 4], 'materials' => ['choice' => 'customer_all', 'materialTypeIds' => []]])->assertStatus(422);
    $customerForm = [...$form, 'materials' => ['choice' => 'customer_all', 'materialTypeIds' => []]];
    $none = $this->postJson($previewUrl, $customerForm)->assertOk()->json('data');
    $allForm = [...$form, 'materials' => ['choice' => 'platform_all', 'materialTypeIds' => []]];
    $all = $this->postJson($previewUrl, $allForm)->assertOk()->json('data');
    if ($mixed) {
        expect($all['capacityCheck']['roomCleaningMode'])->toBe('mixed')
            ->and($all['capacityCheck']['roomModeCounts'])->toBe($roomModes);
        $this->postJson('/api/v1/cleaning/v3/workload/preview', [
            ...$identity, 'answers' => $answers, 'cleaningMode' => 'regular',
            'roomModeCounts' => $roomModes, 'requestedWorkers' => 1,
        ])->assertOk()->assertJsonPath('data.roomCleaningMode', 'mixed')
            ->assertJsonPath('data.estimatedBaseAmountSyp', '105000.00');
        $this->postJson($previewUrl, [...$allForm, 'roomModeCounts' => ['qa.supply-room' => ['regular' => 1, 'deep' => 1]]])
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_ROOM_MODE_ALLOCATION');
    }
    $missingForm = [...$form, 'materials' => ['choice' => 'platform_missing', 'materialTypeIds' => [$types[0]->id]]];
    $missing = $this->postJson($previewUrl, $missingForm)->assertOk()->json('data');
    expect($none['capacityCheck']['materialRequirements']['totalAmountSyp'])->toBe('0.00')
        ->and($all['capacityCheck']['materialRequirements']['totalAmountSyp'])->toBe('87.69')
        ->and($missing['capacityCheck']['materialRequirements']['totalAmountSyp'])->toBe('37.69');
    foreach ([$all, $missing] as $priced) {
        expect($priced['capacityCheck']['visits'][0]['taskGroups'])->toBe($none['capacityCheck']['visits'][0]['taskGroups'])
            ->and($priced['capacityCheck']['visits'][0]['effortMinutes'])->toBe($none['capacityCheck']['visits'][0]['effortMinutes']);
    }
    expect($all['commercialPricePreview']['totals']['addonsAmountSyp'])->toBe('175.38')
        ->and($missing['commercialPricePreview']['totals']['addonsAmountSyp'])->toBe('75.38')
        ->and($missing['commercialPricePreview']['pricingFingerprint'])->not->toBe($all['commercialPricePreview']['pricingFingerprint']);
    $form = [...$missingForm, 'expectedPricingFingerprint' => $missing['commercialPricePreview']['pricingFingerprint']];
    $key = cleaningPaymentSandboxFixture();
    $this->postJson('/api/v1/cleaning/v3/quotes', [...$allForm, 'termsAccepted' => true, 'expectedPricingFingerprint' => $form['expectedPricingFingerprint'], 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertStatus(409);
    $quote = $this->postJson('/api/v1/cleaning/v3/quotes', [...$form, 'termsAccepted' => true, 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertOk()->json('data');
    expect($quote['snapshot']['dailyAppointments'])->toHaveCount(2);
    $signedVisits = array_values($quote['snapshot']['settlementBasis']['visits']);
    expect($signedVisits[0]['materialRequirements']['lines'][0]['quantity'])->toBe('0.375')
        ->and($signedVisits[1]['materialRequirements']['lines'][0]['unitPriceSyp'])->toBe('100.50');
    // An insufficient stock check rejects payment initiation; stock is not
    // reserved until collection actually succeeds.
    $stock[0]->update(['stock_quantity' => 0.1]);
    $this->postJson('/api/v1/user/payments', ['section' => 'cleaning', 'quoteId' => $quote['quoteId'],
        'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertConflict();
    $stock[0]->update(['stock_quantity' => 10]);
    $payment = $this->postJson('/api/v1/user/payments', ['section' => 'cleaning', 'quoteId' => $quote['quoteId'],
        'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertStatus(202)->json('data');
    expect($stock[0]->fresh()->stock_quantity)->toEqual(10);
    if ($shortage) {
        $stock[0]->update(['stock_quantity' => 0.1]);
    }
    cleaningPaymentVerifiedEvent($payment, $key, 4, 441777);
    $finalizer = app(App\Services\Payments\PaidCheckoutFinalizer::class);
    $receipt = $finalizer->finalize($payment['checkoutId']);
    expect($receipt['bookings'])->toHaveCount(2);
    expect($finalizer->finalize($payment['checkoutId']))->toBe($receipt);
    expect(DB::table('customer_payment_checkouts')->where('id', $payment['checkoutId'])->value('state'))->toBe('completed');
    if ($shortage) {
        expect($stock[0]->fresh()->stock_quantity)->toEqual(0.1);
        foreach ($receipt['bookings'] as $entry) {
            $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($entry['bookingId']);
            expect($booking->materials()->count())->toBe(0)
                ->and(app(Modules\Cleaning\Services\CleaningV3MaterialPreparation::class)->displayStatus($booking))->toBe('stock_issue');
        }
        $stock[0]->update(['stock_quantity' => 10]);
    }
    Sanctum::actingAs($admin);
    $prep = app(Modules\Cleaning\Services\CleaningV3MaterialPreparation::class);
    foreach ($receipt['bookings'] as $entry) {
        $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($entry['bookingId']);
        if ($entry['admissionStatus'] !== 'approved') {
            throw new RuntimeException(json_encode(app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview::class)->inspect($booking->id), JSON_THROW_ON_ERROR));
        }
        if ($mixed) {
            expect($booking->property_details['room_mode_counts'])->toBe($roomModes);
            $groups = collect($booking->sessions()->sole()->pricing_snapshot['taskGroups'])
                ->where('itemKey', 'qa.supply-room')->keyBy('cleaningMode');
            expect($groups->count())->toBe(2)
                ->and($groups['regular']['quantity'])->toBe('1.00')
                ->and($groups['deep']['quantity'])->toBe('2.00');
        }
        expect($booking->materialKit()->sole()->status)->toBe($shortage ? 'preparing' : 'ready')
            ->and($prep->projection($booking)['lines'][0]['required'])->toEqual(0.375);
        expect($prep->allocate($booking))->toBe($shortage ? 'allocated' : 'already_allocated');
        expect($prep->allocate($booking))->toBe('already_allocated');
        expect($booking->materials()->sole()->total_price)->toEqual(37.69)
            ->and($booking->materials()->sole()->unit_price)->toEqual(100.50);
    }
    expect($stock[0]->fresh()->stock_quantity)->toEqual(9.25)
        ->and($stock[1]->fresh()->stock_quantity)->toEqual(10);
    $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($receipt['bookings'][0]['bookingId']);
    $visit = $booking->sessions()->sole();
    $supervisor = User::factory()->create(['is_active' => true]);
    $supervisor->assignRole(Role::findOrCreate('Cleaning Supervisor', 'web'));
    $inventory = '/api/v1/supervisor/bookings/'.$booking->id.'/inventory';
    $receive = '/api/v1/supervisor/bookings/'.$booking->id.'/supplies/receive';
    $body = ['visitId' => $visit->id, 'reservationIds' => []];
    Sanctum::actingAs($supervisor);
    $this->getJson($inventory)->assertNotFound();
    $this->postJson($receive, $body)->assertNotFound();
    Sanctum::actingAs($admin);
    app(Modules\Cleaning\Services\CleaningSupervisorAssignmentService::class)->assign($admin, $booking->id, $supervisor->id, null, true);
    Sanctum::actingAs($supervisor);
    $this->getJson($inventory)->assertOk()->assertJsonPath('data.canReceiveSupplies', true)
        ->assertJsonPath('data.receiptVisitId', $visit->id)->assertJsonCount(0, 'data.receiptReservationIds');
    $this->postJson('/api/v1/supervisor/bookings/'.$booking->id.'/materials/receive')->assertConflict();
    $this->postJson($receive, [...$body, 'reservationIds' => [999999]])->assertConflict();
    expect($booking->materialKit()->sole()->status)->toBe('ready');
    $this->postJson($receive, $body)->assertOk()->assertJsonPath('data.materialStatus', 'received')
        ->assertJsonPath('data.materialKit.receivedBySupervisorUserId', $supervisor->id)
        ->assertJsonPath('data.materialKit.receivedByWorkerId', null)
        ->assertJsonPath('data.canReceiveSupplies', false);
    $receivedAt = $booking->materialKit()->sole()->received_at;
    $this->postJson($receive, $body)->assertOk()->assertJsonPath('data.materialStatus', 'received');
    expect($booking->materialKit()->sole()->received_at->equalTo($receivedAt))->toBeTrue()
        ->and($stock[0]->fresh()->stock_quantity)->toEqual(9.25);
})->with(['ordinary paid allocation' => [false], 'stock changed after initiation' => [true], 'mixed room paid allocation' => [false, true]]);

test('incomplete pricing and non-administrators cannot publish', function (): void {
    [, $draft, $item] = adminCashCatalogFixture();
    $publication = app(CleaningV3AdminCatalogPublication::class);
    $manifest = app(CleaningV3CatalogReviewManifestService::class);
    $item->tariffRules()->where('cleaning_mode', 'deep')->first()->delete();
    expect(fn () => $publication->publish($draft, $manifest->fingerprint($draft)))->toThrow(ValidationException::class);
    expect($draft->fresh()->status)->toBe('draft');
    $this->actingAs(User::factory()->create());
    expect(fn () => $publication->publish($draft, $manifest->fingerprint($draft)))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
});

test('published cash quote is signed unpaid and replays without creating funding or booking', function (): void {
    [, $draft] = adminCashCatalogFixture();
    config()->set('cleaning_v3_catalog.new_booking_admission_enabled', false);
    $publication = app(CleaningV3AdminCatalogPublication::class);
    $manifest = app(CleaningV3CatalogReviewManifestService::class);
    $version = $publication->publish($draft, $manifest->fingerprint($draft));
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'supervisor_hourly_rate' => 5000, 'extension_rate_per_30_minutes' => 10000,
    ]);
    $form = [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key,
        'catalogRevision' => $version->published_digest, 'cleaningMode' => 'regular',
        'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision,
            'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDay()->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => 1,
        ]]]],
    ];
    $preview = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)->assertOk();
    $form['expectedPricingFingerprint'] = $preview->json('data.commercialPricePreview.pricingFingerprint');
    $form['idempotencyKey'] = (string) Illuminate\Support\Str::uuid();
    $url = '/api/v1/cleaning/v3/quotes';
    $bookings = DB::table('cleaning_bookings')->count();
    $result = $this->postJson($url, $form)->assertOk()
        ->assertJsonPath('data.paymentMethod', 'cash_on_delivery')
        ->assertJsonPath('data.paymentStatus', 'unpaid')
        ->assertJsonPath('data.snapshot.paymentStatus', 'unpaid')
        ->assertJsonPath('data.snapshot.totalWithAdditionalWorkerFees', '201000.00')
        ->assertJsonPath('data.canCharge', false)
        ->assertJsonPath('data.canCreateBooking', false);
    $envelope = array_intersect_key($result->json('data'), array_flip(['quoteId', 'customerId', 'issuedAt', 'expiresAt', 'snapshot', 'signature']));
    expect(app(CleaningV3SignedQuoteEnvelope::class)->verify($envelope, $customer->id, $version->version_key, $version->published_digest)['paymentMethod'])->toBe('cash_on_delivery');
    $this->postJson($url, $form)->assertOk()->assertJsonPath('data.quoteId', $result->json('data.quoteId'));
    $this->postJson($url, [...$form, 'paymentStatus' => 'paid'])->assertStatus(422);
    DB::table('cleaning_financial_settings')->update(['travel_markup_value' => 2000]);
    $this->postJson($url, $form)->assertStatus(409)->assertJsonPath('code', 'REQUOTE_REQUIRED');
    $this->postJson('/api/v1/cleaning/v3/bookings', $form)->assertStatus(503);
    expect(DB::table('cleaning_booking_quotes')->count())->toBe(1)
        ->and(DB::table('cleaning_bookings')->count())->toBe($bookings)
        ->and(DB::table('cleaning_visit_funding_reservations')->count())->toBe(0);
});

test('paid team bookings dispatch before supervisor assignment and receive materials and equipment atomically', function (string $preferredScenario): void {
    [$admin, $draft] = adminCashCatalogFixture();
    Illuminate\Support\Facades\Queue::fake();
    Illuminate\Support\Facades\Notification::fake();
    config()->set([
        'cleaning_v3_catalog.new_booking_admission_enabled' => true,
        'cleaning_v3_catalog.operational_approval_enabled' => true,
        'cleaning_v3_catalog.cash_settlement_enabled' => true,
        'cleaning_worker_update.enabled' => true,
        'cleaning_worker_update.min_supported_version_code' => 1,
        'cleaning_worker_update.latest_version_code' => 1,
        'cleaning_worker_update.apk_sha256' => str_repeat('a', 64),
        'cleaning_worker_update.signing_certificate_sha256' => str_repeat('b', 64),
        'cleaning_worker_update.allowed_download_host' => 'updates.example.test',
        'cleaning_worker_update.download_url' => 'https://updates.example.test/worker.apk',
    ]);
    // Only the external release evidence boundary is stubbed. The real
    // publication, signature, funding, roster, inventory and admission run.
    app()->instance(Modules\Cleaning\Services\CleaningV3ReleaseReadiness::class,
        new class implements Modules\Cleaning\Services\CleaningV3ReleaseReadiness
        {
            public function audit(): array
            {
                return ['readyForCommercialLaunch' => true, 'blockerCodes' => []];
            }
        });
    $unit = Modules\Cleaning\Models\CleaningMaterialUnit::query()->create([
        'name' => 'Bottle', 'code' => 'qa-bottle', 'symbol' => 'btl', 'is_active' => true,
    ]);
    $type = Modules\Cleaning\Models\CleaningMaterialType::query()->create([
        'name' => 'Cleaning liquid', 'cleaning_material_unit_id' => $unit->id,
        'price_per_unit' => 100, 'is_active' => true,
    ]);
    $product = Modules\Cleaning\Models\CleaningMaterial::query()->create([
        'name' => 'QA stock', 'cleaning_material_type_id' => $type->id,
        'stock_quantity' => 10, 'low_stock_threshold' => 0, 'is_active' => true,
    ]);
    $material = $draft->items()->create([
        'item_key' => 'qa.material', 'source_type' => 'material', 'source_id' => $type->id,
        'label_ar' => 'Cleaning liquid', 'measurement_mode' => 'count',
        'input_rules' => ['min' => 1, 'max' => 5, 'step' => 1], 'required' => false,
    ]);
    $asset = Modules\Cleaning\Models\CleaningSpecialServiceEquipment::query()->create([
        'name' => 'QA equipment', 'asset_code' => 'QA-AUTO-DISPATCH', 'status' => 'available',
        'buffer_before_minutes' => 15, 'buffer_after_minutes' => 15, 'is_active' => true,
    ]);
    adminCashEquipmentService($draft);
    $draft->items()->create([
        'item_key' => 'qa.auto_tool', 'source_type' => 'equipment', 'source_id' => $asset->id,
        'label_ar' => 'Equipment', 'measurement_mode' => 'piece', 'required' => false, 'is_enabled' => true,
        'input_rules' => ['equipmentUnitPriceSyp' => '100.00', 'equipmentServiceKeys' => ['qa.room']],
    ]);
    foreach (['regular', 'deep'] as $mode) {
        $material->tariffRules()->create([
            'rule_key' => $mode, 'cleaning_mode' => $mode, 'scope_key' => 'whole',
            'quantity_min' => '1', 'quantity_max' => '6', 'unit_price' => '100.00',
            'unit_effort_minutes' => '5.00', 'is_enabled' => true,
        ]);
    }
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'commission_type' => 'percent', 'default_commission_rate' => 10,
        'v3_supervisor_visit_compensation' => 15000,
    ]);
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $preferredWorkers = [];
    if ($preferredScenario !== 'ordinary') {
        foreach (['preferred', 'replacement', 'busy'] as $kind) {
            $worker = App\Models\Worker::factory()->financiallyEligible()->create([
                'user_id' => User::factory()->create(['is_active' => true])->id,
                'gender' => 'male', 'trust_score' => 90,
                'is_active' => true, 'is_suspended' => false,
            ]);
            $preferredWorkers[$kind] = $worker;
            // Historical completed legacy data, not an unpaid new booking.
            // The current order below still goes through actual Sham Cash verification.
            Modules\Cleaning\Models\CleaningBooking::withoutEvents(fn () =>
                Modules\Cleaning\Models\CleaningBooking::factory()->create([
                    'customer_id' => $customer->id, 'worker_id' => $worker->id,
                    'status' => 'completed', 'scheduled_date' => now()->subWeek(),
                    'scheduled_time' => '09:00', 'total_hours' => 2,
                ]));
        }
        Modules\Cleaning\Models\CleaningBooking::withoutEvents(fn () =>
            Modules\Cleaning\Models\CleaningBooking::factory()->create([
                'customer_id' => User::factory()->create()->id,
                'worker_id' => $preferredWorkers['busy']->id, 'status' => 'worker_assigned',
                'scheduled_date' => now('Asia/Damascus')->addDay()->toDateString(),
                'scheduled_time' => '08:00', 'total_hours' => 3,
            ]));
        $history = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.previousWorkers');
        expect(collect($history)->pluck('workerId')->all())->toEqual(array_values(array_map(fn ($w) => $w->id, $preferredWorkers)));
        $availability = $this->postJson('/api/v1/cleaning/v3/customer-preferences/availability', ['visits' => [[
            'date' => now('Asia/Damascus')->addDay()->toDateString(), 'time' => '09:00', 'durationMinutes' => 150,
        ]]])->assertOk()->json('data.previousWorkers');
        $byId = collect($availability)->keyBy('workerId');
        expect($byId[$preferredWorkers['preferred']->id]['available'])->toBeTrue()
            ->and($byId[$preferredWorkers['busy']->id]['available'])->toBeFalse()
            ->and(substr($byId[$preferredWorkers['busy']->id]['conflicts'][0]['nextStartAt'], 11, 5))->toBe('11:00');
    }
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    $form = [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key,
        'catalogRevision' => $version->published_digest, 'cleaningMode' => 'regular',
        'propertyKey' => 'qa.property', 'answers' => ['qa.room' => 2, 'qa.material' => 2], 'pricingPreviewRequested' => true,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision,
            'genderPreference' => 'any', 'excludedWorkerIds' => [],
            ...($preferredScenario !== 'ordinary' ? ['preferredWorkerIds' => [$preferredWorkers['preferred']->id]] : [])],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDay()->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 150, 'requiredWorkers' => 2,
        ]]]],
    ];
    if ($preferredScenario !== 'ordinary') {
        $busy = $form;
        $busy['preferences']['preferredWorkerIds'] = [$preferredWorkers['busy']->id];
        $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $busy)
            ->assertUnprocessable()->assertJsonPath('code', 'V3_PREFERRED_WORKER_UNAVAILABLE');
    }
    $form['expectedPricingFingerprint'] = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)
        ->assertOk()->json('data.commercialPricePreview.pricingFingerprint');
    $key = cleaningPaymentSandboxFixture();
    $quote = $this->postJson('/api/v1/cleaning/v3/quotes', [...$form, 'termsAccepted' => true, 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])
        ->assertOk()->json('data');
    $payment = $this->postJson('/api/v1/user/payments', ['section' => 'cleaning', 'quoteId' => $quote['quoteId'],
        'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertStatus(202)->json('data');
    cleaningPaymentVerifiedEvent($payment, $key, 4, 441778);
    $finalizer = app(App\Services\Payments\PaidCheckoutFinalizer::class);
    $receipt = $finalizer->finalize($payment['checkoutId']);
    expect($receipt['bookings'][0]['admissionStatus'])->toBe('approved');
    $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($receipt['bookings'][0]['bookingId']);
    $visit = $booking->sessions()->sole();
    $kit = $booking->materialKit()->sole();
    expect($kit->status)->toBe('ready')
        ->and($booking->supervisorAssignments()->count())->toBe(0)
        ->and($booking->materials()->count())->toBe(1)
        ->and($product->fresh()->stock_quantity)->toEqual(8)
        ->and(DB::table('cleaning_v3_operational_approvals')->where('booking_id', $booking->id)->value('approved_by'))->toBeNull()
        ->and(DB::table('cleaning_v3_operational_approvals')->where('booking_id', $booking->id)->count())->toBe(1)
        ->and(DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $visit->id)->count())->toBe(1)
        ->and(DB::table('cleaning_v3_cash_movements')->count())->toBe(0);
    expect($finalizer->finalize($payment['checkoutId']))->toBe($receipt);
    expect(DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $visit->id)->count())->toBe(1);
    expect(fn () => app(Modules\Cleaning\Services\CleaningV3OperationalApprovalService::class)->approve($booking->id))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    App\Models\CleaningDepositSetting::query()->updateOrCreate(['id' => App\Models\CleaningDepositSetting::query()->value('id') ?? 1], [
        'minimum_deposit_amount' => 0, 'restriction_threshold_percent' => 100,
        'allowance_warning_threshold_percent' => 10, 'trust_minimum_for_dispatch' => 50,
    ]);
    $workerUsers = [];
    $headers = ['X-Cleaning-V3-Capabilities' => 'visit-v3-r1'];
    for ($i = 0; $i < 2; $i++) {
        $workerUser = User::factory()->create(['is_active' => true]);
        $worker = App\Models\Worker::factory()->financiallyEligible()->create([
            'user_id' => $workerUser->id, 'trust_score' => 90, 'is_active' => true, 'is_suspended' => false,
        ]);
        if ($i === 1 && $preferredScenario !== 'ordinary') {
            $dispatch = app(Modules\Cleaning\Services\CleaningV3PreferredWorkerDispatchService::class);
            $path = '/api/v1/cleaning-bookings/'.$booking->id.'/sessions/'.$visit->id.'/dispatch';
            expect($dispatch->allows($visit->fresh(), $worker))->toBeFalse()
                ->and($dispatch->allows($visit->fresh(), $preferredWorkers['preferred']))->toBeTrue();
            Sanctum::actingAs($customer);
            $this->getJson($path)->assertOk()->assertJsonPath('data.preferredWorkerDecision.phase', 'waiting');
            $window = DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $visit->id)->first();
            $started = \Carbon\CarbonImmutable::parse($window->first_search_started_at, 'UTC');
            $end = \Carbon\CarbonImmutable::parse($window->deadline_at, 'UTC');
            $cutoff = $visit->startsAt()->utc()->subHour();
            $end = $end->lte($cutoff) ? $end : $cutoff;
            $seconds = $end->getTimestamp() - $started->getTimestamp();
            expect(\Carbon\CarbonImmutable::parse($window->preferred_deadline_at, 'UTC')->getTimestamp())
                ->toBe($started->getTimestamp() + intdiv($seconds, 3))
                ->and(\Carbon\CarbonImmutable::parse($window->preferred_decision_until, 'UTC')->getTimestamp())
                ->toBe($started->getTimestamp() + intdiv(2 * $seconds, 3));
            $this->travelTo(\Carbon\CarbonImmutable::parse($window->preferred_deadline_at, 'UTC')->subSecond());
            expect($dispatch->processDue())->toBe(0);
            $this->travelTo(\Carbon\CarbonImmutable::parse($window->preferred_deadline_at, 'UTC'));
            expect($dispatch->processDue())->toBe(1)
                ->and($dispatch->processDue())->toBe(0)
                ->and($dispatch->allows($visit->fresh(), $worker))->toBeFalse()
                ->and($dispatch->allows($visit->fresh(), $preferredWorkers['preferred']))->toBeFalse();
            $this->getJson($path)->assertOk()->assertJsonPath('data.preferredWorkerDecision.phase', 'decision');
            expect(DB::table('cleaning_v3_dispatch_notice_intents')->where('event_key', 'preferred_worker_decision')->count())->toBe(1);
            expect(app(Modules\Cleaning\Services\CleaningV3DispatchNoticeDeliveryService::class)->deliverPending()['delivered'])->toBe(1);
            Illuminate\Support\Facades\Notification::assertSentTo($customer, Modules\Cleaning\Notifications\CleaningV3VisitShortageNotification::class);
            if ($preferredScenario === 'replacement') {
                Sanctum::actingAs($workerUser);
                $this->postJson($path.'/preferred-workers', ['workerIds' => [$preferredWorkers['replacement']->id]])->assertNotFound();
                Sanctum::actingAs($customer);
                $this->postJson($path.'/preferred-workers', ['workerIds' => [$worker->id]])->assertUnprocessable();
                $this->postJson($path.'/preferred-workers', ['workerIds' => [$preferredWorkers['busy']->id]])->assertUnprocessable();
                $this->postJson($path.'/preferred-workers', ['workerIds' => [$preferredWorkers['replacement']->id]])
                    ->assertOk()->assertJsonPath('data.preferredWorkerDecision.phase', 'replacement');
                expect($dispatch->allows($visit->fresh(), $worker))->toBeFalse();
                $workerUser = $preferredWorkers['replacement']->user;
            } else {
                $this->travelTo(\Carbon\CarbonImmutable::parse($window->preferred_decision_until, 'UTC')->subSecond());
                expect($dispatch->processDue())->toBe(0);
                $this->travelTo(\Carbon\CarbonImmutable::parse($window->preferred_decision_until, 'UTC'));
                expect($dispatch->processDue())->toBe(1)
                    ->and($dispatch->allows($visit->fresh(), $worker))->toBeTrue();
                $this->getJson($path)->assertOk()->assertJsonPath('data.preferredWorkerDecision.phase', 'open');
                $this->postJson($path.'/preferred-workers', ['workerIds' => []])->assertUnprocessable();
            }
        }
        $workerUsers[] = $workerUser;
        Sanctum::actingAs($workerUser);
        (new App\Jobs\NotifyEligibleWorkersNewOrderJob($booking->id))->handle();
        Illuminate\Support\Facades\Notification::assertSentTo($workerUser, App\Notifications\Cleaning\NewOrderRequestNotification::class);
        $this->getJson('/api/v1/cleaning/v3/worker/visits', $headers)->assertOk()->assertJsonPath('data.0.bookingId', $booking->id);
        $this->postJson('/api/v1/cleaning-bookings/'.$booking->id.'/sessions/accept-selected', ['sessionIds' => [$visit->id]], $headers)
            ->assertOk()->assertJsonPath('data.acceptance.acceptedSessionIds.0', $visit->id);
    }
    expect($visit->fresh()->acceptedWorkerCount())->toBe(2);
    $this->getJson('/api/v1/cleaning/inventory/bookings/'.$booking->id, $headers)
        ->assertOk()->assertJsonPath('data.materialStatus', 'ready')
        ->assertJsonPath('data.materialCustodian', 'supervisor')
        ->assertJsonPath('data.materialKit', null)->assertJsonCount(0, 'data.materials')
        ->assertJsonMissingPath('data.materialsTotal');
    $this->postJson('/api/v1/cleaning-bookings/'.$booking->id.'/sessions/'.$visit->id.'/start-travel', [], $headers)
        ->assertUnprocessable()->assertJsonPath('message', 'V3_SUPERVISOR_REQUIRED');
    $report = app(CleaningOperationsReportingService::class);
    Sanctum::actingAs($admin);
    $prep = app(Modules\Cleaning\Services\CleaningV3MaterialPreparation::class);
    $preparedAt = $kit->fresh()->prepared_at;
    expect($prep->allocate($booking))->toBe('already_allocated');
    expect($product->fresh()->stock_quantity)->toEqual(8)
        ->and($booking->materials()->count())->toBe(1)
        ->and($booking->materials()->first()->total_price)->toEqual(200)
        ->and($kit->fresh()->status)->toBe('ready')
        ->and($kit->fresh()->prepared_at->equalTo($preparedAt))->toBeTrue()
        ->and($prep->projection($booking)['lines'][0]['allocated'])->toEqual(2)
        ->and($prep->projection($booking)['lines'][0]['missing'])->toEqual(0);
    expect(fn () => app(Modules\Cleaning\Services\CleaningOperationalExtrasService::class)->receiveMaterialKit($booking, $workerUsers[0]->worker))
        ->toThrow(ValidationException::class);
    $supervisor = User::factory()->create(['is_active' => true]);
    $supervisor->assignRole(Role::findOrCreate('Cleaning Supervisor', 'web'));
    app(Modules\Cleaning\Services\CleaningSupervisorAssignmentService::class)->assign($admin, $booking->id, $supervisor->id, null, true);
    expect(fn () => DB::transaction(fn () => $prep->assertReceived($booking, $visit)))
        ->toThrow(DomainException::class, 'V3_MATERIAL_KIT_NOT_RECEIVED');
    $guard = app(Modules\Cleaning\Services\CleaningV3EquipmentResumeGuard::class);
    expect(fn () => DB::transaction(fn () => $guard->assertReceived($visit)))
        ->toThrow(DomainException::class, 'V3_EQUIPMENT_NOT_RECEIVED');
    $reservation = Modules\Cleaning\Models\CleaningEquipmentReservation::query()->where('cleaning_booking_session_id', $visit->id)->sole();
    $inventory = '/api/v1/supervisor/bookings/'.$booking->id.'/inventory';
    $receive = '/api/v1/supervisor/bookings/'.$booking->id.'/supplies/receive';
    $body = ['visitId' => $visit->id, 'reservationIds' => [$reservation->id]];
    Sanctum::actingAs($supervisor);
    $this->getJson($inventory)->assertOk()->assertJsonPath('data.canReceiveSupplies', false);
    $this->postJson($receive, $body)->assertConflict();
    expect($kit->fresh()->status)->toBe('ready');
    Sanctum::actingAs($admin);
    $handover = app(Modules\Cleaning\Services\CleaningEquipmentHandoverService::class);
    $issued = $handover->handover($reservation, $admin, 'QA equipment custody');
    expect($issued->supervisor_user_id)->toEqual($supervisor->id);
    Sanctum::actingAs($workerUsers[0]);
    $this->postJson('/api/v1/cleaning/inventory/bookings/'.$booking->id.'/supplies/receive', $body)->assertNotFound();
    Sanctum::actingAs($supervisor);
    $this->getJson($inventory)->assertOk()->assertJsonPath('data.canReceiveSupplies', true);
    $this->postJson($receive, [...$body, 'reservationIds' => []])->assertConflict();
    expect($kit->fresh()->status)->toBe('ready')->and($issued->fresh()->status)->toBe('handed_over');
    $this->postJson($receive, $body)->assertOk()->assertJsonPath('data.materialStatus', 'received')
        ->assertJsonPath('data.equipment.0.status', 'acknowledged')->assertJsonPath('data.canReceiveSupplies', false);
    $this->postJson($receive, $body)->assertOk();
    DB::transaction(fn () => $prep->assertReceived($booking, $visit));
    DB::transaction(fn () => $guard->assertReceived($visit));
    expect($report->preparationReviewBookingsQuery(Modules\Cleaning\Models\CleaningBooking::query())->whereKey($booking->id)->exists())->toBeFalse()
        ->and($booking->fresh()->total_price)->toEqual($quote['snapshot']['totalWithAdditionalWorkerFees'])
        ->and($product->fresh()->stock_quantity)->toEqual(8);
})->with(['ordinary', 'replacement', 'timeout']);
test('Filament administrator can approve and publish a reviewed version', function (): void {
    [, $draft] = adminCashCatalogFixture();
    $hash = app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft);
    Livewire\Livewire::test(
        App\Filament\Resources\CleaningHomeTypes\RelationManagers\CatalogPricingEditor::class,
        ['ownerRecord' => $draft, 'pageClass' => App\Filament\Resources\CleaningHomeTypes\Pages\ListCleaningHomeTypes::class],
    )->callTableAction('publishCatalog', data: ['reviewedFingerprint' => $hash, 'approved' => true])
        ->assertHasNoErrors();
    expect($draft->fresh()->status)->toBe('published')
        ->and(CleaningV3AdminCatalogPublication::digest())->toBe($hash);
});

test('cash reconciliation requires linked signed price, closed work, distinct verifier and actual receipt before payout', function (int $workers, bool $replacement, bool $manualTeam = false): void {
    [$admin, $draft] = adminCashCatalogFixture();
    config()->set('cleaning_v3_catalog.cash_settlement_enabled', true);
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $reviewer = User::factory()->create();
    $reviewer->assignRole(Role::findOrCreate('admin', 'web'));
    $customer = User::factory()->create(['is_active' => true]);
    $this->actingAs($customer);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'commission_type' => 'percent', 'default_commission_rate' => 10, 'supervisor_hourly_rate' => 5000, 'supervisor_compensation_hourly_rate' => $replacement ? 20000 : 3000,
        'v3_supervisor_visit_compensation' => $manualTeam ? 15000 : null,
    ]);
    $form = [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key,
        'catalogRevision' => $version->published_digest, 'cleaningMode' => 'regular',
        'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision,
            'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDay()->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => $workers,
        ]]]],
    ];
    $preview = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)->assertOk();
    $form['expectedPricingFingerprint'] = $preview->json('data.commercialPricePreview.pricingFingerprint');
    $form['idempotencyKey'] = (string) Illuminate\Support\Str::uuid();
    $quote = $this->postJson('/api/v1/cleaning/v3/quotes', $form)->assertOk()->json('data');
    expect($quote['snapshot']['settlementBasis']['inclusiveCommission'])->toBeTrue();
    $total = (int) $quote['snapshot']['totalWithAdditionalWorkerFees'];
    $due = number_format($total, 2, '.', '');
    // The task-7 booking writer is deliberately out of scope. This fixture
    // links the genuine test-issued quote to an isolated completed test visit.
    $booking = Modules\Cleaning\Models\CleaningBooking::factory()->create([
        'customer_id' => $customer->id, 'booking_kind' => 'standard', 'number_of_workers' => $workers,
        'total_price' => $total,
    ]);
    $booking->forceFill(['contract_version' => 'v3', 'catalog_version_id' => $version->id])->save();
    DB::table('cleaning_booking_quotes')->where('id', $quote['quoteId'])->update(['cleaning_booking_id' => $booking->id]);
    $start = now('UTC')->subHours(2)->startOfSecond();
    $end = $start->copy()->addMinutes(90);
    $visit = $booking->sessions()->create([
        'sequence' => 1, 'session_type' => 'recurring_cleaning', 'calculation_mode' => 'task',
        'scheduled_date' => now()->toDateString(), 'scheduled_time' => '09:00', 'duration_hours' => 2,
        'required_workers' => $workers, 'supervision_mode' => $workers === 1 ? 'worker' : 'supervisor', 'coverage_status' => 'fully_covered',
        'status' => 'completed', 'work_started_at' => $start, 'work_finished_at' => $end,
        'customer_completed_at' => now(), 'is_pricing_final' => true, 'payment_status' => 'pending',
        'total_price' => $total,
    ]);
    $visit->forceFill(['appointment_key' => 'appointment', 'occurrence_key' => 'visit', 'price_revision' => 1, 'clock_revision' => 4])->save();
    for ($w = 0; $w < $workers; $w++) {
        $worker = App\Models\Worker::factory()->create();
        $visit->workerAssignments()->create([
            'worker_id' => $worker->id, 'status' => 'completed', 'accepted_at' => $start->copy()->subMinutes(10),
            'work_started_at' => $start, 'work_finished_at' => $end, 'currency' => 'SYP',
        ]);
    }
    if ($replacement) {
        $visit->workerAssignments()->orderBy('worker_id')->firstOrFail()->forceFill([
            'status' => 'withdrawn', 'work_finished_at' => null, 'released_at' => $start->copy()->addMinutes(30),
        ])->save();
        $visit->workerAssignments()->create([
            'worker_id' => App\Models\Worker::factory()->create()->id, 'status' => 'completed',
            'accepted_at' => $start->copy()->addMinutes(55), 'work_started_at' => $start->copy()->addMinutes(60),
            'work_finished_at' => $end, 'currency' => 'SYP',
        ]);
    }
    foreach ([[$start, $start->copy()->addMinutes(30)], [$start->copy()->addMinutes(60), $end]] as $i => [$a, $b]) {
        DB::table('cleaning_work_intervals')->insert([
            'cleaning_booking_session_id' => $visit->id, 'start_command_key' => 'qa-start-'.$i, 'end_command_key' => 'qa-end-'.$i,
            'opened_clock_revision' => 1 + $i * 2, 'closed_clock_revision' => 2 + $i * 2,
            'started_at' => $a, 'ended_at' => $b, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $service = app(Modules\Cleaning\Services\CleaningV3CashSettlementService::class);
    $this->actingAs($admin);
    $evidence = 'QA isolated physical receipt fixture';
    if ($workers === 2) {
        $supervisor = User::factory()->create();
        DB::table('cleaning_supervisor_assignments')->insert([
            'cleaning_booking_id' => $booking->id, 'supervisor_user_id' => $supervisor->id,
            'assigned_by_user_id' => $admin->id, 'assigned_at' => $start->copy()->subMinutes(10),
            'released_at' => $replacement ? $start->copy()->addMinutes(30) : null,
            'active_slot' => $replacement ? null : 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($replacement) {
            $other = User::factory()->create();
            DB::table('cleaning_supervisor_assignments')->insert([
                'cleaning_booking_id' => $booking->id, 'supervisor_user_id' => $other->id,
                'assigned_by_user_id' => $admin->id, 'assigned_at' => $start->copy()->addMinutes(60),
                'active_slot' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $proof = app(Modules\Cleaning\Services\CleaningV3SupervisorAttendanceProofService::class);
        expect(fn () => $service->review($booking->id, $visit->id))->toThrow(DomainException::class, 'V3_SUPERVISOR_ATTENDANCE_PROOF_REQUIRED');
        $proofEnd = $replacement ? $start->copy()->addMinutes(30) : $end;
        $seconds = $replacement ? 900 : 2700;
        $facts = $proof->record($booking->id, $visit->id, $supervisor->id,
            $start->copy()->addMinutes(15)->format('Y-m-d\TH:i:s\Z'), $proofEnd->format('Y-m-d\TH:i:s\Z'), 'QA-presence', $evidence);
        expect($facts['active_seconds'])->toBe($seconds);
        expect(fn () => $proof->verify($booking->id, $visit->id, 'QA-presence', $seconds))->toThrow(DomainException::class);
        $this->actingAs($reviewer);
        $proof->verify($booking->id, $visit->id, 'QA-presence', $seconds);
        $this->actingAs($admin);
        if ($replacement) {
            expect(fn () => $service->review($booking->id, $visit->id))->toThrow(DomainException::class, 'V3_SUPERVISOR_ATTENDANCE_PROOF_REQUIRED');
            $facts = $proof->record($booking->id, $visit->id, $other->id,
                $start->copy()->addMinutes(60)->format('Y-m-d\TH:i:s\Z'), $end->format('Y-m-d\TH:i:s\Z'), 'QA-presence-other', $evidence);
            expect($facts['active_seconds'])->toBe(1800);
            $this->actingAs($reviewer);
            $proof->verify($booking->id, $visit->id, 'QA-presence-other', 1800);
            $this->actingAs($admin);
        }
    }
    if (($quote['snapshot']['settlementBasis']['visits']['visit']['commissionAdded'] ?? false) && $replacement) {
        expect(fn () => $service->review($booking->id, $visit->id))->toThrow(DomainException::class, 'V3_SUPERVISOR_REPLACEMENT_NOT_ALLOWED');
        expect(DB::table('cleaning_v3_supervisor_cash_accounts')->count())->toBe(0);

        return;
    }
    $state = $service->review($booking->id, $visit->id);
    $reporting = app(CleaningOperationsReportingService::class);
    expect($reporting->verifiedCashForDay())->toBe([
        'treasuryCustomerCashSyp' => '0.00', 'supervisorCompanyReceiptsSyp' => '0.00',
    ]);
    if ($quote['snapshot']['settlementBasis']['visits']['visit']['commissionAdded'] ?? false) {
        $accounting = app(Modules\Cleaning\Services\CleaningV3SupervisorCashAccountingService::class);
        $supervisor->assignRole(Role::findOrCreate(Modules\Cleaning\Services\SupervisedTeamService::ROLE, 'web'));
        $supervisor->forceFill(['is_active' => true])->save();
        $visit->forceFill(['pricing_snapshot' => ['settlementBasis' => $quote['snapshot']['settlementBasis']['visits']['visit']]])->saveQuietly();
        expect($state['customerAmountSyp'])->toBe('387000.00')
            ->and($state['workerAmountSyp'])->toBe('202000.00')
            ->and($state['supervisorAmountSyp'])->toBe('15000.00')
            ->and($state['companyAmountSyp'])->toBe('170000.00')
            ->and($state['status'])->toBe('awaiting_report');
        expect(fn () => $service->record($booking->id, $visit->id, 'collection', 'treasury', $due, 'QA-no-treasury', $evidence))
            ->toThrow(DomainException::class, 'V3_SUPERVISOR_CASH_ACCOUNTING_REQUIRED');
        expect(fn () => $accounting->receive($booking->id, $visit->id, '170000.00', 'QA-early-receipt', $evidence))
            ->toThrow(DomainException::class);
        Sanctum::actingAs($supervisor, ['supervisor']);
        $this->getJson('/api/v1/supervisor/cash-accounting')->assertOk()
            ->assertJsonPath('data.unreportedVisits.0.visitId', $visit->id)
            ->assertJsonPath('data.unreportedVisits.0.bookingId', $booking->id)
            ->assertJsonPath('data.unreportedVisits.0.canReport', true);
        $url = '/api/v1/supervisor/bookings/'.$booking->id.'/visits/'.$visit->id.'/cash-accounting';
        $this->getJson($url)->assertOk()->assertJsonPath('data.bookingId', $booking->id)->assertJsonPath('data.companyAmountSyp', '170000.00')
            ->assertJsonCount(2, 'data.workerPayments')->assertJsonPath('data.workerPayments.0.amountSyp', '101000.00');
        $data = ['collectedAmountSyp' => $due, 'reference' => 'QA-supervisor-report', 'evidence' => $evidence, 'cashReceivedAndPayablesPaid' => true];
        config()->set('shamcash.cleaning_required', true);
        $this->getJson('/api/v1/supervisor/cash-accounting')->assertOk()
            ->assertJsonPath('data.cashCollectionRetired', true)
            ->assertJsonCount(0, 'data.unreportedVisits');
        $this->postJson($url, $data)->assertStatus(409)->assertJsonPath('code', 'CUSTOMER_CASH_COLLECTION_RETIRED');
        expect(fn () => $accounting->report($booking->id, $visit->id, $supervisor, $due, 'QA-retired', $evidence))
            ->toThrow(DomainException::class, 'CUSTOMER_CASH_COLLECTION_RETIRED');
        expect(DB::table('cleaning_v3_supervisor_cash_accounts')->count())->toBe(0);
        config()->set('shamcash.cleaning_required', false);
        $this->postJson($url, [...$data, 'collectedAmountSyp' => '1.00'])->assertStatus(409);
        $this->postJson($url, [...$data, 'cashReceivedAndPayablesPaid' => false])->assertStatus(422);
        $this->postJson($url, $data)->assertOk()->assertJsonPath('data.status', 'reported');
        $this->postJson($url, $data)->assertOk()->assertJsonPath('data.status', 'reported');
        $this->getJson('/api/v1/supervisor/cash-accounting')->assertOk()->assertJsonPath('data.companyOutstandingSyp', '170000.00')
            ->assertJsonPath('data.reports.0.bookingId', $booking->id)
            ->assertJsonPath('data.ownReportedEarningsSyp', '15000.00')->assertJsonPath('data.companyDeliveredSyp', '0.00');
        expect($visit->fresh()->payment_status)->toBe('pending');
        $intruder = User::factory()->create(['is_active' => true]);
        $intruder->assignRole(Role::findOrCreate(Modules\Cleaning\Services\SupervisedTeamService::ROLE, 'web'));
        Sanctum::actingAs($intruder, ['supervisor']);
        $this->getJson($url)->assertNotFound();
        $this->getJson('/api/v1/supervisor/cash-accounting')->assertOk()->assertJsonPath('data.companyOutstandingSyp', '0.00');
        Sanctum::actingAs($admin);
        $this->actingAs($admin);
        expect(fn () => $accounting->receive($booking->id, $visit->id, '1.00', 'QA-admin-receipt', $evidence))
            ->toThrow(DomainException::class, 'V3_SUPERVISOR_CASH_RECEIPT_MISMATCH');
        expect($accounting->adminSummary()[0]['companyOutstandingSyp'])->toBe('170000.00');
        expect($reporting->verifiedCashForDay()['supervisorCompanyReceiptsSyp'])->toBe('0.00');
        config()->set('shamcash.cleaning_required', true);
        expect($accounting->adminSummary()[0]['companyOutstandingSyp'])->toBe('170000.00');
        expect(fn () => $accounting->receive($booking->id, $visit->id, '170000.00', 'QA-retired-receipt', $evidence))
            ->toThrow(DomainException::class, 'CUSTOMER_CASH_COLLECTION_RETIRED');
        expect($visit->fresh()->payment_status)->toBe('pending');
        config()->set('shamcash.cleaning_required', false);
        $accounting->receive($booking->id, $visit->id, '170000.00', 'QA-admin-receipt', $evidence);
        expect($accounting->adminSummary()[0]['companyDeliveredSyp'])->toBe('170000.00');
        $accounting->receive($booking->id, $visit->id, '170000.00', 'QA-admin-receipt', $evidence);
        expect($visit->fresh()->payment_status)->toBe('settled')
            ->and(DB::table('cleaning_v3_supervisor_cash_accounts')->count())->toBe(1)
            ->and(DB::table('cleaning_v3_cash_movements')->count())->toBe(0);
        expect($reporting->verifiedCashForDay())->toBe([
            'treasuryCustomerCashSyp' => '0.00', 'supervisorCompanyReceiptsSyp' => '170000.00',
        ]);
        expect($service->customerSummary($booking->id, $customer->id)[0]['collectedAmountSyp'])->toBe($due);
        Sanctum::actingAs($supervisor, ['supervisor']);
        $this->getJson('/api/v1/supervisor/cash-accounting')->assertOk()->assertJsonPath('data.companyOutstandingSyp', '0.00')
            ->assertJsonPath('data.companyDeliveredSyp', '170000.00')->assertJsonPath('data.ownConfirmedEarningsSyp', '15000.00');

        return;
    }
    expect($state['activeSeconds'])->toBe(3600)->and($state['totalDueSyp'])->toBe($due)
        ->and($state['workerPayables'][0]['grossPayableSyp'])->toBe($replacement ? '51000.00' : ($workers === 1 ? '201000.00' : '101000.00'))
        ->and($state['supervisorPayableSyp'])->toBe($workers === 1 ? '0.00' : '3375.00')
        ->and($state['commissionReceivableSyp'])->toBe('20000.00')
        ->and($state['paymentStatus'])->toBe('pending');
    $beneficiary = array_key_first($state['expectedPayoutsCents']);
    $payable = Modules\Cleaning\Services\CleaningV3CashSettlementBasis::money($state['expectedPayoutsCents'][$beneficiary]);
    expect(fn () => $service->record($booking->id, $visit->id, 'payout', $beneficiary, $payable, 'QA-payout', $evidence))
        ->toThrow(DomainException::class, 'V3_CASH_MOVEMENT_NOT_ALLOWED');
    $service->record($booking->id, $visit->id, 'collection', 'treasury', $due, 'QA-receipt', $evidence);
    $service->record($booking->id, $visit->id, 'collection', 'treasury', $due, 'QA-receipt', $evidence);
    expect(DB::table('cleaning_v3_cash_movements')->count())->toBe(1);
    expect($reporting->verifiedCashForDay()['treasuryCustomerCashSyp'])->toBe('0.00');
    expect(fn () => $service->verify($booking->id, $visit->id, 'QA-receipt', $due))
        ->toThrow(DomainException::class, 'V3_CASH_INDEPENDENT_VERIFICATION_REQUIRED');
    $this->actingAs($reviewer);
    expect(fn () => $service->verify($booking->id, $visit->id, 'QA-receipt', '1.00'))
        ->toThrow(DomainException::class, 'V3_CASH_INDEPENDENT_VERIFICATION_REQUIRED');
    $service->verify($booking->id, $visit->id, 'QA-receipt', $due);
    expect($visit->fresh()->payment_status)->toBe('pending');
    if ($replacement) {
        $this->actingAs($admin);
        expect($state['remainingFundingGapSyp'])->toBe('0.00');
        expect(fn () => $service->record($booking->id, $visit->id, 'funding_topup', 'treasury', '6000.00', 'QA-topup', $evidence))
            ->toThrow(DomainException::class, 'V3_CASH_MOVEMENT_NOT_ALLOWED');
    }
    foreach ($state['expectedPayoutsCents'] as $beneficiary => $cents) {
        $payable = Modules\Cleaning\Services\CleaningV3CashSettlementBasis::money($cents);
        $reference = 'QA-payout-'.$beneficiary;
        $this->actingAs($admin);
        $service->record($booking->id, $visit->id, 'payout', $beneficiary, $payable, $reference, $evidence);
        $this->actingAs($reviewer);
        $settled = $service->verify($booking->id, $visit->id, $reference, $payable);
        $service->verify($booking->id, $visit->id, $reference, $payable);
    }
    expect($settled['paymentStatus'])->toBe('settled')->and($settled['allPayablesPosted'])->toBeTrue();
    expect($reporting->verifiedCashForDay())->toBe([
        'treasuryCustomerCashSyp' => $due, 'supervisorCompanyReceiptsSyp' => '0.00',
    ]);
    $summary = $service->customerSummary($booking->id, $customer->id)[0];
    expect($summary['status'])->toBe('settled')->and($summary['finalAmountSyp'])->toBe($due)
        ->and($summary['collectedAmountSyp'])->toBe($due)->and($summary['refundedAmountSyp'])->toBe('0.00')
        ->and(array_keys($summary))->not->toContain('workerPayables', 'movements', 'collectionReference');
    expect(DB::table('cleaning_v3_cash_movements')->count())->toBe($replacement ? 6 : ($workers === 1 ? 2 : 4))
        ->and(DB::table('cleaning_visit_funding_reservations')->count())->toBe(0);
    if ($workers === 2) {
        $this->actingAs($admin);
        $fee = $state['additionalWorkerFeeSyp'];
        $service->record($booking->id, $visit->id, 'fee_refund', 'customer', $fee, 'QA-fee-refund', $evidence);
        $this->actingAs($reviewer);
        $refund = $service->verify($booking->id, $visit->id, 'QA-fee-refund', $fee);
        expect($refund['refundedFeeCents'])->toBe(Modules\Cleaning\Services\CleaningV3CashSettlementBasis::cents($fee));
        expect(fn () => $service->record($booking->id, $visit->id, 'fee_refund', 'customer', '1.00', 'QA-extra-refund', $evidence))
            ->toThrow(DomainException::class, 'V3_CASH_MOVEMENT_NOT_ALLOWED');
    }
    $this->actingAs($customer);
    expect(fn () => $service->review($booking->id, $visit->id))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
})->with([[1, false], [2, false], [2, true], [2, false, true], [2, true, true]]);

test('published catalog refuses deactivated sources and readiness reports valid publication separately', function (): void {
    [, $draft, $item] = adminCashCatalogFixture();
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $report = app(Modules\Cleaning\Services\CleaningV3ReleaseReadinessAuditService::class)->audit();
    expect($report['blockerCodes'])->not->toContain('admin_catalog_publication')
        ->and($report['blockerCodes'])->toContain('approved_catalog_coverage_and_funding')
        ->and($report['readyForCommercialLaunch'])->toBeFalse();
    CleaningHomeType::query()->whereKey($item->source_id)->update(['is_active' => false]);
    $this->getJson('/api/v1/cleaning/catalog/v3')->assertStatus(503);
    expect($version->fresh()->status)->toBe('published');
});

test('confirmed cash booking persists one unpaid held order and exact visits, with safe retry', function (bool $withCoupon, bool $dual = false): void {
    [, $draft] = adminCashCatalogFixture();
    if ($dual) {
        config()->set([
            'shamcash.cleaning_required' => true,
            'cleaning_v3_catalog.dual_payment_enabled' => true,
            'cleaning_v3_catalog.cash_settlement_enabled' => true,
        ]);
    }
    $asset = Modules\Cleaning\Models\CleaningSpecialServiceEquipment::query()->create([
        'name' => 'QA equipment', 'asset_code' => 'QA-BOOKING-TOOL', 'status' => 'available',
        'buffer_before_minutes' => 15, 'buffer_after_minutes' => 15, 'is_active' => true,
    ]);
    adminCashEquipmentService($draft);
    $draft->items()->create([
        'item_key' => 'qa.tool', 'source_type' => 'equipment', 'source_id' => $asset->id,
        'label_ar' => 'معدات', 'measurement_mode' => 'piece', 'required' => false, 'is_enabled' => true,
        'input_rules' => ['equipmentUnitPriceSyp' => '7500.50', 'equipmentServiceKeys' => ['qa.room']],
    ]);
    config()->set('cleaning_v3_catalog.new_booking_admission_enabled', true);
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
    ]);
    $form = [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key,
        'catalogRevision' => $version->published_digest, 'cleaningMode' => 'regular',
        'propertyKey' => 'qa.property', 'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true,
        'customerNotes' => 'يرجى تنظيف النافذة أولاً',
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision,
            'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDay()->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => 1,
        ]]]],
    ];
    $coupon = null;
    if ($withCoupon) {
        $coupon = App\Models\PlatformCoupon::query()->create([
            'code' => 'V3HELD', 'title_ar' => 'QA coupon', 'description_ar' => 'QA coupon test', 'section' => 'cleaning',
            'discount_type' => 'fixed', 'discount_value' => 20000,
            'audience_type' => 'all_users', 'is_active' => true, 'total_usage_limit' => 1,
            'per_user_usage_limit' => 1, 'funding_type' => 'platform',
            'cap_platform_funding_to_revenue' => true,
        ]);
        $form['couponCode'] = $coupon->code;
    }
    $previewUrl = '/api/v1/cleaning/v3/visit-plan/preview';
    $this->postJson($previewUrl, [...$form, 'customerNotes' => str_repeat('x', 2001)])->assertUnprocessable();
    $this->postJson($previewUrl, [...$form, 'customerNotes' => ['invalid']])->assertUnprocessable();
    $withoutNotes = $this->postJson($previewUrl, [...$form, 'customerNotes' => ''])->assertOk();
    $preview = $this->postJson($previewUrl, $form)->assertOk();
    expect($preview->json('data.draftFingerprint'))->not->toBe($withoutNotes->json('data.draftFingerprint'));
    $form['expectedPricingFingerprint'] = $preview->json('data.commercialPricePreview.pricingFingerprint');
    $quote = $this->postJson('/api/v1/cleaning/v3/quotes', [...$form,
        ...($dual ? ['paymentMethod' => 'cash_on_delivery'] : []),
        'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertOk()->json('data');
    $confirmation = [
        'quoteId' => $quote['quoteId'], 'idempotencyKey' => $quote['idempotencyKey'],
        'requestHash' => $quote['requestHash'], 'quoteSignature' => $quote['signature'],
        'acceptedTotalSyp' => $quote['snapshot']['totalWithAdditionalWorkerFees'], 'pricingRevision' => 1,
        'pricingFingerprint' => $quote['snapshot']['commercialReview']['pricingFingerprint'],
        'draftFingerprint' => $quote['snapshot']['commercialReview']['draftFingerprint'],
    ];
    $payload = ['confirmation' => $confirmation, 'draft' => $form, 'termsAccepted' => true];
    $url = '/api/v1/cleaning/v3/bookings';
    $this->postJson($url, [...$payload, 'confirmation' => [...$confirmation, 'acceptedTotalSyp' => '1.00']])->assertStatus(409);
    expect(DB::table('cleaning_bookings')->count())->toBe(0);
    $this->postJson($url, [...$payload, 'draft' => [...$form, 'customerNotes' => 'changed']])->assertStatus(409);
    expect(DB::table('cleaning_bookings')->count())->toBe(0);
    $created = $this->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.admissionStatus', 'pending_operational_review')
        ->assertJsonPath('data.paymentStatus', 'unpaid')->assertJsonPath('data.canDispatch', false)
        ->assertJsonPath('data.visits.0.occurrenceKey', 'visit')->json('data');
    $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($created['bookingId']);
    expect($booking->property_details['notes'])->toBe($form['customerNotes'])
        ->and($booking->property_details['v3_payment_method'])->toBe('cash_on_delivery');
    if ($dual) {
        expect(App\Services\Payments\OperationalCustomerPayment::legacyCashRetired($booking))->toBeFalse();
        $collection = App\Services\Payments\OperationalCustomerPayment::cleaning($booking);
        expect($collection['method'])->toBe('cash_on_delivery')
            ->and($collection['status'])->toBe('due_on_delivery')
            ->and($collection['requiresCustomerCollection'])->toBeTrue();
    }
    expect($booking->contract_version)->toBe('v3')
        ->and($booking->sessions()->count())->toBe(1)
        ->and($booking->sessions()->first()->total_price)->toEqual($withCoupon ? 188500.50 : 208500.50)
        ->and($booking->sessions()->first()->payment_status)->toBe('pending')
        ->and(DB::table('cleaning_booking_quotes')->where('id', $quote['quoteId'])->value('cleaning_booking_id'))->toEqual($booking->id)
        ->and(app(Modules\Cleaning\Services\CleaningGeographicDispatchService::class)->hasOpenWorkerSlots($booking))->toBeFalse();
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.bookingId', $booking->id);
    $this->postJson($url, [...$payload, 'draft' => [...$form, 'customerNotes' => 'changed']])->assertStatus(409);
    expect($booking->fresh()->property_details['notes'])->toBe($form['customerNotes']);
    expect(DB::table('cleaning_bookings')->count())->toBe(1)
        ->and(DB::table('cleaning_v3_visit_dispatches')->count())->toBe(0)
        ->and(DB::table('cleaning_v3_cash_movements')->count())->toBe(0);

    if ($withCoupon) {
        expect((int) $coupon->fresh()->used_count)->toBe(1)
            ->and(App\Models\PlatformCouponRedemption::query()->count())->toBe(1)
            ->and(App\Models\PlatformCouponRedemption::query()->first()->platform_funded_amount)->toBe('20000.00')
            ->and($booking->fresh()->total_price)->toEqual(188500.50);
        $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)->assertStatus(422);
    }
    $this->getJson('/api/v1/cleaning-bookings/'.$booking->id.'/schedule')->assertOk()
        ->assertJsonPath('data.v3AdmissionStatus', 'pending_operational_review')
        ->assertJsonPath('data.v3CashSettlements.0.status', 'awaiting_completion')
        ->assertJsonPath('data.v3CashSettlements.0.finalAmountSyp', null);

    $reservation = Modules\Cleaning\Models\CleaningEquipmentReservation::query()->where('cleaning_booking_id', $booking->id)->firstOrFail();
    expect($reservation->status)->toBe('reserved')->and((int) $reservation->cleaning_booking_session_id)->toBe($booking->sessions()->first()->id);
    $this->postJson('/api/v1/user/cleaning/orders/'.$booking->id.'/cancel', ['reason' => 'QA cancellation'])->assertOk();
    expect($booking->fresh()->status->value)->toBe('cancelled')
        ->and($reservation->fresh()->status)->toBe('released')
        ->and($booking->sessions()->first()->status->value)->toBe('cancelled');
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.admissionStatus', 'cancelled');

    if ($withCoupon) {
        expect((int) $coupon->fresh()->used_count)->toBe(0)
            ->and(App\Models\PlatformCouponRedemption::query()->whereNotNull('reversed_at')->count())->toBe(1);
    }
    $this->getJson('/api/v1/cleaning-bookings/'.$booking->id.'/schedule')->assertOk()
        ->assertJsonPath('data.v3CashSettlements.0.status', 'cancelled_unpaid')
        ->assertJsonPath('data.v3CashSettlements.0.finalAmountSyp', '0.00');
})->with([[false, false], [true, false], [false, true], [true, true]]);

function cleaningPaymentSandboxFixture(): string
{
    Illuminate\Support\Facades\Queue::fake();
    Illuminate\Support\Facades\Notification::fake();
    $key = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';
    config()->set([
        'shamcash.cleaning_required' => true,
        'shamcash.checkout_enabled' => true,
        'shamcash.sandbox_enabled' => true,
        'shamcash.sandbox.base_url' => 'https://sandbox.example.test',
        'shamcash.sandbox.api_host' => 'sandbox.example.test',
        'shamcash.sandbox.payment_host' => 'checkout.example.test',
        'shamcash.sandbox.agent_key' => 'test-agent',
        'shamcash.sandbox.encryption_key' => $key,
        'shamcash.sandbox.callback_url' => 'https://dllni.example.test/api/webhooks/shamcash',
        'shamcash.sandbox.redirect_url' => 'https://dllni.example.test/payments/shamcash/return',
        'telescope.enabled' => false,
        'cleaning_v3_catalog.cash_quote_enabled' => false,
        'cleaning_v3_catalog.new_booking_admission_enabled' => true,
        'cleaning_v3_catalog.independent_daily_bookings_enabled' => true,
        'cleaning_v3_catalog.operational_approval_enabled' => true,
    ]);
    Illuminate\Support\Facades\Http::preventStrayRequests();
    Illuminate\Support\Facades\Http::fake(['https://sandbox.example.test/*' => function ($request) use ($key) {
        $body = app(App\Services\Payments\ShamCashJweService::class)->decrypt($request['encData'], $key, now()->timestamp);

        return Illuminate\Support\Facades\Http::response(['result' => 2500, 'succeeded' => true, 'data' => [
            'billNo' => $body['billNo'], 'statusId' => 1, 'tranId' => null,
            'amount' => number_format((float) $body['amount'], 2, '.', ''), 'currencyId' => $body['currencyId'],
            'refunds' => [], 'paymentUrl' => 'https://checkout.example.test/pay',
        ]]);
    }]);

    return $key;
}

function cleaningPaymentVerifiedEvent(array $payment, string $key, int $status, ?int $tranId, bool $inline = true): void
{
    $attempt = DB::table('customer_payment_attempts')->where('checkout_id', $payment['checkoutId'])->first();
    $token = app(App\Services\Payments\ShamCashJweService::class)->encrypt([
        'billNo' => $attempt->bill_no, 'statusId' => $status, 'tranId' => $tranId,
    ], $key, now()->timestamp);
    if ($inline) {
        test()->postJson('/api/webhooks/shamcash', ['encData' => $token])->assertOk();
    } else {
        $event = App\Services\Payments\ShamCashProviderEvent::decode(app(App\Services\Payments\ShamCashJweService::class), $token, $key, now()->timestamp);
        $service = app(App\Services\Payments\CustomerPaymentService::class);
        $service->processEvent($service->acceptEvent($event, App\Services\Payments\ShamCashAccount::sandbox()));
    }
}

test('Sham Cash cleaning verifies a real recurring quote before creating independent daily bookings', function (bool $expire, bool $unfulfilled = false): void {
    [, $draft] = adminCashCatalogFixture();
    $key = cleaningPaymentSandboxFixture();
    config()->set(['cleaning_v3_catalog.operational_approval_enabled' => false, 'cleaning_worker_update.enabled' => false]);
    $asset = Modules\Cleaning\Models\CleaningSpecialServiceEquipment::query()->create([
        'name' => 'QA payment equipment', 'asset_code' => 'QA-PAYMENT-TOOL', 'status' => 'available',
        'buffer_before_minutes' => 15, 'buffer_after_minutes' => 15, 'is_active' => true,
    ]);
    adminCashEquipmentService($draft);
    $draft->items()->create([
        'item_key' => 'qa.tool', 'source_type' => 'equipment', 'source_id' => $asset->id,
        'label_ar' => 'Equipment', 'measurement_mode' => 'piece', 'required' => false, 'is_enabled' => true,
        'input_rules' => ['equipmentUnitPriceSyp' => '7500.50', 'equipmentServiceKeys' => ['qa.room']],
    ]);
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
    ]);
    $coupon = App\Models\PlatformCoupon::query()->create([
        'code' => 'V3PAID', 'title_ar' => 'QA coupon', 'description_ar' => 'QA coupon test', 'section' => 'cleaning',
        'discount_type' => App\Models\PlatformCoupon::DISCOUNT_PERCENTAGE, 'discount_value' => 100,
        'audience_type' => 'all_users', 'is_active' => true,
        'total_usage_limit' => 1, 'per_user_usage_limit' => 1, 'funding_type' => 'platform',
        'cap_platform_funding_to_revenue' => true,
    ]);
    $identity = ['catalogVersionKey' => $version->version_key, 'catalogRevision' => $version->published_digest];
    $start = now('Asia/Damascus')->addDays(2);
    $rule = [...$identity, 'seriesKey' => 'paid-series', 'startDate' => $start->toDateString(), 'startTime' => '09:00',
        'weekdays' => [(int) $start->dayOfWeekIso], 'intervalWeeks' => 1, 'occurrenceCount' => 2,
        'durationMinutes' => 120, 'requiredWorkers' => 1, 'exceptions' => []];
    $recurrence = app(Modules\Cleaning\Services\CleaningV3WeeklyRecurrencePreviewService::class)->preview($rule);
    $form = [...$identity, 'contractVersion' => 3, 'cleaningMode' => 'regular',
        'propertyKey' => 'qa.property', 'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true, 'customerNotes' => 'Paid booking',
        'couponCode' => $coupon->code,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision, 'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'recurrenceRule' => $rule, 'appointments' => array_map(fn ($a) => ['appointmentKey' => $a['appointmentKey'],
            'visits' => array_map(fn ($v) => array_intersect_key($v, array_flip(['occurrenceKey', 'scheduledDate', 'scheduledTime', 'durationMinutes', 'requiredWorkers'])), $a['visits'])], $recurrence['appointments'])];
    $preview = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)->assertOk();
    $form['expectedPricingFingerprint'] = $preview->json('data.commercialPricePreview.pricingFingerprint');
    $quoteInput = [...$form, 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()];
    $this->postJson('/api/v1/cleaning/v3/quotes', $quoteInput)->assertUnprocessable();
    $quote = $this->postJson('/api/v1/cleaning/v3/quotes', [...$quoteInput, 'termsAccepted' => true])
        ->assertOk()->assertJsonPath('data.paymentMethod', 'sham_cash')->assertJsonPath('data.canSubmitPendingBooking', false)
        ->json('data');
    // JSON objects are unordered; emulate the MySQL binary JSON key order
    // even when this test runs on SQLite.
    $reorder = function (array $value) use (&$reorder): array {
        if (! array_is_list($value)) {
            uksort($value, static fn ($a, $b) => [mb_strlen((string) $a), (string) $a] <=> [mb_strlen((string) $b), (string) $b]);
        }
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = $reorder($child);
            }
        }

        return $value;
    };
    $stored = DB::table('cleaning_booking_quotes')->where('id', $quote['quoteId'])->first();
    DB::table('cleaning_booking_quotes')->where('id', $quote['quoteId'])->update([
        'v3_confirmed_draft' => json_encode($reorder(json_decode($stored->v3_confirmed_draft, true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR),
        'snapshot' => json_encode($reorder(json_decode($stored->snapshot, true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR),
    ]);
    $this->postJson('/api/v1/cleaning/v3/bookings', [])->assertStatus(409)->assertJsonPath('code', 'PAYMENT_REQUIRED');
    $input = ['section' => 'cleaning', 'quoteId' => $quote['quoteId'], 'idempotencyKey' => 'cleaning-payment-integration-01'];
    $other = User::factory()->create();
    Sanctum::actingAs($other);
    $this->postJson('/api/v1/user/payments', $input)->assertNotFound();
    Sanctum::actingAs($customer);
    $this->postJson('/api/v1/user/payments', [...$input, 'amount' => '0.00'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    expect(DB::table('customer_payment_checkouts')->count())->toBe(0);
    Illuminate\Support\Facades\Http::assertNothingSent();
    $response = $this->postJson('/api/v1/user/payments', $input);
    expect($response->status())->toBe(202, (string) ($response->json('code') ?? $response->json('message')));
    $payment = $response->json('data');
    expect($payment['amount'])->toBe($quote['snapshot']['totalWithAdditionalWorkerFees'])
        ->and(bccomp($payment['amount'], '0.00', 2))->toBe(1);
    $this->postJson('/api/v1/user/payments', $input)->assertStatus(202)->assertJsonPath('data.checkoutId', $payment['checkoutId']);
    expect(DB::table('cleaning_bookings')->count())->toBe(0)
        ->and(DB::table('cleaning_booking_sessions')->count())->toBe(0)
        ->and(DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote['quoteId'])->count())->toBe(2)
        ->and((int) $coupon->fresh()->used_count)->toBe(0)
        ->and(App\Services\Coupons\CommercePaymentCouponHolds::count('platform', $coupon->id))->toBe(1);
    expect(app(App\Services\Payments\PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']))->toBeNull();
    foreach ([
        fn () => DB::table('cleaning_booking_quotes')->where('id', $quote['quoteId'])->update(['request_hash' => str_repeat('0', 64)]),
        fn () => DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote['quoteId'])->delete(),
        fn () => DB::table('cleaning_special_service_equipment')->where('id', $asset->id)->delete(),
    ] as $mutation) {
        expect(fn () => DB::transaction($mutation))->toThrow(Illuminate\Database\QueryException::class);
    }
    cleaningPaymentVerifiedEvent($payment, $key, $expire ? 3 : 4, $expire ? null : 440044, inline: ! $unfulfilled);
    if ($expire) {
        expect(DB::table('cleaning_bookings')->count())->toBe(0)
            ->and(DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote['quoteId'])->count())->toBe(0)
            ->and(App\Services\Coupons\CommercePaymentCouponHolds::count('platform', $coupon->id))->toBe(0)
            ->and(DB::table('cleaning_booking_quotes')->where('id', $quote['quoteId'])->value('payment_hold_checkout_id'))->toBeNull();

        return;
    }
    $finalizer = app(App\Services\Payments\PaidCheckoutFinalizer::class);
    if ($unfulfilled) {
        // Model an exhausted job retry after verified collection, not a fabricated provider payment.
        DB::table('customer_payment_checkouts')->where('id', $payment['checkoutId'])->update([
            'state' => 'requires_reconciliation', 'exception_code' => 'FINALIZATION_RETRY_EXHAUSTED', 'finalization_attempts' => 8,
        ]);
        expect($finalizer->compensateUnfulfilled($payment['checkoutId']))->toBeTrue()
            ->and($finalizer->compensateUnfulfilled($payment['checkoutId']))->toBeFalse()
            ->and(DB::table('cleaning_bookings')->count())->toBe(0)
            ->and(DB::table('cleaning_equipment_reservations')->where('payment_quote_id', $quote['quoteId'])->count())->toBe(0)
            ->and(App\Services\Coupons\CommercePaymentCouponHolds::count('platform', $coupon->id))->toBe(0)
            ->and((float) DB::table('customer_payment_refunds')->sum('amount'))->toEqual((float) $payment['amount'])
            ->and(DB::table('customer_payment_checkouts')->where('id', $payment['checkoutId'])->value('state'))->toBe('unfulfilled_refund_pending');
        Illuminate\Support\Facades\Http::assertSentCount(1);

        return;
    }
    $receipt = $finalizer->finalize($payment['checkoutId']);
    expect($receipt['bookings'])->toHaveCount(2)
        ->and($receipt['paymentStatus'])->toBe('paid')
        ->and($finalizer->finalize($payment['checkoutId']))->toBe($receipt)
        ->and(DB::table('cleaning_bookings')->count())->toBe(2)
        ->and(DB::table('cleaning_booking_sessions')->count())->toBe(2)
        ->and(DB::table('customer_payment_allocations')->count())->toBe(2)
        ->and((float) DB::table('customer_payment_allocations')->sum('amount'))->toEqual((float) $payment['amount'])
        ->and(DB::table('cleaning_v3_cash_movements')->count())->toBe(0)
        ->and(DB::table('cleaning_visit_funding_reservations')->count())->toBe(0)
        ->and((int) $coupon->fresh()->used_count)->toBe(1);
    foreach ($receipt['bookings'] as $entry) {
        $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($entry['bookingId']);
        expect($booking->sessions()->count())->toBe(1)
            ->and($booking->payment_checkout_id)->toBe($payment['checkoutId'])
            ->and($booking->sessions()->sole()->payment_status)->toBe('pending');
        expect(\App\Services\Payments\OperationalCustomerPayment::cleaning($booking))
            ->toMatchArray(['method' => 'sham_cash', 'status' => 'paid', 'requiresCustomerCollection' => false]);
        $worker = \App\Models\Worker::factory()->create();
        $deposit = app(\Modules\Cleaning\Services\DepositService::class);
        $before = DB::table('cleaning_deposit_transactions')->count();
        expect($deposit->recordAdminFeeDebit($worker, $booking, 100))->toBeNull()
            ->and($deposit->recordSessionAdminFeeDebit($worker, $booking, $booking->sessions()->sole(), 100))->toBeNull()
            ->and(DB::table('cleaning_deposit_transactions')->count())->toBe($before);
        expect(fn () => \App\Services\Payments\OperationalCustomerPayment::assertLegacyCleaningMutationAllowed($booking))
            ->toThrow(\Illuminate\Validation\ValidationException::class);
        expect($entry['admissionStatus'])->toBe('approved')
            ->and(app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionPolicy::class)->approved($booking))->toBeTrue()
            ->and(DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $booking->sessions()->sole()->id)->count())->toBe(1);
        DB::transaction(fn () => app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionService::class)
            ->assertVisitPayable($booking, $booking->sessions()->sole()));
        expect(fn () => Modules\Cleaning\Services\CleaningCustomerPayment::assertNotCash($booking))->toThrow(DomainException::class);
        foreach ([
            fn () => DB::table('cleaning_bookings')->where('id', $booking->id)->update(['total_price' => 1]),
            fn () => DB::table('cleaning_booking_sessions')->where('cleaning_booking_id', $booking->id)->update(['price_revision' => 99]),
            fn () => DB::table('cleaning_booking_sessions')->where('cleaning_booking_id', $booking->id)->delete(),
            fn () => DB::table('cleaning_bookings')->where('id', $booking->id)->delete(),
        ] as $mutation) {
            expect(fn () => DB::transaction($mutation))->toThrow(Illuminate\Database\QueryException::class);
        }
    }
    $first = $receipt['bookings'][0];
    $this->postJson('/api/v1/user/cleaning/orders/'.$first['bookingId'].'/cancel', ['reason' => 'QA cancellation'])->assertOk();
    expect(\App\Services\Payments\OperationalCustomerPayment::cleaning(
        Modules\Cleaning\Models\CleaningBooking::findOrFail($first['bookingId'])
    )['status'])->toBe('refund_pending');
    expect(DB::table('customer_payment_refunds')->count())->toBe(1)
        ->and((float) DB::table('customer_payment_refunds')->sum('amount'))->toEqual((float) $first['amount'])
        ->and(Modules\Cleaning\Models\CleaningBooking::findOrFail($receipt['bookings'][1]['bookingId'])->status->value)->toBe('pending');
    Illuminate\Support\Facades\Http::assertSentCount(1);
})->with([[false, false], [true, false], [false, true]]);

test('Sham Cash automatically admitted bookings reject pending revisions', function (): void {
    [, $draft] = adminCashCatalogFixture();
    $key = cleaningPaymentSandboxFixture();
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
    ]);
    $form = [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key, 'catalogRevision' => $version->published_digest,
        'cleaningMode' => 'regular', 'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision, 'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDay()->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => 1,
        ]]]],
    ];
    $issue = function (array $draft, array $amendment = []): array {
        $draft['expectedPricingFingerprint'] = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $draft)
            ->assertOk()->json('data.commercialPricePreview.pricingFingerprint');

        return $this->postJson('/api/v1/cleaning/v3/quotes', [...$draft, ...$amendment, 'termsAccepted' => true,
            'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertOk()->json('data');
    };
    $start = function (array $quote): array {
        return $this->postJson('/api/v1/user/payments', ['section' => 'cleaning', 'quoteId' => $quote['quoteId'],
            'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertStatus(202)->json('data');
    };
    $initial = $issue($form);
    $payment = $start($initial);
    cleaningPaymentVerifiedEvent($payment, $key, 4, 441001);
    $finalizer = app(App\Services\Payments\PaidCheckoutFinalizer::class);
    $receipt = $finalizer->finalize($payment['checkoutId']);
    $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($receipt['bookingId']);
    $visit = $booking->sessions()->sole();
    expect($booking->fresh()->property_details['v3_admission_hold'])->toBeFalse();
    $form['answers']['qa.room'] = 3;
    $form['expectedPricingFingerprint'] = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)
        ->assertOk()->json('data.commercialPricePreview.pricingFingerprint');
    $this->postJson('/api/v1/cleaning/v3/quotes', [...$form, 'revisionBookingId' => $booking->id,
        'expectedPriceRevision' => 1, 'termsAccepted' => true, 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])
        ->assertConflict()->assertJsonPath('code', 'V3_PENDING_REVISION_UNAVAILABLE');
    expect((int) $visit->fresh()->price_revision)->toBe(1)
        ->and(DB::table('cleaning_bookings')->count())->toBe(1)
        ->and(DB::table('customer_payment_refunds')->count())->toBe(0);
});

test('paid event extension or prepaid hourly worker collects the frozen hourly delta and applies it automatically', function (bool $expire, bool $hourly = false): void {
    [$admin, $propertyDraft] = adminCashCatalogFixture();
    $key = cleaningPaymentSandboxFixture();
    $event = $hourly ? Modules\Cleaning\Models\CleaningBillingPolicy::query()->create([
        'name' => 'QA full booked time', 'billing_mode' => 'full_booked_time',
        'rules' => ['charge_full_booked_hours' => true], 'is_active' => true, 'is_default' => false,
    ]) : Modules\Cleaning\Models\CleaningEventType::query()->create([
        'name' => 'QA paid event', 'slug' => 'qa-paid-event', 'is_active' => true,
    ]);
    $draft = $hourly ? $propertyDraft : CleaningV3CatalogVersion::query()->create(['title' => 'Paid event catalog']);
    $item = $draft->items()->create([
        'item_key' => $hourly ? 'hourly.worker' : 'event.qa', 'source_type' => $hourly ? 'hourly_worker' : 'event_type', 'source_id' => $event->id,
        'label_ar' => $hourly ? 'QA prepaid hourly' : 'QA event', 'measurement_mode' => 'hour', 'is_enabled' => true, 'required' => false,
        ...($hourly ? ['input_rules' => ['min' => 1, 'max' => 160, 'step' => 0.5]] : []),
    ]);
    $item->tariffRules()->create([
        'rule_key' => 'regular', 'cleaning_mode' => 'regular', 'scope_key' => 'whole',
        'quantity_min' => '1', 'quantity_max' => '471', 'unit_price' => '20000.00',
        'unit_effort_minutes' => '60.00', 'is_enabled' => true,
    ]);
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'extension_rate_per_30_minutes' => 10000,
    ]);
    $identity = ['catalogVersionKey' => $version->version_key, 'catalogRevision' => $version->published_digest];
    $rule = [...$identity, 'appointmentKey' => 'paid-event', 'eventItemKey' => $hourly ? 'hourly.worker' : 'event.qa',
        'startDate' => now('Asia/Damascus')->addDay()->format('Y-m-d'), 'startTime' => '08:00',
        'durationMinutes' => 120, 'requiredWorkers' => 1];
    $schedule = $this->postJson('/api/v1/cleaning/v3/event-schedule/preview', $rule)->assertOk()->json('data');
    if ($hourly) {
        expect($schedule['event']['serviceType'])->toBe('hourly_worker')
            ->and($schedule['appointments'][0]['visits'])->toHaveCount(1);
        $this->postJson('/api/v1/cleaning/v3/event-schedule/preview', [...$rule, 'durationMinutes' => 510])->assertUnprocessable();
        $this->postJson('/api/v1/cleaning/v3/event-schedule/preview', [...$rule, 'propertyKey' => 'qa.room'])->assertUnprocessable();
    }
    $form = [...$identity, 'contractVersion' => 3, 'answers' => [], 'eventRule' => $rule,
        'pricingPreviewRequested' => true, 'preferences' => ['addressId' => $address->id,
            'addressRevision' => $revision, 'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => array_map(fn ($a) => ['appointmentKey' => $a['appointmentKey'],
            'visits' => array_map(fn ($v) => array_intersect_key($v, array_flip(['occurrenceKey', 'scheduledDate', 'scheduledTime', 'durationMinutes', 'requiredWorkers'])), $a['visits'])], $schedule['appointments'])];
    $form['expectedPricingFingerprint'] = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)
        ->assertOk()->json('data.commercialPricePreview.pricingFingerprint');
    if ($hourly) {
        $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', [...$form, 'answers' => ['qa.room' => 1]])->assertUnprocessable();
        config(['shamcash.cleaning_required' => false, 'cleaning_v3_catalog.cash_quote_enabled' => true]);
        $this->postJson('/api/v1/cleaning/v3/quotes', [...$form, 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertConflict()->assertJsonPath('code', 'PAYMENT_REQUIRED');
        config(['shamcash.cleaning_required' => true, 'cleaning_v3_catalog.cash_quote_enabled' => false]);
    }
    $quote = $this->postJson('/api/v1/cleaning/v3/quotes', [...$form, 'termsAccepted' => true,
        'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertOk()->json('data');
    $start = fn (string $id) => $this->postJson('/api/v1/user/payments', ['section' => 'cleaning', 'quoteId' => $id,
        'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertStatus(202)->json('data');
    $initial = $start($quote['quoteId']);
    if ($hourly) {
        expect(DB::table('cleaning_bookings')->where('customer_id', $customer->id)->count())->toBe(0);
        expect(app(App\Services\Payments\PaidCheckoutFinalizer::class)->finalize($initial['checkoutId']))->toBeNull();
    }
    cleaningPaymentVerifiedEvent($initial, $key, 4, 443001);
    $finalizer = app(App\Services\Payments\PaidCheckoutFinalizer::class);
    $receipt = $finalizer->finalize($initial['checkoutId']);
    $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($receipt['bookingId']);
    $visit = $booking->sessions()->sole();
    if ($hourly) {
        expect($booking->property_type)->toBe('hourly_worker')
            ->and($booking->booking_kind)->toBe('standard')
            ->and((int) $booking->billing_policy_id)->toBe($event->id)
            ->and($booking->cleaning_event_type_id)->toBeNull()
            ->and($booking->is_pricing_final)->toBeTrue()
            ->and($visit->pricing_snapshot['settlementBasis']['billingMode'])->toBe('hourly');
        [$signed] = DB::transaction(function () use ($booking, $visit): array {
            [, $snapshot] = app(Modules\Cleaning\Services\CleaningV3ConfirmedVisitPrice::class)->load($booking, $visit);
            return [$snapshot];
        });
        $calc = app(Modules\Cleaning\Services\CleaningV3CashSettlementCalculator::class)
            ->calculate($signed, $visit->occurrence_key, 1200, [['workerId' => 1, 'activeSeconds' => 1200]]);
        expect($calc['billableMinutes'])->toBe(120)
            ->and($calc['totalDueSyp'])->toBe($initial['amount']);
        $hourlyWorker = new App\Models\Worker(['preferred_work_types' => ['hourly']]);
        $cleaningWorker = new App\Models\Worker(['preferred_work_types' => ['cleaning', 'events']]);
        expect($hourlyWorker->acceptsBookingType($booking))->toBeTrue()
            ->and($cleaningWorker->acceptsBookingType($booking))->toBeFalse();
    }
    $url = "/api/v1/cleaning-bookings/{$booking->id}/sessions/{$visit->id}";
    Sanctum::actingAs($admin);
    expect($receipt['admissionStatus'])->toBe('approved')
        ->and(app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionPolicy::class)->approved($booking, $visit))->toBeTrue();
    $requirement = $this->getJson($url.'/funding-requirement')->assertOk()->json('data');
    expect($requirement['customerCollectionVerified'])->toBeTrue()->and($requirement['prepaidPricePayable'])->toBeTrue();
    $this->postJson($url.'/funding-reservation', ['proof' => ['payload' => [], 'signature' => 'invalid']])->assertStatus(409);
    $workerUser = User::factory()->create(['is_active' => true]);
    $worker = App\Models\Worker::factory()->create(['user_id' => $workerUser->id]);
    $visit->forceFill(['status' => 'in_progress', 'work_started_at' => now()])->saveQuietly();
    $visit->workerAssignments()->create(['worker_id' => $worker->id, 'status' => 'in_progress', 'accepted_at' => now(), 'work_started_at' => now()]);
    Sanctum::actingAs($customer);
    $this->postJson('/api/v1/user/cleaning/orders/'.$booking->id.'/cancel', ['reason' => 'QA started visit'])
        ->assertConflict()->assertJsonPath('code', 'V3_CANCELLATION_REVIEW_REQUIRED');
    expect($visit->fresh()->status->value)->toBe('in_progress')
        ->and(DB::table('customer_payment_refunds')->count())->toBe(0)
        ->and(DB::table('cleaning_visit_funding_reservations')->where('active_visit_id', $visit->id)->count())->toBe(0);
    $clock = app(Modules\Cleaning\Services\CleaningV3WorkClockCommandService::class);
    $clockStart = now('UTC')->startOfSecond();
    $this->travelTo($clockStart);
    $clock->initializeApprovedVisit($booking->id, $visit->id);
    $this->travelTo($clockStart->copy()->addMilliseconds(500));
    expect(fn () => $clock->stopForApprovedCompletion($booking->id, $visit->id))
        ->toThrow(Modules\Cleaning\Services\CleaningV3ClockTransitionException::class, 'CLOCK_INTERVAL_NOT_READY');
    expect(DB::table('cleaning_work_intervals')->where('active_session_id', $visit->id)->whereNull('ended_at')->exists())
        ->toBeTrue()
        ->and((int) $visit->fresh()->clock_revision)->toBe(1);
    $this->travel(20)->minutes();
    Sanctum::actingAs($customer);
    $pause = $this->postJson($url.'/pause-requests', ['commandKey' => 'pause-event', 'expectedRevision' => 1])->assertOk()->json('pauseRequestId');
    Sanctum::actingAs($workerUser);
    $this->postJson($url.'/pause-requests/'.$pause.'/decision', ['commandKey' => 'pause-event-ok', 'expectedRevision' => 2, 'decision' => 'approve'])->assertOk();
    Sanctum::actingAs($customer);
    $ext = $url.'/live-extensions';
    $offer = $this->postJson($ext.'/quote', ['additionalMinutes' => 30, 'expectedPriceRevision' => 1,
        'expectedClockRevision' => 3, 'commandKey' => 'event-extra-30'])->assertOk()->json('data');
    expect($offer['additionalAmountSyp'])->toBe('10000.00');
    $path = $ext.'/'.$offer['extensionId'];
    $this->postJson($path.'/confirm', ['signature' => $offer['signature'], 'acceptedTotalSyp' => $offer['newTotalSyp'], 'accepted' => true])->assertOk();
    Sanctum::actingAs($workerUser);
    $this->postJson($path.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'crew_approved');
    Sanctum::actingAs($customer);
    $delta = $start($offer['extensionId']);
    expect($delta['amount'])->toBe($offer['additionalAmountSyp'])
        ->and($finalizer->finalize($delta['checkoutId']))->toBeNull();
    if ($expire) {
        // A late collection cannot silently extend an expired signed offer.
        $this->travel(16)->minutes();
        cleaningPaymentVerifiedEvent($delta, $key, 4, 443002);
        expect($finalizer->finalize($delta['checkoutId']))->toBeNull()
            ->and((float) $visit->fresh()->duration_hours)->toBe(2.0)
            ->and((int) $visit->fresh()->price_revision)->toBe(1);
        DB::table('customer_payment_checkouts')->where('id', $delta['checkoutId'])->update([
            'state' => 'requires_reconciliation', 'exception_code' => 'FINALIZATION_RETRY_EXHAUSTED', 'finalization_attempts' => 8,
        ]);
        expect($finalizer->compensateUnfulfilled($delta['checkoutId']))->toBeTrue()
            ->and($finalizer->compensateUnfulfilled($delta['checkoutId']))->toBeFalse()
            ->and((float) DB::table('customer_payment_refunds')->where('checkout_id', $delta['checkoutId'])->sum('amount'))->toBe(10000.0)
            ->and($booking->fresh()->payment_change_hold_id)->toBeNull()
            ->and((float) $visit->fresh()->duration_hours)->toBe(2.0);
    } else {
        cleaningPaymentVerifiedEvent($delta, $key, 4, 443002);
        $extended = $finalizer->finalize($delta['checkoutId']);
        expect($extended['extensionStatus'])->toBe('applied')
            ->and($finalizer->finalize($delta['checkoutId']))->toBe($extended)
            ->and((float) $visit->fresh()->duration_hours)->toBe(2.5)
            ->and((int) $visit->fresh()->price_revision)->toBe(2)
            ->and($booking->fresh()->payment_change_hold_id)->toBeNull()
            ->and(DB::table('customer_payment_refunds')->count())->toBe(0)
            ->and(DB::table('cleaning_visit_funding_reservations')->count())->toBe(0);
        DB::transaction(fn () => app(Modules\Cleaning\Services\CleaningCustomerPayment::class)->assertCollected($booking->fresh()));
        $this->travel(16)->minutes();
        expect(app(Modules\Cleaning\Services\CleaningV3LiveExtensionService::class)
            ->compensateExpiredElectronicOffer($delta['checkoutId']))->toBeFalse();
    }
    Illuminate\Support\Facades\Http::assertSentCount(2);
})->with(['event apply' => [false, false], 'event expire' => [true, false], 'hourly apply' => [false, true], 'hourly expire' => [true, true]]);

test('pending signed revision updates the same visit, preserves historical quote and rejects stale revisions', function (bool $manual = false, bool $electronic = false): void {
    [$admin, $draft] = adminCashCatalogFixture();
    $paymentKey = $electronic ? cleaningPaymentSandboxFixture() : null;
    config()->set('cleaning_v3_catalog.new_booking_admission_enabled', true);
    $version = app(CleaningV3AdminCatalogPublication::class)->publish($draft,
        app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'v3_supervisor_visit_compensation' => $manual ? 15000 : null,
    ]);
    $form = [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key,
        'catalogRevision' => $version->published_digest, 'cleaningMode' => 'regular',
        'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision,
            'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDay()->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => 1,
        ]]]],
    ];
    $issue = function (array $form, array $amendment = []) use ($electronic): array {
        $form['expectedPricingFingerprint'] = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)
            ->assertOk()->json('data.commercialPricePreview.pricingFingerprint');
        $quote = $this->postJson('/api/v1/cleaning/v3/quotes', [...$form, ...$amendment, ...($electronic ? ['termsAccepted' => true] : []), 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])
            ->assertOk()->json('data');
        $confirmation = [
            'quoteId' => $quote['quoteId'], 'idempotencyKey' => $quote['idempotencyKey'],
            'requestHash' => $quote['requestHash'], 'quoteSignature' => $quote['signature'],
            'acceptedTotalSyp' => $quote['snapshot']['totalWithAdditionalWorkerFees'], 'pricingRevision' => $quote['snapshot']['pricingRevision'],
            'pricingFingerprint' => $quote['snapshot']['commercialReview']['pricingFingerprint'],
            'draftFingerprint' => $quote['snapshot']['commercialReview']['draftFingerprint'],
        ];

        return [$quote, ['confirmation' => $confirmation, 'draft' => $form, 'termsAccepted' => true]];
    };
    [$first, $initial] = $issue($form);
    expect($first['snapshot']['settlementBasis']['inclusiveCommission'])->toBeTrue();
    $legacyManual = ($first['snapshot']['settlementBasis']['visits']['visit']['commissionAdded'] ?? false) === true;
    $url = '/api/v1/cleaning/v3/bookings';
    $pay = function (string $quoteId, int $tran) use ($paymentKey): array {
        $payment = $this->postJson('/api/v1/user/payments', ['section' => 'cleaning', 'quoteId' => $quoteId,
            'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertStatus(202)->json('data');
        if ($payment['attemptId'] !== null) {
            cleaningPaymentVerifiedEvent($payment, $paymentKey, 4, $tran);
        }
        $receipt = app(App\Services\Payments\PaidCheckoutFinalizer::class)->finalize($payment['checkoutId']);
        expect($receipt)->not->toBeNull();

        return $receipt;
    };
    $created = $electronic ? $pay($first['quoteId'], 442001) : $this->postJson($url, $initial)->assertCreated()->json('data');
    $booking = Modules\Cleaning\Models\CleaningBooking::findOrFail($created['bookingId']);
    $visit = $booking->sessions()->firstOrFail();
    if ($electronic) {
        expect($booking->fresh()->property_details['v3_admission_hold'])->toBeFalse();
        $form['appointments'][0]['visits'][0]['durationMinutes'] = 150;
        $form['expectedPricingFingerprint'] = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)
            ->assertOk()->json('data.commercialPricePreview.pricingFingerprint');
        $this->postJson('/api/v1/cleaning/v3/quotes', [...$form, 'revisionBookingId' => $booking->id,
            'expectedPriceRevision' => 1, 'termsAccepted' => true, 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])
            ->assertConflict()->assertJsonPath('code', 'V3_PENDING_REVISION_UNAVAILABLE');
        expect((int) $visit->fresh()->price_revision)->toBe(1);

        return;
    }
    $form['appointments'][0]['visits'][0]['requiredWorkers'] = 2;
    $form['appointments'][0]['visits'][0]['durationMinutes'] = 150;
    [$second, $amended] = $issue($form, ['revisionBookingId' => $booking->id, 'expectedPriceRevision' => 1]);
    [$stale, $stalePayload] = $issue($form, ['revisionBookingId' => $booking->id, 'expectedPriceRevision' => 1]);
    expect($second['snapshot']['pricingRevision'])->toBe(2)
        ->and($second['snapshot']['amendment']['previousQuoteId'])->toBe($first['quoteId']);
    if ($electronic) {
        $updated = $pay($second['quoteId'], 442002);
        expect($updated['bookingId'])->toBe($booking->id)
            ->and($updated['visits'][0]['visitId'])->toBe($visit->id)
            ->and($updated['visits'][0]['priceRevision'])->toBe(2);
    } else {
        $this->postJson($url, $amended)->assertCreated()->assertJsonPath('data.bookingId', $booking->id)
            ->assertJsonPath('data.visits.0.visitId', $visit->id)->assertJsonPath('data.visits.0.priceRevision', 2);
    }
    expect($visit->fresh()->requiredWorkerCount())->toBe(2)
        ->and((float) $visit->fresh()->duration_hours)->toBe(2.5)
        ->and(DB::table('cleaning_bookings')->count())->toBe(1)
        ->and(DB::table('cleaning_booking_quotes')->where('cleaning_booking_id', $booking->id)->count())->toBe(2)
        ->and($booking->fresh()->property_details['v3_current_quote_id'])->toBe($second['quoteId']);
    if ($electronic) {
        $this->postJson('/api/v1/user/payments', ['section' => 'cleaning', 'quoteId' => $stale['quoteId'],
            'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])->assertStatus(409);
    } else {
        $this->postJson($url, $amended)->assertOk()->assertJsonPath('data.replayed', true);
    }
    $this->postJson($url, $stalePayload)->assertStatus(409);
    $this->postJson($url, $initial)->assertStatus(409);
    expect($booking->sessions()->count())->toBe(1)->and(DB::table('cleaning_v3_visit_dispatches')->count())->toBe(0);
    $draftUrl = '/api/v1/cleaning/v3/bookings/'.$booking->id.'/revision-draft';
    $this->getJson($draftUrl)->assertOk()->assertJsonPath('data.priceRevision', 2)
        ->assertJsonPath('data.draft.appointments.0.visits.0.durationMinutes', 150);
    Sanctum::actingAs(User::factory()->create(['is_active' => true]));
    $this->getJson($draftUrl)->assertNotFound();
    $this->actingAs($admin);
    $review = app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview::class)->review($booking->id);
    expect($review['signedPriceVerified'])->toBeTrue()->and($review['canDispatch'])->toBeFalse();
    if ($booking->payment_checkout_id === null) {
        config()->set('shamcash.cleaning_required', true);
        $retiredReview = app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview::class)->review($booking->id);
        expect($retiredReview['canDispatch'])->toBeFalse()
            ->and($retiredReview['blockers'])->toContain('CUSTOMER_CASH_COLLECTION_RETIRED');
        config()->set('shamcash.cleaning_required', false);
    }
    expect($review['paymentPolicyReady'])->toBeFalse();
    if ($legacyManual && ($second['snapshot']['settlementBasis']['visits']['visit']['commissionAdded'] ?? false)) {
        expect($review['blockers'])->not->toContain('CLEARED_FUNDING_SOURCE_INTEGRATION_REQUIRED');
    } else {
        expect($review['blockers'])->toContain('CLEARED_FUNDING_SOURCE_INTEGRATION_REQUIRED');
    }

    // Test-only isolated provider signature fixture; never a production credit.
    $fundingUrl = "/api/v1/cleaning-bookings/{$booking->id}/sessions/{$visit->id}";
    Sanctum::actingAs($admin);
    $requirement = $this->getJson($fundingUrl.'/funding-requirement')->assertOk()->assertJsonPath('data.verified', false)->json('data');
    $this->postJson($fundingUrl.'/funding-reservation', ['proof' => ['payload' => [], 'signature' => 'invalid']])->assertStatus(409);
    if ($legacyManual && ($second['snapshot']['settlementBasis']['visits']['visit']['commissionAdded'] ?? false)) {
        expect($requirement['cashPricePayable'])->toBeTrue()->and($requirement['collectionMode'])->toBe('supervisor_manual');
        expect(DB::table('cleaning_visit_funding_reservations')->count())->toBe(0);
    } else {
        $pair = sodium_crypto_sign_keypair();
        config()->set('cleaning_v3_catalog.treasury_provider', 'isolated-test-custodian');
        config()->set('cleaning_v3_catalog.treasury_public_key', base64_encode(sodium_crypto_sign_publickey($pair)));
        $sign = static function (array $data) use ($pair): array {
            ksort($data);

            return ['payload' => $data, 'signature' => base64_encode(sodium_crypto_sign_detached(
                json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), sodium_crypto_sign_secretkey($pair)))];
        };
        $allocation = [
            'schemaVersion' => 1, 'provider' => 'isolated-test-custodian', 'owner' => 'cleaning_platform', 'currency' => 'SYP',
            'creditId' => 'isolated-test-credit', 'allocationId' => (string) Illuminate\Support\Str::uuid(),
            'bookingId' => $booking->id, 'visitId' => $visit->id, 'quoteId' => $requirement['quoteId'],
            'pricingRevision' => $requirement['pricingRevision'], 'pricingDigest' => $requirement['pricingDigest'],
            'grossCreditSyp' => '10000000.00', 'reservedSyp' => $requirement['requiredFundingSyp'],
            'issuedAt' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'expiresAt' => now('UTC')->addHour()->format('Y-m-d\TH:i:s\Z'),
            'state' => 'reserved', 'supersedesAllocationId' => null,
        ];
        $proof = $sign($allocation);
        $wrong = $proof;
        $wrong['payload']['grossCreditSyp'] = '20000000.00';
        $this->postJson($fundingUrl.'/funding-reservation', ['proof' => $wrong])->assertStatus(409);
        $this->postJson($fundingUrl.'/funding-reservation', ['proof' => $proof])->assertOk()->assertJsonPath('data.verified', true);
        $this->postJson($fundingUrl.'/funding-reservation', ['proof' => $proof])->assertOk()->assertJsonPath('data.verified', true);
        expect(DB::table('cleaning_visit_funding_reservations')->count())->toBe(1);
        $review = app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview::class)->review($booking->id);
        expect($review['fundingVerified'])->toBeTrue()->and($review['canDispatch'])->toBeFalse();
    }

    // The worker offer must use the same frozen signed commercial terms as
    // the funding requirement, even after the runtime settings change.
    $pricing = app(Modules\Cleaning\Services\CleaningBookingSessionWorkerPricingService::class);
    $worker = App\Models\Worker::factory()->create();
    $before = $pricing->quoteForNextSeat($visit->fresh(), $worker, 0);
    $other = $pricing->quoteForNextSeat($visit->fresh(), $worker, 1);
    expect(round($before['workerAmount'] + $other['workerAmount'], 2))
        ->toBe((float) $requirement['workerObligationSyp']);
    DB::table('cleaning_financial_settings')->update(['travel_markup_value' => 80000]);
    expect($pricing->quoteForNextSeat($visit->fresh(), $worker, 0))->toBe($before);
    expect(fn () => $pricing->quoteForNextSeat($visit->fresh(), $worker, 2))
        ->toThrow(DomainException::class, 'V3_WORKER_SEAT_UNAVAILABLE');
    if (! ($second['snapshot']['settlementBasis']['visits']['visit']['commissionAdded'] ?? false)) {
        expect(fn () => DB::transaction(fn () => app(Modules\Cleaning\Services\CleaningV3PendingRevisionService::class)
            ->lock($customer->id, $booking->id, 2)))
            ->toThrow(DomainException::class, 'V3_REVISION_FUNDING_RECONCILIATION_REQUIRED');
    }

    // Verify the release gate, then exercise supervisor execution from an already-approved test state.
    if ($legacyManual && ($second['snapshot']['settlementBasis']['visits']['visit']['commissionAdded'] ?? false)) {
        $admission = app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionService::class);
        expect($admission->admit($booking->id)['admitted'])->toBeFalse();
        config()->set([
            'cleaning_v3_catalog.operational_approval_enabled' => true,
            'cleaning_v3_catalog.cash_settlement_enabled' => true,
            'cleaning_worker_update.enabled' => true,
            'cleaning_worker_update.min_supported_version_code' => 1,
            'cleaning_worker_update.latest_version_code' => 1,
            'cleaning_worker_update.apk_sha256' => str_repeat('a', 64),
            'cleaning_worker_update.signing_certificate_sha256' => str_repeat('b', 64),
            'cleaning_worker_update.allowed_download_host' => 'updates.example.test',
            'cleaning_worker_update.download_url' => 'https://updates.example.test/worker.apk',
        ]);
        $review = app(Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview::class);
        $visit->forceFill(['scheduled_time' => '11:00'])->saveQuietly();
        expect($review->inspect($booking->id)['signedPriceVerified'])->toBeFalse();
        expect($admission->admit($booking->id)['admitted'])->toBeFalse();
        $visit->forceFill(['scheduled_time' => '09:00'])->saveQuietly();
        expect($review->inspect($booking->id)['signedPriceVerified'])->toBeTrue();
        $blocked = $admission->admit($booking->id);
        expect($blocked['admitted'])->toBeFalse()
            ->and($blocked['blockers'])->toContain('V3_COMMERCIAL_RELEASE_NOT_READY')
            ->and(DB::table('cleaning_v3_visit_dispatches')->count())->toBe(0);
        Tests\Support\CleaningV3AdmittedStateFixture::apply($booking, $admin);
        app(Modules\Cleaning\Services\CleaningV3VisitDispatchService::class)->openSearch($visit->fresh());
        expect($admission->admit($booking->id)['replayed'])->toBeTrue();
        expect(DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $visit->id)->count())->toBe(1);
        expect($booking->fresh()->property_details['v3_admission_hold'])->toBeFalse();
        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole(Role::findOrCreate('Cleaning Supervisor', 'web'));
        app(Modules\Cleaning\Services\CleaningSupervisorAssignmentService::class)->assign($admin, $booking->id, $supervisor->id, null, true);
        App\Models\CleaningDepositSetting::query()->updateOrCreate(['id' => App\Models\CleaningDepositSetting::query()->value('id') ?? 1], [
            'minimum_deposit_amount' => 0, 'restriction_threshold_percent' => 100,
            'allowance_warning_threshold_percent' => 10, 'trust_minimum_for_dispatch' => 50,
        ]);
        $headers = ['X-Cleaning-V3-Capabilities' => 'visit-v3-r1'];
        $workers = [];
        for ($i = 0; $i < 2; $i++) {
            $workerUser = User::factory()->create(['is_active' => true]);
            $worker = App\Models\Worker::factory()->financiallyEligible()->create([
                'user_id' => $workerUser->id, 'trust_score' => 90, 'is_active' => true, 'is_suspended' => false,
            ]);
            $workers[] = $workerUser;
            Sanctum::actingAs($workerUser);
            $this->getJson('/api/v1/cleaning/v3/worker/visits', $headers)->assertOk()
                ->assertJsonPath('data.0.bookingId', $booking->id);
            $this->postJson('/api/v1/cleaning-bookings/'.$booking->id.'/sessions/accept-selected', ['sessionIds' => [$visit->id]], $headers)
                ->assertOk()->assertJsonPath('data.acceptance.acceptedSessionIds.0', $visit->id);
        }
        expect($visit->fresh()->status->value)->toBe('worker_assigned');
        foreach ($workers as $workerUser) {
            Sanctum::actingAs($workerUser);
            $this->postJson($fundingUrl.'/start-travel', [], $headers)->assertOk();
            $this->postJson($fundingUrl.'/arrive', [], $headers)->assertOk();
        }
        $execution = $fundingUrl.'/supervisor-execution';
        $this->getJson($fundingUrl.'/security-code', $headers)->assertStatus(409);
        $this->postJson($execution.'/start')->assertNotFound();
        Sanctum::actingAs($supervisor);
        $this->postJson($execution.'/request')->assertOk()->assertJsonPath('data.canVerify', true);
        Sanctum::actingAs($customer);
        $code = $this->postJson($execution.'/customer-code')->assertOk()->json('data.code');
        Sanctum::actingAs($supervisor);
        $this->postJson($execution.'/customer-code')->assertNotFound();
        $this->postJson($execution.'/verify', ['code' => $code === '100000' ? '100001' : '100000'])->assertUnprocessable();
        expect((int) DB::table('cleaning_v3_visit_verifications')->where('visit_id', $visit->id)->value('attempts'))->toBe(1);
        $this->postJson($execution.'/verify', ['code' => $code])->assertOk()->assertJsonPath('data.canStart', true);
        $this->postJson($execution.'/start')->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson($execution.'/start')->assertOk();
        expect(DB::table('cleaning_work_intervals')->where('cleaning_booking_session_id', $visit->id)->count())->toBe(1);
    } else {
        // Legacy independently-funded fixture retains its isolated historical execution path.
        $booking->refresh();
        $visit->refresh();
        Tests\Support\CleaningV3AdmittedStateFixture::apply($booking, $admin);
        $visit->forceFill(['status' => 'in_progress', 'work_started_at' => now()])->saveQuietly();
        for ($i = 0; $i < 2; $i++) {
            $workerUser = User::factory()->create(['is_active' => true]);
            $worker = App\Models\Worker::factory()->create(['user_id' => $workerUser->id]);
            $visit->workerAssignments()->create([
                'worker_id' => $worker->id, 'status' => 'in_progress',
                'accepted_at' => now()->subMinutes(2 - $i), 'work_started_at' => now(),
            ]);
        }
        Role::findOrCreate('Cleaning Supervisor', 'web');
        $supervisor = User::factory()->create(['is_active' => true]);
        $supervisor->assignRole('Cleaning Supervisor');
        DB::table('cleaning_supervisor_assignments')->insert([
            'cleaning_booking_id' => $booking->id, 'supervisor_user_id' => $supervisor->id,
            'active_slot' => 1, 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(Modules\Cleaning\Services\CleaningV3WorkClockCommandService::class)->initializeApprovedVisit($booking->id, $visit->id);
    }
    $this->travel(20)->minutes();
    Sanctum::actingAs($customer);
    $pause = $this->postJson($fundingUrl.'/pause-requests', ['commandKey' => 'pause-extension', 'expectedRevision' => 1])
        ->assertOk()->json('pauseRequestId');
    Sanctum::actingAs($supervisor);
    $this->postJson($fundingUrl.'/pause-requests/'.$pause.'/decision', ['commandKey' => 'pause-ok', 'expectedRevision' => 2, 'decision' => 'approve'])
        ->assertOk()->assertJsonPath('data.state', 'paused');
    // A paused visit remains in execution: never replace its supervisor.
    $replacementSupervisor = User::factory()->create(['is_active' => true]);
    $replacementSupervisor->assignRole('Cleaning Supervisor');
    $assignments = app(Modules\Cleaning\Services\CleaningSupervisorAssignmentService::class);
    expect($assignments->isExecutionLocked($booking->fresh()))->toBeTrue();
    expect(fn () => $assignments->assign($admin, $booking->id, $replacementSupervisor->id, 'QA replacement reason', true))
        ->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect($assignments->activeSupervisorId($booking))->toBe($supervisor->id);
    $ext = $fundingUrl.'/live-extensions';
    Sanctum::actingAs($customer);
    $this->getJson($ext.'/context')->assertOk()->assertJsonPath('data.canQuote', true)
        ->assertJsonPath('data.canConfirm', false)->assertJsonPath('data.priceRevision', 2);
    $offer = $this->postJson($ext.'/quote', ['additionalMinutes' => 30, 'expectedPriceRevision' => 2, 'expectedClockRevision' => 3, 'commandKey' => 'extend-30'])
        ->assertOk()->assertJsonPath('data.newMinutes', 180)->assertJsonPath('data.additionalAmountSyp', '0.00')->json('data');
    $path = $ext.'/'.$offer['extensionId'];
    $this->getJson($ext.'/context')->assertOk()->assertJsonPath('data.canConfirm', true)
        ->assertJsonPath('data.offer.extensionId', $offer['extensionId']);
    $this->postJson($path.'/confirm', ['signature' => $offer['signature'], 'acceptedTotalSyp' => '1.00', 'accepted' => true])->assertStatus(409);
    $this->postJson($path.'/confirm', ['signature' => $offer['signature'], 'acceptedTotalSyp' => $offer['newTotalSyp'], 'accepted' => true])
        ->assertOk()->assertJsonPath('data.status', 'customer_confirmed');
    expect((int) $visit->fresh()->price_revision)->toBe(2);
    $this->postJson($path.'/decision', ['decision' => 'approve'])->assertNotFound();
    Sanctum::actingAs($supervisor);
    $this->getJson($ext.'/context')->assertOk()->assertJsonPath('data.canDecide', true)
        ->assertJsonPath('data.canConfirm', false);
    $this->postJson($path.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', $legacyManual ? 'applied' : 'crew_approved');
    if ($legacyManual) {
        $this->postJson($path.'/decision', ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'applied');
        expect(DB::table('cleaning_v3_live_extension_quotes')->where('id', $offer['extensionId'])->value('applied_allocation_id'))->toBeNull();
        expect(DB::table('cleaning_v3_cash_movements')->count())->toBe(0);
    } else {
        Sanctum::actingAs($admin);
        $next = $this->getJson($path.'/funding-requirement')->assertOk()->json('data');
        $replacement = $sign([...$allocation, 'allocationId' => (string) Illuminate\Support\Str::uuid(),
            'pricingRevision' => $next['pricingRevision'], 'pricingDigest' => $next['pricingDigest'],
            'reservedSyp' => $next['requiredFundingSyp'], 'supersedesAllocationId' => $allocation['allocationId']]);
        if ($electronic) {
            $this->postJson($path.'/apply-funding', ['proof' => $replacement])->assertStatus(409)
                ->assertJsonPath('code', 'PAYMENT_CLEANING_EXTENSION_PAYMENT_REQUIRED');
            Sanctum::actingAs($customer);
            $this->getJson($ext.'/context')->assertOk()->assertJsonPath('data.canPay', true);
            $delta = $pay($offer['extensionId'], 442003);
            expect($delta['extensionStatus'])->toBe('awaiting_funding')
                ->and((int) $visit->fresh()->price_revision)->toBe(2)
                ->and((float) $visit->fresh()->duration_hours)->toBe(2.5)
                ->and($booking->fresh()->payment_change_hold_id)->toBe($delta['paymentCheckoutId']);
            Sanctum::actingAs($admin);
        }
        $this->postJson($path.'/apply-funding', ['proof' => $proof])->assertStatus(409);
        $this->postJson($path.'/apply-funding', ['proof' => $replacement])->assertOk()->assertJsonPath('data.status', 'applied');
        $this->postJson($path.'/apply-funding', ['proof' => $replacement])->assertOk()->assertJsonPath('data.status', 'applied');
    }
    expect((int) $visit->fresh()->price_revision)->toBe(3)->and((float) $visit->fresh()->duration_hours)->toBe(3.0)
        ->and(DB::table('cleaning_visit_funding_reservations')->whereNotNull('active_visit_id')->count())->toBe($legacyManual ? 0 : 1)
        ->and(DB::table('cleaning_visit_funding_reservations')->whereNotNull('released_at')->count())->toBe($legacyManual ? 0 : 1);
    if ($electronic) {
        expect($booking->fresh()->payment_change_hold_id)->toBeNull()
            ->and(DB::table('customer_payment_allocations')->where('target_type', 'cleaning_extension')->count())->toBe(1)
            ->and(DB::table('customer_payment_attempts')->count())->toBe(2)
            ->and(DB::table('cleaning_v3_cash_movements')->count())->toBe(0);
        Illuminate\Support\Facades\Http::assertSentCount(2);
    }
    Sanctum::actingAs($supervisor);
    $this->postJson($fundingUrl.'/resume', ['commandKey' => 'stale-resume', 'expectedRevision' => 3])->assertStatus(409);
    $this->postJson($fundingUrl.'/resume', ['commandKey' => 'resume-extension', 'expectedRevision' => 4])
        ->assertOk()->assertJsonPath('data.state', 'running')->assertJsonPath('data.activeSeconds', 1200);
    if ($legacyManual) {
        $this->travel(10)->minutes();
        $this->postJson($execution.'/finish')->assertOk()->assertJsonPath('data.status', 'awaiting_customer_completion');
        Sanctum::actingAs($customer);
        $this->postJson($fundingUrl.'/completion/confirm')->assertOk();
        expect($visit->fresh()->status->value)->toBe('completed')
            ->and($visit->fresh()->payment_status)->toBe('pending')
            ->and(DB::table('cleaning_v3_cash_movements')->count())->toBe(0);
    }
})->with([[false, false], [true, false], [false, true]]);

test('dual cleaning payment issues separate signed COD and Sham Cash quotes and rejects invalid method', function (): void {
    [, $draft] = adminCashCatalogFixture();
    config()->set([
        'shamcash.cleaning_required' => true,
        'shamcash.checkout_enabled' => true,
        'cleaning_v3_catalog.dual_payment_enabled' => true,
        'cleaning_v3_catalog.cash_quote_enabled' => true,
        'cleaning_v3_catalog.cash_settlement_enabled' => true,
        'cleaning_v3_catalog.new_booking_admission_enabled' => false,
    ]);
    $publication = app(CleaningV3AdminCatalogPublication::class);
    $version = $publication->publish($draft, app(CleaningV3CatalogReviewManifestService::class)->fingerprint($draft));
    $customer = User::factory()->create(['is_active' => true]);
    Sanctum::actingAs($customer);
    $address = Modules\User\Models\UserAddress::factory()->create([
        'user_id' => $customer->id, 'street' => 'QA street', 'latitude' => '36.20', 'longitude' => '37.15',
    ]);
    $revision = $this->getJson('/api/v1/cleaning/v3/customer-preferences')->assertOk()->json('data.addresses.0.revision');
    DB::table('cleaning_financial_settings')->delete();
    App\Models\CleaningFinancialSetting::query()->create([
        ...Modules\Cleaning\Support\CleaningRuntimeSettings::financialDefaults(),
        'travel_markup_value' => 1000, 'cleaning_minimum_order_price' => 1000,
        'supervisor_hourly_rate' => 5000, 'extension_rate_per_30_minutes' => 10000,
    ]);
    $form = [
        'contractVersion' => 3, 'catalogVersionKey' => $version->version_key,
        'catalogRevision' => $version->published_digest, 'cleaningMode' => 'regular',
        'answers' => ['qa.room' => 2], 'pricingPreviewRequested' => true,
        'preferences' => ['addressId' => $address->id, 'addressRevision' => $revision,
            'genderPreference' => 'any', 'excludedWorkerIds' => []],
        'appointments' => [['appointmentKey' => 'appointment', 'visits' => [[
            'occurrenceKey' => 'visit', 'scheduledDate' => now('Asia/Damascus')->addDay()->toDateString(),
            'scheduledTime' => '09:00', 'durationMinutes' => 120, 'requiredWorkers' => 1,
        ]]]],
    ];
    $form['expectedPricingFingerprint'] = $this->postJson('/api/v1/cleaning/v3/visit-plan/preview', $form)
        ->assertOk()->json('data.commercialPricePreview.pricingFingerprint');
    $route = '/api/v1/cleaning/v3/quotes';
    $this->postJson($route, [...$form, 'paymentMethod' => 'manual', 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_PAYMENT_METHOD');
    $cash = $this->postJson($route, [...$form, 'paymentMethod' => 'cash_on_delivery',
        'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])
        ->assertOk()->assertJsonPath('data.paymentMethod', 'cash_on_delivery')
        ->assertJsonPath('data.canCharge', false)->json('data');
    $electronic = $this->postJson($route, [...$form, 'paymentMethod' => 'sham_cash',
        'termsAccepted' => true, 'idempotencyKey' => (string) Illuminate\Support\Str::uuid()])
        ->assertOk()->assertJsonPath('data.paymentMethod', 'sham_cash')
        ->assertJsonPath('data.canSubmitPendingBooking', false)->json('data');
    expect($cash['quoteId'])->not->toBe($electronic['quoteId'])
        ->and(DB::table('cleaning_bookings')->count())->toBe(0)
        ->and(DB::table('cleaning_booking_quotes')->count())->toBe(2);
});
