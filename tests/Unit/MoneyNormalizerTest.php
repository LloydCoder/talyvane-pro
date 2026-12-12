<?php

declare(strict_types=1);

use Talyvane\Payments\MoneyNormalizer;

return [
    'money normalization uses decimal strings and deterministic half-up minor-unit rounding' => static function (): void {
        $normalizer = new MoneyNormalizer();
        $cases = [
            ['12.34', 2, 1234],
            ['12.345', 2, 1235],
            ['12.344', 2, 1234],
            ['0.005', 2, 1],
            ['12.5', 0, 13],
            ['12.3456', 3, 12346],
            ['1.0001', 2, 100],
            ['90000000000000.00', 2, 9000000000000000],
        ];
        foreach ($cases as [$amount, $precision, $expected]) {
            if ($normalizer->toMinorUnits($amount, $precision) !== $expected) {
                throw new RuntimeException('Unexpected minor-unit conversion for ' . $amount . '.');
            }
        }
        foreach ([['-1.00', 2], ['1e3', 2], ['1,000.00', 2], ['1.00', 5], ['90000000000000.01', 2]] as [$amount, $precision]) {
            try {
                $normalizer->toMinorUnits($amount, $precision);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('An invalid or out-of-range decimal amount was accepted: ' . $amount);
        }
    },
    'minor-unit formatting never uses binary floating point' => static function (): void {
        $normalizer = new MoneyNormalizer();
        foreach ([[1234, 2, '12.34'], [5, 0, '5'], [1, 3, '0.001'], [0, 2, '0.00']] as [$minor, $precision, $expected]) {
            if ($normalizer->fromMinorUnits($minor, $precision) !== $expected) {
                throw new RuntimeException('Unexpected minor-unit formatting result.');
            }
        }
    },
];
