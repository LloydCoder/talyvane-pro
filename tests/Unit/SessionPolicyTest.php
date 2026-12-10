<?php

declare(strict_types=1);

use Talyvane\Identity\Session\SessionPolicy;

return [
    'accepts active sessions inside idle and absolute limits' => static function (): void {
        $policy = new SessionPolicy(1800, 28800);
        if (!$policy->isValid(1000, 1900, null, 2000)) {
            throw new RuntimeException('A fresh non-revoked session should be valid.');
        }
    },
    'expires sessions at idle and absolute boundaries and rejects revoked sessions' => static function (): void {
        $policy = new SessionPolicy(1800, 28800);
        if ($policy->isValid(1000, 1000, null, 2801)
            || $policy->isValid(1000, 1000, null, 29800)
            || $policy->isValid(1000, 1000, 2000, 2100)) {
            throw new RuntimeException('Expired or revoked session was accepted.');
        }
    },
    'rejects invalid timestamps and impossible time ordering' => static function (): void {
        $policy = new SessionPolicy(1800, 28800);
        if ($policy->isValid(2000, 1000, null, 2100)) {
            throw new RuntimeException('Session with activity before creation must be rejected.');
        }
    },
];
