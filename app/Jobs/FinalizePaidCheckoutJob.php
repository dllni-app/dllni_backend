<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Payments\PaidCheckoutFinalizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class FinalizePaidCheckoutJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $checkoutId) {}

    public function handle(PaidCheckoutFinalizer $finalizer): void
    {
        try {
            $finalizer->finalize($this->checkoutId);
        } catch (Throwable) {
            // Domain/order writes rolled back. The paid row remains durable.
            // Never serialize the original exception or provider URL into logs.
            DB::transaction(function (): void {
                $row = DB::table('customer_payment_checkouts')->where('id', $this->checkoutId)->lockForUpdate()->first();
                if ($row === null || ! in_array($row->state, ['paid_pending_finalization', 'no_charge_pending_finalization'], true)) {
                    return;
                }
                $count = (int) $row->finalization_attempts + 1;
                DB::table('customer_payment_checkouts')->where('id', $this->checkoutId)->update([
                    'finalization_attempts' => $count,
                    'finalization_retry_at' => now()->addMinutes(min(60, 2 ** min($count, 6))),
                    'state' => $count >= 8 ? 'requires_reconciliation' : $row->state,
                    'exception_code' => $count >= 8 ? 'FINALIZATION_RETRY_EXHAUSTED' : null,
                    'updated_at' => now(),
                ]);
            }, 3);
            Log::warning('Customer payment finalization requires recovery.', ['checkout_id' => $this->checkoutId]);
        }
    }
}
