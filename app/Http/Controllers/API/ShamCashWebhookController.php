<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Services\Payments\CustomerPaymentService;
use App\Services\Payments\ShamCashAccount;
use App\Services\Payments\ShamCashJweService;
use App\Services\Payments\ShamCashProviderEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;

final class ShamCashWebhookController
{
    public function __invoke(Request $request, ShamCashJweService $jwe, CustomerPaymentService $payments): JsonResponse
    {
        // May receive outstanding events even after new initiation is paused.
        $account = ShamCashAccount::sandbox();
        $key = config('shamcash.sandbox.encryption_key');
        $body = $request->json()->all();
        if (! is_string($key) || count($body) !== 1 || ! is_string($body['encData'] ?? null)
            || mb_strlen($request->getContent(), '8bit') > 20000) {
            return response()->json(['code' => 'INVALID_PAYMENT_NOTIFICATION'], 400);
        }

        try {
            $event = ShamCashProviderEvent::decode($jwe, $body['encData'], $key, now()->timestamp);
        } catch (InvalidArgumentException|JsonException) {
            return response()->json(['code' => 'INVALID_PAYMENT_NOTIFICATION'], 400);
        }
        $payments->receiveEvent($event, $account);

        return response()->json(['received' => true], 200, ['Cache-Control' => 'no-store']);
    }
}
