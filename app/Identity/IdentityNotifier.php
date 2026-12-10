<?php

declare(strict_types=1);

namespace Talyvane\Identity;

interface IdentityNotifier
{
    public function sendEmailVerification(string $email, string $token): void;

    public function sendPasswordReset(string $email, string $token): void;
}
