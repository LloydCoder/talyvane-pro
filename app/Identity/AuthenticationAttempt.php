<?php

declare(strict_types=1);

namespace Talyvane\Identity;

final readonly class AuthenticationAttempt
{
    public function __construct(
        public bool $authenticated,
        public ?string $userId = null,
        public bool $requiresMfa = false,
        public bool $mfaEnrolled = false,
    ) {
    }

    public static function rejected(): self
    {
        return new self(false);
    }
}
