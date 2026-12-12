<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction;

use DomainException;
use OverflowException;

/**
 * Integer-only monetary arithmetic for private pricing and quote calculations.
 * Rates are basis points (1/10,000); binary floating point is never used.
 */
final class MoneyCalculator
{
    public const ROUND_HALF_UP = 'HALF_UP';
    public const ROUND_HALF_EVEN = 'HALF_EVEN';
    public const ROUND_DOWN = 'DOWN';

    public static function taxMinorUnits(
        int $taxableMinorUnits,
        int $rateBasisPoints,
        string $roundingMode = self::ROUND_HALF_UP,
    ): int {
        if ($taxableMinorUnits < 0 || $rateBasisPoints < 0 || $rateBasisPoints > 100000
            || !in_array($roundingMode, [self::ROUND_HALF_UP, self::ROUND_HALF_EVEN, self::ROUND_DOWN], true)) {
            throw new DomainException('Tax amount, basis-point rate or rounding mode is invalid.');
        }
        if ($rateBasisPoints === 0 || $taxableMinorUnits === 0) {
            return 0;
        }

        $whole = intdiv($taxableMinorUnits, 10000);
        $remainder = $taxableMinorUnits % 10000;
        if ($whole > intdiv(PHP_INT_MAX, $rateBasisPoints)) {
            throw new OverflowException('Tax calculation exceeds the supported integer range.');
        }

        $result = $whole * $rateBasisPoints;
        $fractionNumerator = $remainder * $rateBasisPoints;
        $fraction = intdiv($fractionNumerator, 10000);
        $fractionRemainder = $fractionNumerator % 10000;
        $roundUp = match ($roundingMode) {
            self::ROUND_DOWN => false,
            self::ROUND_HALF_UP => $fractionRemainder >= 5000,
            self::ROUND_HALF_EVEN => $fractionRemainder > 5000
                || ($fractionRemainder === 5000 && ($fraction % 2) === 1),
        };
        if ($roundUp) {
            ++$fraction;
        }
        if ($result > PHP_INT_MAX - $fraction) {
            throw new OverflowException('Tax calculation exceeds the supported integer range.');
        }
        return $result + $fraction;
    }

    public static function addMinorUnits(int ...$amounts): int
    {
        $total = 0;
        foreach ($amounts as $amount) {
            if ($amount < 0 || $total > PHP_INT_MAX - $amount) {
                throw new OverflowException('Monetary total is negative or exceeds the supported integer range.');
            }
            $total += $amount;
        }
        return $total;
    }
}
