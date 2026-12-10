<?php

declare(strict_types=1);

namespace Talyvane\Identity\Session;

final readonly class SessionIdentity
{
    public function __construct(
        public string $userId,
        public int $authLevel,
        public string $sessionId,
        public int $createdAt,
        public int $lastActivityAt,
    ) {
    }
}
