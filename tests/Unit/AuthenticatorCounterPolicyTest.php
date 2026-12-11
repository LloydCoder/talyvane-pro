<?php

declare(strict_types=1);

use Talyvane\Identity\WebAuthn\AuthenticatorCounterPolicy;

return [
    'authenticator counters preserve the monotonic stored maximum' => static function (): void {
        foreach ([[0, 0, 0], [0, 1, 1], [4, 7, 7], [7, 0, 7]] as [$previous, $observed, $expected]) {
            $result = AuthenticatorCounterPolicy::evaluate($previous, $observed);
            if ($result['stored_counter'] !== $expected) {
                throw new RuntimeException('Stored authenticator counters must never move backwards.');
            }
        }
    },
    'zero counters are not treated as clone evidence' => static function (): void {
        foreach ([[0, 0], [7, 0], [0, 1]] as [$previous, $observed]) {
            if (AuthenticatorCounterPolicy::evaluate($previous, $observed)['anomaly']) {
                throw new RuntimeException('Zero or first-use counters must not be treated as clone evidence.');
            }
        }
    },
    'non-zero duplicate and regressed counters are signals without automatic lockout' => static function (): void {
        foreach ([[7, 7], [7, 6]] as [$previous, $observed]) {
            $result = AuthenticatorCounterPolicy::evaluate($previous, $observed);
            if (!$result['anomaly'] || $result['stored_counter'] !== $previous) {
                throw new RuntimeException('Non-monotonic non-zero counters must be flagged while preserving the maximum.');
            }
        }
    },
    'negative authenticator counters are rejected' => static function (): void {
        try {
            AuthenticatorCounterPolicy::evaluate(-1, 0);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Negative authenticator counters must be rejected.');
    },
];
