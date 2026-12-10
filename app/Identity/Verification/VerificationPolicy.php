<?php

declare(strict_types=1);

namespace Talyvane\Identity\Verification;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class VerificationPolicy
{
    public function isEligible(string $status, ?string $expiresAt, DateTimeImmutable $now): bool
    {
        if ($status !== 'PASSED' || $expiresAt === null || $expiresAt === '') {
            return false;
        }

        try {
            $expiry = new DateTimeImmutable($expiresAt, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return false;
        }

        return $expiry > $now;
    }
}
