<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class ShamCashAccount
{
    public static function sandbox(): string
    {
        $base = config('shamcash.sandbox.base_url');
        $agent = config('shamcash.sandbox.agent_key');
        $key = config('shamcash.sandbox.encryption_key');
        if (! app()->environment('local', 'testing', 'staging')
            || config('shamcash.sandbox_enabled') !== true
            || config('telescope.enabled') === true
            || ! is_string($base) || $base === '' || ! is_string($agent) || $agent === ''
            || ! is_string($key) || mb_strlen((string) base64_decode($key, true), '8bit') !== 32) {
            throw new HttpException(503, 'PAYMENT_UNAVAILABLE');
        }

        return hash('sha256', 'shamcash:sandbox:'.mb_rtrim($base, '/').':'.$agent);
    }
}
