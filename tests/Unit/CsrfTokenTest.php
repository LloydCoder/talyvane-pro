<?php

declare(strict_types=1);

use Talyvane\Core\Security\CsrfToken;

return [
    'generates a cryptographically random token with the expected format' => static function (): void {
        $token = CsrfToken::generate();

        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            throw new RuntimeException('CSRF token must be 32 random bytes encoded as lowercase hexadecimal.');
        }
    },
    'generates unique tokens for separate requests' => static function (): void {
        if (CsrfToken::generate() === CsrfToken::generate()) {
            throw new RuntimeException('Separate CSRF token generations must not return the same value.');
        }
    },
    'accepts only an exact matching token' => static function (): void {
        $expected = CsrfToken::generate();

        if (!CsrfToken::matches($expected, $expected)) {
            throw new RuntimeException('A valid matching CSRF token should be accepted.');
        }

        if (CsrfToken::matches($expected, CsrfToken::generate())) {
            throw new RuntimeException('A different CSRF token must be rejected.');
        }
    },
    'rejects empty malformed and wrong-length tokens' => static function (): void {
        $expected = CsrfToken::generate();

        foreach (['', 'not-a-token', str_repeat('a', 63), str_repeat('z', 64)] as $candidate) {
            if (CsrfToken::matches($expected, $candidate)) {
                throw new RuntimeException('Malformed CSRF token must be rejected.');
            }
        }

        if (CsrfToken::matches('', $expected) || CsrfToken::matches($expected, '')) {
            throw new RuntimeException('Empty CSRF values must be rejected.');
        }
    },
];
