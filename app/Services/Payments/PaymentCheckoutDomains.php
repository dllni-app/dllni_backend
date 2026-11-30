<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class PaymentCheckoutDomains
{
    /** No production domain bindings in WP-02. Missing adapter fails closed. */
    public function for(string $section): PaymentCheckoutDomain
    {
        if (! in_array($section, ['restaurant', 'supermarket', 'cleaning'], true)
            || ! app()->bound('customer-payment.domain.'.$section)) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }
        $domain = app('customer-payment.domain.'.$section);
        if (! $domain instanceof PaymentCheckoutDomain) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }

        return $domain;
    }
}
