<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;

/** The frozen financial basis travels with the quote, never with client prices. */
final class CleaningV3CashSettlementBasis
{
    public function assertValid(array $snapshot): void
    {
        $basis = $snapshot['settlementBasis'] ?? null;
        if (! is_array($basis) || ($basis['version'] ?? null) !== 1
            || ! in_array($basis['commissionType'] ?? null, ['fixed', 'percent'], true)
            || ! is_array($basis['visits'] ?? null)
            || count($basis['visits']) !== count($snapshot['commercialReview']['visits'] ?? [])) {
            throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
        }
        $commission = self::cents($basis['commission'] ?? null);
        if ($basis['commissionType'] === 'percent' && $commission > 10000) {
            throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
        }
        self::cents($basis['supervisorHourlyCompensation'] ?? null);
        $inclusive = ($basis['inclusiveCommission'] ?? false) === true;
        if (array_key_exists('inclusiveCommission', $basis) && (! $inclusive
            || $basis['commissionType'] !== 'percent'
            || self::cents($basis['supervisorHourlyCompensation']) !== self::supervisorPayableCents($basis, 3600))) {
            throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
        }
        if (array_key_exists('couponCommissionCapped', $basis) && $basis['couponCommissionCapped'] !== true) {
            throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
        }
        foreach ($snapshot['commercialReview']['visits'] as $row) {
            $visit = $basis['visits'][$row['occurrenceKey']] ?? null;
            if (! is_array($visit) || ! in_array($visit['billingMode'] ?? null, ['task', 'event', 'hourly'], true)
                || ! is_int($visit['plannedMinutes'] ?? null) || $visit['plannedMinutes'] < 1 || $visit['plannedMinutes'] > 480
                || self::cents($visit['materialAmountSyp'] ?? null) > self::cents($row['addonsAmountSyp'])) {
                throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
            }
            if (($basis['couponCommissionCapped'] ?? false) === true
                && self::cents($row['discountAmountSyp']) > self::workerCommissionCents(
                    $basis, $visit, self::cents($row['baseAmountSyp']) + self::cents($row['addonsAmountSyp']))) {
                throw new DomainException('V3_COUPON_EXCEEDS_COMMISSION');
            }
            if (array_key_exists('inclusiveCommission', $visit)
                && ($visit['inclusiveCommission'] !== true || ! $inclusive)) {
                throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
            }
            if ($inclusive && (array_key_exists('commissionAdded', $visit)
                || self::cents($row['supervisorAmountSyp']) !== ($visit['billingMode'] === 'task' && $row['pricedWorkers'] > 1
                    ? self::supervisorGrossCents($basis, $visit['plannedMinutes'] * 60) : 0))) {
                throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
            }
            if (array_key_exists('materialRequirements', $visit)) {
                if ($visit['billingMode'] !== 'task' || ! is_array($visit['materialRequirements'])) {
                    throw new DomainException('V3_MATERIAL_REQUIREMENTS_INVALID');
                }
                app(CleaningV3MaterialSupply::class)->assertSigned($visit['materialRequirements'], $visit['materialAmountSyp']);
            }
            if (array_key_exists('commissionAdded', $visit) && $visit['commissionAdded'] !== true) {
                throw new DomainException('INVALID_V3_TEAM_CASH_POLICY');
            }
            $manualTeam = ($visit['commissionAdded'] ?? false) === true;
            if ($manualTeam) {
                if ($visit['billingMode'] !== 'task' || $row['pricedWorkers'] < 2
                    || self::cents($visit['supervisorVisitCompensation'] ?? null) !== self::cents($row['supervisorAmountSyp'])
                    || self::cents($row['commissionAmountSyp'] ?? null) !== self::commissionCents(
                        self::cents($row['baseAmountSyp']) + self::cents($row['addonsAmountSyp']), $basis['commissionType'], $commission)) {
                    throw new DomainException('INVALID_V3_TEAM_CASH_POLICY');
                }
            } elseif (array_key_exists('supervisorVisitCompensation', $visit) || self::cents($row['commissionAmountSyp'] ?? '0.00') !== 0) {
                throw new DomainException('INVALID_V3_TEAM_CASH_POLICY');
            }
            if (in_array($visit['billingMode'], ['event', 'hourly'], true)) {
                if ($visit['plannedMinutes'] < 60 || $visit['plannedMinutes'] % 30 !== 0
                    || self::cents($visit['eventRateSyp'] ?? null) <= 0
                    || ! in_array($visit['eventRateMinutes'] ?? null, [30, 60], true)
                    || ($visit['billingMode'] === 'hourly' && $visit['eventRateMinutes'] !== 60)
                    || self::cents($row['addonsAmountSyp']) !== 0) {
                    throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
                }
                $scheduled = $this->eventAmount($visit, $visit['plannedMinutes'], $row['pricedWorkers']);
                // The published hourly tier uses cumulative cent rounding across
                // split visits, so a single segment may differ by one cent.
                if (abs($scheduled - self::cents($row['baseAmountSyp'])) > 1) {
                    throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
                }
            } elseif (($visit['eventRateSyp'] ?? null) !== null || ($visit['eventRateMinutes'] ?? null) !== null) {
                throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
            }
        }
    }

