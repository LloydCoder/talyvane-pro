<?php

declare(strict_types=1);

namespace Talyvane\Identity\Security;

use RuntimeException;

final class PasswordHasher
{
    private const ARGON2ID_OPTIONS = [
        'memory_cost' => 19 * 1024,
        'time_cost' => 2,
        'threads' => 1,
    ];

    public function __construct()
    {
        if (!defined('PASSWORD_ARGON2ID') || !in_array('argon2id', password_algos(), true)) {
            throw new RuntimeException('PHP Argon2id support is required by this application.');
        }
    }

    public function hash(string $password): string
    {
        $hash = password_hash($password, PASSWORD_ARGON2ID, self::ARGON2ID_OPTIONS);

        if (!is_string($hash) || $hash === '') {
            throw new RuntimeException('Password hashing failed.');
        }

        return $hash;
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, self::ARGON2ID_OPTIONS);
    }
}
