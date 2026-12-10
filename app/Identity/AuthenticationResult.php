<?php

declare(strict_types=1);

namespace Talyvane\Identity;

final readonly class AuthenticationResult
{
    private function __construct(
        public string $status,
        public ?Session\SessionGrant $session = null,
        public ?string $challengeToken = null,
    ) {
    }

    public static function denied(): self
    {
        return new self('DENIED');
    }

    public static function authenticated(Session\SessionGrant $session): self
    {
        return new self('AUTHENTICATED', $session);
    }

    public static function mfaRequired(string $challengeToken): self
    {
        return new self('MFA_REQUIRED', null, $challengeToken);
    }

    public static function mfaEnrollmentRequired(Session\SessionGrant $session): self
    {
        return new self('MFA_ENROLLMENT_REQUIRED', $session);
    }
}
