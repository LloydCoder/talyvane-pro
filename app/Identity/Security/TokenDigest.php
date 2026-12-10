<?php

declare(strict_types=1);

namespace Talyvane\Identity\Security;

final class TokenDigest
{
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function generate(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }
}
