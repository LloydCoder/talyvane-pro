<?php

declare(strict_types=1);

namespace Talyvane\Identity\Session;

use InvalidArgumentException;

final readonly class SessionPolicy
{
    public function __construct(
        private int $idleTimeoutSeconds = 1800,
        private int $absoluteTimeoutSeconds = 28800,
    ) {
        if ($idleTimeoutSeconds < 60 || $absoluteTimeoutSeconds < $idleTimeoutSeconds) {
            throw new InvalidArgumentException('Invalid session timeout policy.');
        }
    }

    public function isValid(int $createdAt, int $lastActivityAt, ?int $revokedAt, int $now): bool
    {
        if (
            $createdAt < 1
            || $lastActivityAt < $createdAt
            || $now < $lastActivityAt
            || $revokedAt !== null
        ) {
            return false;
        }

        return ($now - $lastActivityAt) < $this->idleTimeoutSeconds
            && ($now - $createdAt) < $this->absoluteTimeoutSeconds;
    }
}
