<?php

declare(strict_types=1);

use App\Models\Dispute;
use App\Models\SystemAlert;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\FinancialLedgerService;
use Spatie\Permission\Models\Role;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost'], true)
    || DB::selectOne('SELECT DATABASE() AS db')->db !== 'dllni_admin_delivery_qa_20261205') {
    throw new RuntimeException('Browser fixture requires an explicitly approved local testing schema.');
}
Http::preventStrayRequests();
Notification::fake();
Queue::fake();
$password = Str::random(32);
User::creating(static function (User $user): void {
    $user->email = 'browser-qa-'.Str::uuid().'@example.test';
});
$result = DB::transaction(function () use ($password): array {
    $admin = User::factory()->create(['name' => 'مدير اختبار التوصيل', 'password' => Hash::make($password), 'is_active' => true]);
    $admin->assignRole(Role::findOrCreate('admin', 'web'));
    $company = DeliveryCompany::factory()->create(['name' => 'شركة اختبار لوحة التوصيل', 'financial_limit' => '100000.00']);
    $owner = $company->owner;
    $owner->forceFill(['password' => Hash::make($password), 'is_active' => true])->save();
    $owner->assignRole(Role::findOrCreate('delivery_company_admin', 'web'));
    $driver = DeliveryDriver::factory()->busy()->create(['company_id' => $company->id, 'first_name' => 'مندوب تجريبي']);
    $order = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => $driver->id,
        'order_number' => 'QA-BROWSER-'.Str::random(8), 'status' => 'picked_up', 'accepted_at' => now()->subHour(), 'picked_up_at' => now()]);
    $stopped = DeliveryOrder::factory()->create(['company_id' => $company->id, 'driver_id' => null,
        'order_number' => 'QA-STOP-'.Str::random(8), 'status' => 'stopped', 'stopped_at' => now()]);
    $dispute = Dispute::query()->create(['booking_type' => 'delivery_order', 'booking_id' => $order->id,
        'ticket_number' => 'QA-'.Str::uuid(), 'description' => 'بلاغ تجريبي لواجهة الإدارة', 'category' => 'other', 'status' => 'open']);
    $alert = SystemAlert::query()->create(['booking_type' => 'delivery_order', 'booking_id' => $stopped->id,
        'alert_type' => 'delivery_dispatch_exhausted', 'severity' => 'high', 'status' => 'new',
        'payload' => ['generated_by' => 'delivery_operations']]);
    $ledger = app(FinancialLedgerService::class);
    $ledger->ensureAccount($company, 'SYP');
    $transaction = $ledger->recordTransaction($company, 'manual_adjustment_debit', 'debit', 1200, note: 'Synthetic QA statement', currency: 'SYP');
    return ['actor_id' => $admin->id, 'email' => $admin->email, 'password' => $password,
        'company_email' => $owner->email, 'company' => $company->id, 'order' => $order->id, 'stopped' => $stopped->id,
        'driver' => $driver->id, 'dispute' => $dispute->id, 'alert' => $alert->id, 'transaction' => $transaction->id];
});
echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
