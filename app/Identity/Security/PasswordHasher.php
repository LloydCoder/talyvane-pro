<?php

declare(strict_types=1);

namespace Talyvane\Identity\Security;

use RuntimeException;

final class PasswordHasher
{
    private string|int $algorithm;

    /**
     * @var array<string, int>
     */
    private array $options;

    public function __construct()
    {
        if (defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true)) {
            $this->algorithm = PASSWORD_ARGON2ID;
            $this->options = [
                'memory_cost' => 19 * 1024,
                'time_cost' => 2,
                'threads' => 1,
            ];

            return;
        }

        $this->algorithm = PASSWORD_DEFAULT;
        $this->options = [];
    }

    public function hash(string $password): string
    {
        $hash = password_hash($password, $this->algorithm, $this->options);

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
        return password_needs_rehash($hash, $this->algorithm, $this->options);
    }
}
