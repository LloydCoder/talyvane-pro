<?php

declare(strict_types=1);

namespace Talyvane\Payments;

use DomainException;

/**
 * Exact decimal/minor-unit conversion. This is a numeric primitive, not tax,
 * FX, cash-rounding or payment-provider policy.
 */
final class MoneyNormalizer
{
    public function toMinorUnits(string $amount, int $minorUnit): int
    {
        if ($minorUnit < 0 || $minorUnit > 4 || strlen($amount) > 32
            || preg_match('/\A(?:0|[1-9][0-9]*)(?:\.([0-9]+))?\z/D', $amount, $matches) !== 1) {
            throw new DomainException('Money amount must be a non-negative decimal string with supported currency precision.');
        }
        $parts = explode('.', $amount, 2);
        $fractionDigits = $parts[1] ?? '';
        if (strlen($fractionDigits) > $minorUnit + 1) {
            throw new DomainException('Money amount has more fractional digits than the supported precision and one rounding digit.');
        }
        $whole = $parts[0];
        $fraction = $parts[1] ?? '';
        if (strlen($whole) > 15 || (strlen($whole) === 15 && (int) $whole > 90000000000000)) {
            throw new DomainException('Money amount exceeds the supported integer minor-unit range.');
        }
        $kept = substr(str_pad($fraction, $minorUnit, '0'), 0, $minorUnit);
        $minorDigits = $minorUnit === 0 ? '' : $kept;
        $minor = $minorDigits === '' ? 0 : (int) $minorDigits;
        $roundDigit = strlen($fraction) > $minorUnit ? (int) $fraction[$minorUnit] : 0;
        $scale = 10 ** $minorUnit;
        $wholeValue = (int) $whole;
        if ($wholeValue > intdiv(9000000000000000 - $minor, $scale)) {
            throw new DomainException('Money amount exceeds the supported integer minor-unit range.');
        }
        $result = $wholeValue * $scale + $minor;
        if ($roundDigit >= 5) {
            if ($result >= 9000000000000000) {
                throw new DomainException('Rounded money amount exceeds the supported integer minor-unit range.');
            }
            ++$result;
        }
        return $result;
    }

    public function fromMinorUnits(int $amountMinor, int $minorUnit): string
    {
        if ($amountMinor < 0 || $amountMinor > 9000000000000000 || $minorUnit < 0 || $minorUnit > 4) {
            throw new DomainException('Minor-unit amount or currency precision is invalid.');
        }
        if ($minorUnit === 0) {
            return (string) $amountMinor;
        }
        $scale = 10 ** $minorUnit;
        return intdiv($amountMinor, $scale) . '.' . str_pad((string) ($amountMinor % $scale), $minorUnit, '0', STR_PAD_LEFT);
    }
}
