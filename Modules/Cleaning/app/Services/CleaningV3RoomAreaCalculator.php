<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use DomainException;

/**
 * Exact arithmetic for one independently identified room / paid scope.
 *
 * Rates and bounds must originate from the server's immutable published
 * catalog, after resolving the existing quantity tier. This class does
 * not admit bookings, select tariffs, reserve stock or authorize payment.
 */
final class CleaningV3RoomAreaCalculator
{
    public function normalizeBounds(array $bounds): array
    {
        $this->requireArithmetic();
        $result = [];
        $previous = '0';
        foreach (['small', 'medium', 'large'] as $size) {
            $bound = $this->decimal($bounds[$size] ?? null, 2);
            if (bccomp($bound, $previous, 2) <= 0) {
                throw new DomainException('V3_ROOM_AREA_BOUNDS_INVALID');
            }
            $result[$size] = $bound;
            $previous = $bound;
        }

        return $result;
    }

    public function calculate(
        array $bounds,
        string $measurementMode,
        ?string $sizeKey,
        mixed $actualAreaSqm,
        string $cleaningMode,
        string $dirtLevelKey,
        array $rate,
        array $property,
    ): array {
        $bounds = $this->normalizeBounds($bounds);
        $actual = null;
        $extra = '0.00';
        if ($measurementMode === 'preset') {
            if (! isset($bounds[$sizeKey ?? '']) || $actualAreaSqm !== null) {
                throw new DomainException('V3_ROOM_MEASUREMENT_INVALID');
            }
        } elseif ($measurementMode === 'oversize') {
            if ($sizeKey !== null || ! is_string($actualAreaSqm)) {
                throw new DomainException('V3_ROOM_MEASUREMENT_INVALID');
            }
            $actual = $this->normalizeArea($actualAreaSqm);
            if (bccomp($actual, $bounds['large'], 2) <= 0) {
                throw new DomainException('V3_ROOM_AREA_MUST_EXCEED_LARGE');
            }
            $extra = bcsub($actual, $bounds['large'], 2);
        } else {
            throw new DomainException('V3_ROOM_MEASUREMENT_INVALID');
        }

        if (! in_array($cleaningMode, ['regular', 'deep'], true)) {
            throw new DomainException('V3_ROOM_CLEANING_MODE_INVALID');
        }
        $general = $this->decimal($property['general'] ?? null, 2);
        $override = $property[$cleaningMode] ?? null;
        $propertyPct = $override === null ? $general : $this->decimal($override, 2);
        $dirt = $property['dirt'] ?? null;
        if (! is_array($dirt) || ! array_key_exists($dirtLevelKey, $dirt)) {
            throw new DomainException('V3_ROOM_DIRT_LEVEL_INVALID');
        }
        $dirtPct = $this->decimal($dirt[$dirtLevelKey], 2);

        $base = $this->decimal($rate['basePrice'] ?? null, 2);
        $effort = $this->decimal($rate['baseMinutes'] ?? null, 2);
        if (bccomp($effort, '0', 2) <= 0) {
            throw new DomainException('V3_ROOM_EFFORT_INVALID');
        }
        $extraAmount = '0.0000';
        $extraEffort = '0.0000';
        if ($measurementMode === 'oversize') {
            $extraPrice = $this->decimal($rate['extraPrice'] ?? null, 2);
            $extraMinutes = $this->decimal($rate['extraMinutes'] ?? null, 2);
            $extraAmount = bcmul($extra, $extraPrice, 4);
            $extraEffort = bcmul($extra, $extraMinutes, 4);
        }
        $baseWithArea = bcadd($base, $extraAmount, 4);
        $effortWithArea = bcadd($effort, $extraEffort, 4);
        $propertyIncrease = bcdiv(bcmul($baseWithArea, $propertyPct, 6), '100', 8);
        $dirtIncrease = bcdiv(bcmul($baseWithArea, $dirtPct, 6), '100', 8);
        $laborExact = bcadd(bcadd($baseWithArea, $propertyIncrease, 8), $dirtIncrease, 8);
        $labor = $this->roundMoney($laborExact);
        if (bccomp($labor, '999999999999.99', 2) > 0
            || bccomp($effortWithArea, '999999999.99', 4) > 0) {
            throw new DomainException('V3_ROOM_AREA_TOTAL_OVERFLOW');
        }

        return [
            'measurementMode' => $measurementMode,
            'sizeKey' => $sizeKey,
            'actualAreaSqm' => $actual,
            'largeMaxSqm' => $bounds['large'],
            'extraSqm' => $extra,
            'cleaningMode' => $cleaningMode,
            'dirtLevelKey' => $dirtLevelKey,
            'baseAmountSyp' => $this->roundMoney($baseWithArea),
            'baseAmountExactSyp' => $baseWithArea,
            'extraAmountExactSyp' => $extraAmount,
            'propertyPct' => $propertyPct,
            'propertyPctSource' => $override === null ? 'general' : $cleaningMode,
            'dirtPct' => $dirtPct,
            'propertyIncreaseExactSyp' => $propertyIncrease,
            'dirtIncreaseExactSyp' => $dirtIncrease,
            'laborAmountSyp' => $labor,
            // Preserve fractional effort for later visit scheduling.
            'effortMinutes' => $this->formatEffort($effortWithArea),
            'extraEffortMinutes' => $this->formatEffort($extraEffort),
        ];
    }

