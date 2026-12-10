<?php

declare(strict_types=1);

use Talyvane\Identity\Mfa\Totp;

return [
    'matches RFC 6238 test vector at a fixed time' => static function (): void {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $code = Totp::codeAt($secret, 59);
        if ($code !== '287082') {
            throw new RuntimeException('TOTP output did not match the RFC 6238 SHA-1 test vector.');
        }
        if (Totp::verify($secret, $code, 59, 0) !== 1) {
            throw new RuntimeException('Valid TOTP code was not accepted.');
        }
    },
    'rejects malformed and incorrect codes' => static function (): void {
        $secret = Totp::generateSecret();
        if (Totp::verify($secret, 'abc123', 1) !== null || Totp::verify($secret, '000000', 1) === 1) {
            throw new RuntimeException('Malformed or incorrect TOTP code was accepted.');
        }
    },
    'generates high-entropy base32 secrets' => static function (): void {
        $secret = Totp::generateSecret();
        if (strlen($secret) < 32 || preg_match('/\A[A-Z2-7]+\z/', $secret) !== 1) {
            throw new RuntimeException('TOTP secret must be high entropy and base32 encoded.');
        }
    },
];
