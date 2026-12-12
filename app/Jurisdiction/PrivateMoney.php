<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction;

use InvalidArgumentException;

final class PrivateMoney
{
    private const ROUNDING_MODES = ['HALF_UP', 'HALF_EVEN', 'DOWN', 'UP'];

    private function __construct()
    {
    }

    public static function parseMajor(string $amount, int $minorUnit, string $roundingMode = 'HALF_UP'): int
    {
        self::assertScaleAndMode($minorUnit, $roundingMode);
        if (strlen($amount) > 24
            || preg_match('/\A(-?)(0|[1-9][0-9]*)(?:\.([0-9]+))?\z/D', $amount, $parts) !== 1) {
            throw new InvalidArgumentException('Amount must be a canonical decimal string without grouping or exponent notation.');
        }

        $negative = $parts[1] === '-';
        $wholeText = $parts[2];
        $fractionText = $parts[3] ?? '';
        if (strlen($wholeText) > 15) {
            throw new InvalidArgumentException('Amount exceeds the supported integer range.');
        }

        $factor = 10 ** $minorUnit;
        $whole = (int) $wholeText;
        if ($whole > intdiv(PHP_INT_MAX, $factor)) {
            throw new InvalidArgumentException('Amount exceeds the supported integer range.');
        }
        $minor = $whole * $factor;
        $kept = substr(str_pad($fractionText, $minorUnit, '0'), 0, $minorUnit);
        $fraction = $kept === '' ? 0 : (int) $kept;
        if ($minor > PHP_INT_MAX - $fraction) {
            throw new InvalidArgumentException('Amount exceeds the supported integer range.');
        }
        $minor += $fraction;

        $discarded = $minorUnit === 0 ? $fractionText : substr($fractionText, $minorUnit);
        if ($discarded !== '') {
            $first = (int) $discarded[0];
            $tailNonZero = strspn(substr($discarded, 1), '0') !== strlen(substr($discarded, 1));
            $increment = match ($roundingMode) {
                'DOWN' => false,
                'UP' => trim($discarded, '0') !== '',
                'HALF_UP' => $first >= 5,
                'HALF_EVEN' => $first > 5 || ($first === 5 && ($tailNonZero || ($minor % 2) === 1)),
            };
            if ($increment) {
                if ($minor === PHP_INT_MAX) {
                    throw new InvalidArgumentException('Rounded amount exceeds the supported integer range.');
                }
                ++$minor;
            }
        }

        return $negative ? -$minor : $minor;
    }

    public static function formatMinor(int $minorAmount, int $minorUnit): string
    {
        if ($minorUnit < 0 || $minorUnit > 4) {
            throw new InvalidArgumentException('Currency minor-unit scale must be between zero and four.');
        }
        if ($minorAmount === PHP_INT_MIN) {
            throw new InvalidArgumentException('Minor-unit amount exceeds the supported formatting range.');
        }
        $negative = $minorAmount < 0;
        $digits = (string) abs($minorAmount);
        if ($minorUnit === 0) {
            return ($negative ? '-' : '') . $digits;
        }
        $digits = str_pad($digits, $minorUnit + 1, '0', STR_PAD_LEFT);
        $major = substr($digits, 0, -$minorUnit);
        $fraction = substr($digits, -$minorUnit);
        return ($negative ? '-' : '') . $major . '.' . $fraction;
    }

    public static function roundCashMinor(
        int $amountMinor,
        int $incrementMinor,
        string $roundingMode = 'HALF_UP',
    ): int {
        self::assertScaleAndMode(0, $roundingMode);
        if ($amountMinor < 0 || $incrementMinor < 1) {
            throw new InvalidArgumentException('Cash amount and rounding increment must be non-negative and positive respectively.');
        }
        $quotient = intdiv($amountMinor, $incrementMinor);
        $remainder = $amountMinor % $incrementMinor;
        if ($remainder === 0) {
            return $amountMinor;
        }
        $halfThreshold = intdiv($incrementMinor, 2) + ($incrementMinor % 2);
        $increment = match ($roundingMode) {
            'DOWN' => false,
            'UP' => true,
            'HALF_UP' => $remainder >= $halfThreshold,
            'HALF_EVEN' => $remainder > intdiv($incrementMinor, 2)
                || (($incrementMinor % 2) === 0 && $remainder === intdiv($incrementMinor, 2) && ($quotient % 2) === 1),
        };
        if (!$increment) {
            return $quotient * $incrementMinor;
        }
        if ($quotient >= intdiv(PHP_INT_MAX, $incrementMinor)) {
            throw new InvalidArgumentException('Rounded cash amount exceeds the supported integer range.');
        }
        return ($quotient + 1) * $incrementMinor;
    }

    public static function taxMinor(
        int $taxableMinor,
        int $rateNumerator,
        int $rateDenominator,
        string $roundingMode = 'HALF_UP',
    ): int {
        self::assertScaleAndMode(0, $roundingMode);
        if ($taxableMinor < 0 || $rateNumerator < 0 || $rateDenominator < 1
            || ($rateNumerator !== 0 && $taxableMinor > intdiv(PHP_INT_MAX, $rateNumerator))) {
            throw new InvalidArgumentException('Tax inputs are invalid or exceed the supported integer range.');
        }
        $product = $taxableMinor * $rateNumerator;
        $quotient = intdiv($product, $rateDenominator);
        $remainder = $product % $rateDenominator;
        if ($remainder === 0) {
            return $quotient;
        }
        $increment = match ($roundingMode) {
            'DOWN' => false,
            'UP' => true,
            'HALF_UP' => $remainder >= intdiv($rateDenominator, 2) + ($rateDenominator % 2),
            'HALF_EVEN' => ($remainder > intdiv($rateDenominator, 2)
                || (($rateDenominator % 2) === 0 && $remainder === intdiv($rateDenominator, 2) && ($quotient % 2) === 1)),
        };
        if ($increment && $quotient === PHP_INT_MAX) {
            throw new InvalidArgumentException('Tax amount exceeds the supported integer range.');
        }
        return $quotient + ($increment ? 1 : 0);
    }

    private static function assertScaleAndMode(int $minorUnit, string $roundingMode): void
    {
        if ($minorUnit < 0 || $minorUnit > 4 || !in_array($roundingMode, self::ROUNDING_MODES, true)) {
            throw new InvalidArgumentException('Currency scale or rounding mode is unsupported.');
        }
    }
}
