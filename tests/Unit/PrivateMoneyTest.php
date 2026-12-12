<?php

declare(strict_types=1);

use Talyvane\Jurisdiction\PrivateMoney;

return [
    'private money parses decimal strings without floating point' => static function (): void {
        if (PrivateMoney::parseMajor('123.45', 2) !== 12345
            || PrivateMoney::parseMajor('0.005', 2, 'HALF_UP') !== 1
            || PrivateMoney::parseMajor('0.005', 2, 'HALF_EVEN') !== 0
            || PrivateMoney::parseMajor('0.015', 2, 'HALF_EVEN') !== 2
            || PrivateMoney::parseMajor('-1.239', 2, 'HALF_UP') !== -124) {
            throw new RuntimeException('Decimal parsing or deterministic rounding is incorrect.');
        }
    },
    'private money rejects malformed and unsafe decimal inputs' => static function (): void {
        foreach (['', '1e3', '+1.00', '01.00', '1,000.00', 'NaN', '1.2.3', ' 1.00'] as $value) {
            try {
                PrivateMoney::parseMajor($value, 2);
                throw new RuntimeException('Malformed amount was accepted: ' . $value);
            } catch (InvalidArgumentException) {
            }
        }
        foreach ([-1, 5] as $scale) {
            try {
                PrivateMoney::parseMajor('1.00', $scale);
                throw new RuntimeException('Invalid currency scale was accepted.');
            } catch (InvalidArgumentException) {
            }
        }
    },
    'private money formats minor units and computes rational tax deterministically' => static function (): void {
        if (PrivateMoney::formatMinor(12345, 2) !== '123.45'
            || PrivateMoney::formatMinor(-5, 2) !== '-0.05'
            || PrivateMoney::taxMinor(10001, 750, 10000) !== 750
            || PrivateMoney::taxMinor(100, 1, 8) !== 13) {
            throw new RuntimeException('Minor-unit formatting or rational tax calculation is incorrect.');
        }
    },
    'private cash rounding uses configured minor-unit increments and deterministic modes' => static function (): void {
        if (PrivateMoney::roundCashMinor(123, 5, 'HALF_UP') !== 125
            || PrivateMoney::roundCashMinor(122, 5, 'HALF_UP') !== 120
            || PrivateMoney::roundCashMinor(125, 10, 'HALF_EVEN') !== 120
            || PrivateMoney::roundCashMinor(135, 10, 'HALF_EVEN') !== 140
            || PrivateMoney::roundCashMinor(121, 5, 'DOWN') !== 120
            || PrivateMoney::roundCashMinor(121, 5, 'UP') !== 125) {
            throw new RuntimeException('Cash rounding increment or mode was not applied deterministically.');
        }
    },
    'private money refuses the minimum signed integer formatting edge case' => static function (): void {
        try {
            PrivateMoney::formatMinor(PHP_INT_MIN, 2);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('The minimum signed integer must not pass through abs() as a float.');
    },
    'private money rejects invalid rates and integer overflow' => static function (): void {
        foreach ([[100, -1, 100], [100, 1, 0], [-1, 1, 100]] as [$amount, $numerator, $denominator]) {
            try {
                PrivateMoney::taxMinor($amount, $numerator, $denominator);
                throw new RuntimeException('Invalid tax input was accepted.');
            } catch (InvalidArgumentException) {
            }
        }
        try {
            PrivateMoney::taxMinor(PHP_INT_MAX, 100, 1);
            throw new RuntimeException('Overflowing tax calculation was accepted.');
        } catch (InvalidArgumentException) {
        }
    },
];
