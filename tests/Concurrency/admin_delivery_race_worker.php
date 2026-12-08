<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryCollectionService;
use Modules\Delivery\Services\DeliveryOrderService;
use Modules\Delivery\Services\DriverDispatchService;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode(file_get_contents('php://stdin'), true, flags: JSON_THROW_ON_ERROR);
if (! $app->environment('testing') || config('database.default') !== 'mysql'
    || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'localhost'], true)
    || DB::selectOne('SELECT DATABASE() AS db')->db !== 'dllni_admin_delivery_qa_v3_20261205') {
    throw new RuntimeException('The delivery race worker requires the isolated local QA schema.');
}
config(['broadcasting.default' => 'null', 'delivery.pricing.default_currency' => 'SYP']);
config(['delivery.trust.dispute_penalty' => 10, 'delivery.financial.dispute_penalty_amount' => 25]);
Http::preventStrayRequests();
Queue::fake();
Notification::fake();
if (isset($input['actor'])) {
    auth()->loginUsingId($input['actor']);
}
// Execute the exact action mutation bodies (UI mounting is verified separately).
$decide = static function () use ($input) {
    $record = \App\Models\Dispute::findOrFail($input['dispute']);
    $page = new \App\Filament\Resources\DeliveryDisputes\Pages\ViewDeliveryDispute();
    $page->record = $record;
    $resolution = \App\Enums\DisputeResolution::from($input['resolution']);
    $target = $resolution === \App\Enums\DisputeResolution::Dismissed
        ? \App\Enums\DisputeStatus::Rejected : \App\Enums\DisputeStatus::Resolved;
    (new ReflectionMethod($page, 'applyDisputeDecision'))->invoke($page, $target, $resolution, ['reason' => 'Synthetic concurrent decision']);
    return $record->refresh();
};
$resolve = static function () use ($input) {
    $record = \App\Models\SystemAlert::findOrFail($input['alert']);
    (new ReflectionMethod(\App\Filament\Support\SystemAlertActions::class, 'mutate'))->invoke(null, $record, true, 'Synthetic concurrent resolution');
    return $record->refresh();
};
$generate = static function () use ($input) {
    app(\App\Services\DeliverySystemAlertGenerator::class)->handle();
    return DeliveryOrder::findOrFail($input['order']);
};
touch($input['ready']);
$deadline = microtime(true) + 30;
while (! is_file($input['gate']) && microtime(true) < $deadline) {
    usleep(1000);
    clearstatcache(true, $input['gate']);
}
if (! is_file($input['gate'])) {
    throw new RuntimeException('Race gate timed out.');
}
try {
    $record = match ($input['operation']) {
        'settlement' => app(DeliveryCollectionService::class)->recordManualCollection(
            DeliveryCompany::findOrFail($input['company']), $input['amount'], 'Synthetic concurrency fixture',
            $input['actor'], $input['intent'], $input['expected'], 'SYP', $input['evidence'], true
        ),
        'accept' => app(DriverDispatchService::class)->acceptAttempt($input['attempt'], DeliveryDriver::findOrFail($input['driver'])),
        'pickup' => app(DeliveryOrderService::class)->pickup(DeliveryOrder::findOrFail($input['order']), $input['driver']),
        'recover' => app(DeliveryOrderService::class)->recoverAssignment(
            DeliveryOrder::findOrFail($input['order']), $input['actor'], $input['driver'],
            $input['accepted_at'], 'Synthetic custody race'
        ),
        'return' => app(DeliveryOrderService::class)->confirmReturnedToMerchant(DeliveryOrder::findOrFail($input['order']), $input['driver']),
        'decide' => $decide(),
        'resolve_alert' => $resolve(),
        'generate_alert' => $generate(),
        'handover' => app(\Modules\Supermarket\Services\SmOrderService::class)->handOverToCourier(
            \Modules\Supermarket\Models\SmOrder::findOrFail($input['source']), $input['actor']),
        'cancel' => app(DeliveryOrderService::class)->cancel(DeliveryOrder::findOrFail($input['order']), 'Synthetic cancellation race', $input['actor']),
        default => throw new LogicException('Unknown race operation'),
    };
    $result = ['status' => 'ok', 'id' => $record->id];
} catch (InvalidArgumentException $exception) {
    $message = $exception->getMessage();
    $conflict = str_contains($message, 'balance changed') || str_contains($message, 'already recorded')
        || ($input['operation'] === 'recover' && $message === __('delivery_company.workspace.recovery_unavailable'))
        || ($input['operation'] === 'pickup' && $message === 'هذا الطلب غير مسند إلى السائق الحالي.')
        || ($input['operation'] === 'cancel' && ($message === __('delivery_company.workspace.recovery_unavailable')
            || $message === 'لا يمكن إلغاء طلب بعد استلامه من المتجر. استخدم مسار الإرجاع.'));
    $result = ['status' => $conflict ? 'conflict' : 'error', 'message' => $message];
} catch (RuntimeException $exception) {
    $result = ['status' => in_array($exception->getMessage(), [
        'Driver is no longer eligible for this offer', 'Driver already has an active order', 'Order was already assigned', 'Offer no longer available',
    ], true) ? 'conflict' : 'error', 'message' => $exception->getMessage()];
} catch (\Illuminate\Validation\ValidationException $exception) {
    $result = ['status' => $input['operation'] === 'decide' && array_key_exists('reason', $exception->errors()) ? 'conflict' : 'error', 'message' => $exception->getMessage()];
} catch (Throwable $exception) {
    if ($input['operation'] === 'handover' && (str_contains($exception->getMessage(), 'Cannot confirm courier handover')
        || str_contains($exception->getMessage(), 'Cannot confirm handover while delivery is in'))) {
        $result = ['status' => 'conflict', 'message' => $exception->getMessage()];
    } else {
    $result = ['status' => 'error', 'exception' => $exception::class, 'message' => $exception->getMessage()];
    }
}
echo json_encode($result, JSON_THROW_ON_ERROR);
