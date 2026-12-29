<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use App\Services\Payments\CustomerPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class CustomerPaymentController
{
    public function __construct(private CustomerPaymentService $payments) {}

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'section' => ['required', 'in:restaurant,supermarket,cleaning'],
            'quoteId' => ['required', 'uuid'],
            'fineToken' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
            'idempotencyKey' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,80}\z/D'],
            // No client-provided financial or provider authority.
            'amount' => ['prohibited'],
            'currencyId' => ['prohibited'],
            'paymentUrl' => ['prohibited'],
            'callbackUrl' => ['prohibited'],
            'paid' => ['prohibited'],
        ]);

        return $this->respond(fn (): array => $this->payments->initiate(
            (int) $request->user()->getKey(), $input['section'], $input['quoteId'], $input['idempotencyKey'], $input['fineToken'] ?? null,
        ), 202, $input['section'] === 'cleaning');
    }

    public function pending(Request $request): JsonResponse
    {
        return $this->respond(fn (): array => $this->payments->pending((int) $request->user()->getKey()));
    }

    public function capabilities(): JsonResponse
    {
        return $this->respond(fn (): array => $this->payments->capabilities());
    }

    public function forQuote(Request $request, string $section, string $quoteId): JsonResponse
    {
        return $this->respond(fn (): array => [
            'payment' => $this->payments->forQuote((int) $request->user()->getKey(), $section, $quoteId),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->payments->refreshedStatus((int) $request->user()->getKey(), $id));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->respond(fn (): array => $this->payments->cancelUnpaid((int) $request->user()->getKey(), $id));
    }

    private function respond(callable $operation, int $status = 200, bool $cleaning = false): JsonResponse
    {
        try {
            return response()->json(['data' => $operation()], $status, ['Cache-Control' => 'private, no-store']);
        } catch (HttpExceptionInterface $exception) {
            $code = $exception->getMessage();
            if (! preg_match('/\A(?:PAYMENT|QUOTE|FINE)_[A-Z0-9_]{1,72}\z/D', $code)
                && ! ($cleaning && $exception->getStatusCode() === 409 && preg_match('/\AV3_[A-Z0-9_]{1,72}\z/D', $code))) {
                throw $exception;
            }

            return response()->json(['code' => $code, 'message' => $code],
                $exception->getStatusCode(), ['Cache-Control' => 'private, no-store']);
        }
    }
}
