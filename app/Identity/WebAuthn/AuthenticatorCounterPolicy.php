<?php

declare(strict_types=1);

namespace Talyvane\Identity\WebAuthn;

use InvalidArgumentException;

final class AuthenticatorCounterPolicy
{
    /** @return array{stored_counter:int, anomaly:bool} */
    public static function evaluate(int $previousCounter, int $observedCounter): array
    {
        if ($previousCounter < 0 || $observedCounter < 0) {
            throw new InvalidArgumentException('Authenticator counters cannot be negative.');
        }

        $anomaly = $previousCounter > 0
            && $observedCounter > 0
            && $observedCounter <= $previousCounter;

        return [
            'stored_counter' => max($previousCounter, $observedCounter),
            'anomaly' => $anomaly,
        ];
    }
}
