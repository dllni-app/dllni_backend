<?php
declare(strict_types=1);
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = \Illuminate\Support\Facades\DB::connection();
if (!$app->environment('local') || $db->getDriverName() !== 'mysql' || !in_array($db->getConfig('host'), ['127.0.0.1','localhost','::1'],true) || $db->getDatabaseName() !== 'alnadha_worker_test') {
    throw new RuntimeException('Unexpected database; refused.');
}
echo 'LOCAL MYSQL: '.$db->getDatabaseName().PHP_EOL;
foreach (['cleaning_home_types','cleaning_room_types','cleaning_materials','cleaning_special_services','cleaning_special_service_equipment','cleaning_v3_catalog_versions'] as $table) {
    echo 'before '.$table.': '.$db->table($table)->count().PHP_EOL;
}
if ($db->table('cleaning_v3_catalog_versions')->exists() || $db->table('cleaning_materials')->exists() || $db->table('cleaning_special_service_equipment')->exists()) {
    throw new RuntimeException('Existing catalog/inventory is not empty; smoke run requires blank inventory.');
}
$manager = new \Illuminate\Foundation\Testing\DatabaseTransactionsManager([$db->getName()]);
$app->instance('db.transactions', $manager);
$db->setTransactionManager($manager);
$db->beginTransaction();
$failed = false;
try {
    $app->make(\Database\Seeders\BaselineConfigurationSeeder::class)->run();
    $app->make(\Modules\Cleaning\Database\Seeders\CleaningCatalogScenarioSeeder::class)->run();
    $catalog = \Modules\Cleaning\Models\CleaningV3CatalogVersion::query()->with('items.presets','items.tariffRules')->where('version_key','a1aad1a0-0000-4000-8000-000000000004')->firstOrFail();
    $issues = $app->make(\Modules\Cleaning\Services\CleaningV3AdminCatalogPublication::class)->issues($catalog);
    if ($issues !== []) throw new RuntimeException('Publication issues: '.json_encode($issues));
    foreach ($catalog->items->groupBy('source_type') as $type => $items) echo $type.': '.$items->count().PHP_EOL;
    $fields = $app->make(\Modules\Cleaning\Services\CleaningV3CatalogPublicSerializer::class)->serialize($catalog,'ar')['items'];
    if (in_array('equipment',array_column($fields,'sourceType'),true)) throw new RuntimeException('Equipment field leaked.');
    $svc = $app->make(\Modules\Cleaning\Services\CleaningV3EquipmentPreviewService::class);
    if ($svc->requests($catalog->items, []) !== []) throw new RuntimeException('Unselected equipment leaked.');
    $requests=$svc->requests($catalog->items,['service.carpet-wash'=>5]);
    if (count($requests)!==1 || $requests[0]['quantity']!==1 || $requests[0]['estimatedAmountSyp']!=='18000.00' || count($requests[0]['assetIds'])!==3) throw new RuntimeException('Automatic equipment selection incorrect.');
    try {
        $svc->requests($catalog->items,['equipment.carpet'=>1]);
        throw new RuntimeException('Independent equipment request accepted.');
    } catch (\DomainException $expected) { echo 'Manual equipment injection: rejected'.PHP_EOL; }
    $app->make(\Modules\Cleaning\Database\Seeders\CleaningV3InventoryDemoSeeder::class)->run();
    $catalog=$catalog->fresh()->load('items.presets','items.tariffRules');
    if ($catalog->status !== 'published') throw new RuntimeException('Seed publication failed.');
    $preview = $app->make(\Modules\Cleaning\Services\CleaningV3PublishedWorkloadPreviewService::class)->prepareForm($catalog, $catalog->published_digest,['service.carpet-wash'=>5],'regular',[],'property.apartment');
    echo 'Workload equipment: '.json_encode($preview['equipmentRequests']??null,JSON_UNESCAPED_UNICODE).PHP_EOL;

    $items=$preview['materialsPreview']['items'];
    if (count($items)!==1 || $items[0]['quantity']!=='0.400' || $items[0]['totalPriceSyp']!=='7200.00') {
        throw new RuntimeException('Service-only consumables incorrect: '.json_encode($items));
    }
    echo 'Service-only consumables: 0.400 L / 7200.00 SYP PASS'.PHP_EOL;
    $date=now('Asia/Damascus')->addDays(2)->toDateString();
    $payload=['contractVersion'=>3,'catalogVersionKey'=>$catalog->version_key,'catalogRevision'=>$catalog->published_digest,'propertyKey'=>'property.apartment','answers'=>['service.carpet-wash'=>5],
        'appointments'=>[['appointmentKey'=>'qa','visits'=>[['occurrenceKey'=>'qa1','scheduledDate'=>$date,'scheduledTime'=>'09:00','durationMinutes'=>180,'requiredWorkers'=>1]]]]];
    $plan=$app->make(\Modules\Cleaning\Services\CleaningV3VisitPlanner::class)->plan($payload);
    $scheduled=$app->make(\Modules\Cleaning\Services\CleaningV3ScheduledWorkloadPreviewService::class)->check($catalog,$catalog->published_digest,$payload['answers'],'regular',[],$payload['propertyKey'],$plan['appointments'],['choice'=>'platform_all','materialTypeIds'=>[]]);
    if ($scheduled['equipmentPreview']['totalEstimatedEquipmentAmountSyp']!=='18000.00' || $scheduled['materialRequirements']['totalAmountSyp']!=='7200.00') throw new RuntimeException('Scheduled pricing mismatch.');
    echo 'Scheduled workload / consumables / equipment PASS'.PHP_EOL;
    $payload['appointments'][0]['visits'][]=['occurrenceKey'=>'qa2','scheduledDate'=>$date,'scheduledTime'=>'13:00','durationMinutes'=>180,'requiredWorkers'=>1];
    $plan=$app->make(\Modules\Cleaning\Services\CleaningV3VisitPlanner::class)->plan($payload);
    $req=$svc->forVisits($requests,[['occurrenceKey'=>'qa1','taskGroups'=>[['itemKey'=>'service.carpet-wash']]],['occurrenceKey'=>'qa2','taskGroups'=>[['itemKey'=>'room.bedroom.medium']]]]);
    $split=$svc->scheduled($req,$plan['appointments']);
    if ($split['visits'][0]['estimatedEquipmentAmountSyp']!=='18000.00' || $split['visits'][1]['estimatedEquipmentAmountSyp']!=='0.00') throw new RuntimeException('Incorrect per-visit allocation.');
    echo 'Unrelated visit has zero equipment fee PASS'.PHP_EOL;
    \Modules\Cleaning\Models\CleaningSpecialServiceEquipment::query()->whereIn('id',$req[0]['assetIds'])->update(['is_active'=>false]);
    try {
        $svc->scheduled($req,$plan['appointments']);
        throw new RuntimeException('Unavailable equipment accepted.');
    } catch (\Modules\Cleaning\Services\CleaningV3VisitPlanException $e) {
        if ($e->reasonCode!=='V3_EQUIPMENT_UNAVAILABLE') throw $e;
        echo 'Unavailable pool rejected PASS'.PHP_EOL;
    }
    \Modules\Cleaning\Models\CleaningSpecialServiceEquipment::query()->whereIn('id',$req[0]['assetIds'])->update(['is_active'=>true]);
    foreach (['cleaning_material_types','cleaning_materials','cleaning_special_services','cleaning_special_service_equipment','cleaning_v3_catalog_items'] as $table) echo 'seed '.$table.': '.$db->table($table)->count().PHP_EOL;
    echo 'Catalog validation and automatic selection: PASS'.PHP_EOL;
    if (!\App\Models\User::query()->where('email','cleaning.customer@dllni.sy')->exists()) {
        \App\Models\User::factory()->create(['email'=>'cleaning.customer@dllni.sy','is_active'=>true]);
    }
    $app->make(\Modules\Cleaning\Database\Seeders\CleaningV3InventoryBookingDemoSeeder::class)->run();
    $bookings=\Modules\Cleaning\Models\CleaningBooking::query()->where('catalog_version_id',$catalog->id)->get();
    echo 'V3 demo bookings: '.$bookings->count().PHP_EOL;
    foreach ($bookings as $booking) {
        echo 'booking '.$booking->id.' status '.$booking->status->value.' kit '.($booking->materialKit?->status??'none').' material lines '.$booking->materials()->count().PHP_EOL;
    }
    if ($bookings->count()!==4) throw new RuntimeException('Expected four seeded V3 bookings.');
    $reservations=\Modules\Cleaning\Models\CleaningEquipmentReservation::query()->whereIn('cleaning_booking_id',$bookings->pluck('id'))->whereNull('payment_quote_id')->count();
    if ($reservations!==3) throw new RuntimeException('Expected three service-linked equipment reservations, got '.$reservations);
    $kits=$bookings->filter(fn($b)=>$b->materialKit!==null)->count();
    if ($kits!==3) throw new RuntimeException('Expected three material kits.');
    $report=$app->make(\Modules\Cleaning\Services\CleaningSpecialOperationsReportService::class)->overview();
    if ($report['specialServices']['lines']<4) throw new RuntimeException('V3 report omitted seeded service lines.');
    echo 'Confirmed reservations: '.$reservations.' / material kits: '.$kits.' / V3 reporting PASS'.PHP_EOL;
    foreach ($bookings as $booking) {
        $review=$app->make(\Modules\Cleaning\Services\CleaningV3OperationalAdmissionReview::class)->inspect($booking->id);
        echo 'Admission blockers: '.implode(', ', $review['blockers']).PHP_EOL;
    }
    echo 'Payment and booking demo seed PASS'.PHP_EOL;

} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);
    $failed = true;
} finally {
    $db->rollBack();
    echo 'Rolled back smoke seed; catalog rows: '.$db->table('cleaning_v3_catalog_versions')->count().PHP_EOL;
}

exit($failed ? 1 : 0);
