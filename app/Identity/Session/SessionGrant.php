<?php

declare(strict_types=1);

namespace Talyvane\Identity\Session;

final readonly class SessionGrant
{
    public function __construct(
        public string $sessionToken,
        public string $csrfToken,
        public int $expiresAt,
    ) {
    }
}
