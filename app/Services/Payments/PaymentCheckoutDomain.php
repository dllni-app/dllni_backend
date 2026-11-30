<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Domain-specific adapters are registered only after WP-03/04. All methods run
 * inside the payment transaction: lock/validate existing quotes, reserve actual
 * resources and use existing writers/receipts. Never call provider HTTP here.
 */
interface PaymentCheckoutDomain
{
    /**
     * Revalidate owner, quote, exact price, eligibility and holds. A zero amount
     * is allowed only for a genuinely validated and funded no-charge quote.
     *
     * @return array{subject:string,purpose:'initial'|'delta',fingerprint:string,amount:string,currencyId:int,reservation:array}
     */
    public function prepare(int $userId, string $quoteId, string $checkoutId): array;

    /**
     * Re-read frozen quote and usable holds; create the entire logical order
     * set or throw. Publish only after commit. The grant is not a public DTO.
     *
     * @return array{receipt:array,allocations:list<array{type:string,id:string,amount:string}>}
     */
    public function finalize(object $checkout): array;

    /** Release only this checkout's resources after definitive unpaid expiry. */
    public function release(object $checkout): void;
}
