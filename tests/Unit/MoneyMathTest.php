<?php

declare(strict_types=1);

use Talyvane\Globalization\MoneyMath;

return [
    'converts same-precision currencies without floating point drift' => static function (): void {
        if (MoneyMath::convertMinorUnits(10000, '0.92', 2, 2) !== 9200) {
            throw new RuntimeException('A one hundred major-unit conversion must preserve exact minor units.');
        }
    },
    'converts currencies with different minor-unit precision' => static function (): void {
        if (MoneyMath::convertMinorUnits(1000, '0.0067', 0, 2) !== 670) {
            throw new RuntimeException('A zero-decimal source currency must convert into a two-decimal target currency.');
        }
    },
    'uses deterministic half-up rounding for target minor units' => static function (): void {
        if (MoneyMath::convertMinorUnits(1, '150', 2, 0) !== 2
            || MoneyMath::convertMinorUnits(-1, '150', 2, 0) !== -2) {
            throw new RuntimeException('Half-up rounding must be deterministic for positive and negative amounts.');
        }
    },
    'rejects invalid rates and unsupported currency precision' => static function (): void {
        foreach ([['100', '0'], ['-1', '2'], ['0', '2'], ['1e3', '2'], ['1.2.3', '2']] as [$rate, $precision]) {
            try {
                MoneyMath::convertMinorUnits(100, $rate, (int) $precision, 2);
                throw new RuntimeException('An invalid FX rate or precision was accepted.');
            } catch (InvalidArgumentException) {
                // Expected.
            }
        }
        foreach ([[-1, 2], [2, 7]] as [$sourcePrecision, $targetPrecision]) {
            try {
                MoneyMath::convertMinorUnits(100, '1.25', $sourcePrecision, $targetPrecision);
                throw new RuntimeException('Unsupported minor-unit precision was accepted.');
            } catch (InvalidArgumentException) {
                // Expected.
            }
        }
    },
];