    /** Used when reviewing a saved measurement against a changed catalog. */
    public function classifyArea(array $bounds, string $actualAreaSqm): string
    {
        $bounds = $this->normalizeBounds($bounds);
        $area = $this->normalizeArea($actualAreaSqm);
        if (bccomp($area, '0', 2) <= 0) {
            throw new DomainException('V3_ROOM_MEASUREMENT_INVALID');
        }
        foreach ($bounds as $size => $max) {
            if (bccomp($area, $max, 2) <= 0) {
                return $size;
            }
        }

        return 'oversize';
    }


    /** Normalize Arabic/Latin digits and decimal separators, never round input. */
    public function normalizeArea(string $input): string
    {
        $this->requireArithmetic();
        $input = strtr(trim($input), [
            '٠'=>'0', '١'=>'1', '٢'=>'2', '٣'=>'3', '٤'=>'4',
            '٥'=>'5', '٦'=>'6', '٧'=>'7', '٨'=>'8', '٩'=>'9',
            '۰'=>'0', '۱'=>'1', '۲'=>'2', '۳'=>'3', '۴'=>'4',
            '۵'=>'5', '۶'=>'6', '۷'=>'7', '۸'=>'8', '۹'=>'9',
            '٫'=>'.', ','=>'.',
        ]);

        return $this->decimal($input, 2);
    }

    /** Input quantity is already summed by material ID and dispensing unit. */
    public function adjustMaterialQuantity(string $aggregateQuantity, string $percentage): string
    {
        $this->requireArithmetic();
        $quantity = $this->decimal($aggregateQuantity, 4);
        $factor = $this->resourceFactor($percentage);

        // Preserve every decimal place before the dispensing policy applies.
        $result = bcmul($quantity, $factor, 8);
        $trimmed = rtrim(rtrim($result, '0'), '.');

        return bccomp($result, bcadd($result, '0', 4), 8) === 0
            ? bcadd($result, '0', 4)
            : $trimmed;
    }

    /** Input count already reflects simultaneous need and permissible reuse. */
    public function adjustEquipmentCount(int $aggregateCount, string $percentage): int
    {
        $this->requireArithmetic();
        if ($aggregateCount < 0 || $aggregateCount > 1000000) {
            throw new DomainException('V3_ROOM_EQUIPMENT_COUNT_INVALID');
        }
        $result = bcmul((string) $aggregateCount, $this->resourceFactor($percentage), 4);
        $floor = bcadd($result, '0', 0);

        return (int) (bccomp($result, $floor, 4) > 0 ? bcadd($floor, '1', 0) : $floor);
    }

    private function resourceFactor(string $percentage): string
    {
        $negative = str_starts_with($percentage, '-');
        $absolute = $this->decimal($negative ? substr($percentage, 1) : $percentage, 2);
        if ($negative && bccomp($absolute, '100', 2) > 0) {
            throw new DomainException('V3_ROOM_RESOURCE_PERCENTAGE_INVALID');
        }

        return bcdiv($negative ? bcsub('100', $absolute, 2) : bcadd('100', $absolute, 2), '100', 4);
    }

    private function decimal(mixed $value, int $scale): string
    {
        if ((! is_string($value) && ! is_int($value))
            || preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,'.$scale.'})?$/D', (string) $value) !== 1) {
            throw new DomainException('V3_ROOM_DECIMAL_INVALID');
        }

        return bcadd((string) $value, '0', $scale);
    }

    private function requireArithmetic(): void
    {
        if (! extension_loaded('bcmath')) {
            throw new DomainException('V3_EXACT_ARITHMETIC_UNAVAILABLE');
        }
    }

    private function roundMoney(string $amount): string
    {
        return bcdiv(bcadd($amount, '0.005', 8), '1', 2);
    }

    private function formatEffort(string $amount): string
    {
        return bccomp($amount, bcadd($amount, '0', 2), 4) === 0
            ? bcadd($amount, '0', 2)
            : bcadd($amount, '0', 4);
    }
}
