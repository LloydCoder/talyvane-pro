<?php

declare(strict_types=1);

namespace Talyvane\Core\Security;

final class CsrfToken
{
    private const TOKEN_BYTES = 32;
    private const TOKEN_PATTERN = '/\A[a-f0-9]{64}\z/';

    public static function generate(): string
    {
        return bin2hex(random_bytes(self::TOKEN_BYTES));
    }

    public static function matches(string $expected, string $submitted): bool
    {
        if (
            preg_match(self::TOKEN_PATTERN, $expected) !== 1
            || preg_match(self::TOKEN_PATTERN, $submitted) !== 1
        ) {
            return false;
        }

        return hash_equals($expected, $submitted);
    }
}
