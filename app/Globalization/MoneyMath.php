<?php

declare(strict_types=1);

namespace Talyvane\Globalization;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use OverflowException;
use Throwable;

final class MoneyMath
{
    /**
     * Converts source minor units using a decimal rate expressed as target-major
     * units per source-major unit. All arithmetic is arbitrary precision.
     */
    public static function convertMinorUnits(
        int $sourceMinorUnits,
        string $rate,
        int $sourceFractionDigits,
        int $targetFractionDigits
    ): int {
        if ($sourceFractionDigits < 0 || $sourceFractionDigits > 6
            || $targetFractionDigits < 0 || $targetFractionDigits > 6) {
            throw new InvalidArgumentException('Currency fraction digits must be between zero and six.');
        }
        if (strlen($rate) > 32 || !preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,18})?$/D', $rate)) {
            throw new InvalidArgumentException('FX rate must be a positive canonical decimal string.');
        }

        $decimalRate = BigDecimal::of($rate);
        if ($decimalRate->compareTo(BigDecimal::of('0')) <= 0) {
            throw new InvalidArgumentException('FX rate must be greater than zero.');
        }

        $sourceFactor = BigDecimal::of((string) (10 ** $sourceFractionDigits));
        $targetFactor = BigDecimal::of((string) (10 ** $targetFractionDigits));

        try {
            return BigDecimal::of((string) $sourceMinorUnits)
                ->multipliedBy($decimalRate)
                ->multipliedBy($targetFactor)
                ->dividedBy($sourceFactor, 0, RoundingMode::HALF_UP)
                ->toInt();
        } catch (Throwable $exception) {
            throw new OverflowException('Converted amount exceeds the supported integer range.', 0, $exception);
        }
    }
}
