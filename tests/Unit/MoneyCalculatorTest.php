<?php

declare(strict_types=1);

use Talyvane\Jurisdiction\MoneyCalculator;

return [
    'tax calculation uses integer minor units and deterministic half-up rounding' => static function (): void {
        if (MoneyCalculator::taxMinorUnits(10000, 750) !== 750
            || MoneyCalculator::taxMinorUnits(1, 5000) !== 1
            || MoneyCalculator::taxMinorUnits(1, 4999) !== 0) {
            throw new RuntimeException('Half-up tax rounding is not deterministic.');
        }
    },
    'tax calculation supports half-even and down rounding without floating point' => static function (): void {
        if (MoneyCalculator::taxMinorUnits(1, 5000, MoneyCalculator::ROUND_HALF_EVEN) !== 0
            || MoneyCalculator::taxMinorUnits(3, 5000, MoneyCalculator::ROUND_HALF_EVEN) !== 2
            || MoneyCalculator::taxMinorUnits(1, 9999, MoneyCalculator::ROUND_DOWN) !== 0) {
            throw new RuntimeException('Configured tax rounding mode was not applied.');
        }
    },
    'money arithmetic rejects negative inputs invalid rates and overflow' => static function (): void {
        foreach ([
            static fn () => MoneyCalculator::taxMinorUnits(-1, 100),
            static fn () => MoneyCalculator::taxMinorUnits(100, -1),
            static fn () => MoneyCalculator::taxMinorUnits(100, 100001),
            static fn () => MoneyCalculator::taxMinorUnits(100, 100, 'BANKERS'),
            static fn () => MoneyCalculator::addMinorUnits(PHP_INT_MAX, 1),
        ] as $invalid) {
            try {
                $invalid();
            } catch (DomainException|OverflowException) {
                continue;
            }
            throw new RuntimeException('Invalid or overflowing monetary arithmetic was accepted.');
        }
    },
    'money totals are accumulated with integer overflow protection' => static function (): void {
        if (MoneyCalculator::addMinorUnits(1250, 250, 500) !== 2000) {
            throw new RuntimeException('Minor-unit total is incorrect.');
        }
    },
];
