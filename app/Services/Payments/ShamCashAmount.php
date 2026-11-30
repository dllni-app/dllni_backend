<?php

declare(strict_types=1);

namespace App\Services\Payments;

use InvalidArgumentException;

final class ShamCashAmount
{
    /** Canonical DECIMAL(18,2); never accept a floating-point input. */
    public static function normalize(string $amount): string
    {
        if (preg_match('/\A(0|[1-9][0-9]{0,15})(?:\.([0-9]{1,2}))?\z/D', $amount, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid exact payment amount.');
        }

        return $parts[1].'.'.mb_str_pad($parts[2] ?? '', 2, '0');
    }

    public static function positive(string $amount): string
    {
        $normalized = self::normalize($amount);
        if ($normalized === '0.00') {
            throw new InvalidArgumentException('Provider bills require a positive amount.');
        }

        return $normalized;
    }

    public static function minorUnits(string $amount): int
    {
        return (int) str_replace('.', '', self::normalize($amount));
    }

    public static function fromMinorUnits(int $amount): string
    {
        if ($amount < 0 || $amount > 999999999999999999) {
            throw new InvalidArgumentException('Invalid exact minor-unit amount.');
        }

        return intdiv($amount, 100).'.'.mb_str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
