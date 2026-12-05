<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Payments\PaidCheckoutFinalizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class FinalizePaidCheckoutJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $checkoutId) {}

    public function handle(PaidCheckoutFinalizer $finalizer): void
    {
        // Compatibility for already-enqueued jobs; new payments never dispatch this job.
        $finalizer->finalizeWithRetry($this->checkoutId);
    }
}