    public function eventAmount(array $visit, int $minutes, int $workers): int
    {
        $rate = self::cents($visit['eventRateSyp']);
        $numerator = bcmul((string) $rate, (string) ($minutes * $workers), 0);
        if ($visit['eventRateMinutes'] === 30) {
            // Legacy rate was rounded up to a full lira per visit.
            $whole = bcdiv($numerator, '3000', 0);
            $amount = bcmul(bcadd($whole, bccomp($numerator, bcmul($whole, '3000', 0), 0) > 0 ? '1' : '0', 0), '100', 0);
        } else {
            $amount = bcdiv(bcadd($numerator, '30', 0), '60', 0);
        }
        if (bccomp($amount, '99999999999999', 0) > 0) {
            throw new DomainException('V3_SETTLEMENT_AMOUNT_OVERFLOW');
        }
        return (int) $amount;
    }

    /** Split the gross tariff without increasing it. */
    public static function inclusiveCommissionCents(int $gross, int $rate): int
    {
        if ($gross < 0 || $rate < 0 || $rate > 10000) {
            throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
        }
        return (int) bcdiv(bcadd(bcmul((string) $gross, (string) $rate, 0), '5000', 0), '10000', 0);
    }

    /** Allocate commission against cumulative gross cents so no worker can owe
     * more than their own rounded gross share, even for tiny amounts. */
    public static function commissionForGrossPrefix(int $gross, int $commission, int $prefix): int
    {
        if ($gross < 0 || $commission < 0 || $commission > $gross || $prefix < 0 || $prefix > $gross) {
            throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
        }
        return $gross === 0 ? 0 : (int) bcdiv(bcmul((string) $commission, (string) $prefix, 0), (string) $gross, 0);
    }

    public static function workerCommissionCents(array $policy, array $visit, int $gross): int
    {
        $rate = self::cents($policy['commission']);
        return ($policy['inclusiveCommission'] ?? false) === true
            ? self::inclusiveCommissionCents($gross - self::cents($visit['materialAmountSyp']), $rate)
            : self::commissionCents($gross, $policy['commissionType'], $rate);
    }

    public static function supervisorGrossCents(array $policy, int $seconds): int
    {
        $rate = self::cents($policy['supervisorHourlyRate']);
        return (int) bcdiv(bcadd(bcmul((string) $rate, (string) $seconds, 0), '1800', 0), '3600', 0);
    }

    public static function supervisorPayableCents(array $policy, int $seconds): int
    {
        $gross = self::supervisorGrossCents($policy, $seconds);
        return $gross - self::inclusiveCommissionCents($gross, self::cents($policy['commission']));
    }

    /** Match the existing commission policy exactly (whole-lira ceiling for a percentage). */
    public static function commissionCents(int $serviceCents, string $type, int $rateCents): int
    {
        if ($serviceCents < 0 || $rateCents < 0 || ! in_array($type, ['fixed', 'percent'], true)
            || ($type === 'percent' && $rateCents > 10000)) {
            throw new DomainException('INVALID_V3_SETTLEMENT_BASIS');
        }
        return $type === 'fixed' ? $rateCents
            : (int) bcdiv(bcadd(bcmul((string) $serviceCents, (string) $rateCents, 0), '999999', 0), '1000000', 0) * 100;
    }

    public static function cents(mixed $value): int
    {
        if (! is_string($value) || preg_match('/^(?:0|[1-9][0-9]{0,11})\.[0-9]{2}$/D', $value) !== 1) {
            throw new DomainException('INVALID_V3_SETTLEMENT_AMOUNT');
        }
        return (int) str_replace('.', '', $value);
    }

    public static function money(int $cents): string
    {
        if ($cents < 0 || $cents > 99999999999999) {
            throw new DomainException('V3_SETTLEMENT_AMOUNT_OVERFLOW');
        }
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
