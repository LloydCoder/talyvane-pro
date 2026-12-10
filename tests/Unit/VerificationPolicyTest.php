<?php

declare(strict_types=1);

use Talyvane\Identity\Verification\VerificationPolicy;

return [
    'requires a passed and unexpired age assurance result' => static function (): void {
        $policy = new VerificationPolicy();
        if (!$policy->isEligible('PASSED', '2027-01-01 00:00:00', new DateTimeImmutable('2026-12-10 00:00:00'))) {
            throw new RuntimeException('Valid passed age assurance should be eligible.');
        }
        foreach (['NOT_STARTED', 'PENDING', 'FAILED', 'NEEDS_REVIEW', 'EXPIRED', 'REVOKED'] as $state) {
            if ($policy->isEligible($state, '2027-01-01 00:00:00', new DateTimeImmutable('2026-12-10 00:00:00'))) {
                throw new RuntimeException('Non-passed verification state must deny eligibility.');
            }
        }
    },
    'rejects expired or malformed assurance expiry values' => static function (): void {
        $policy = new VerificationPolicy();
        $now = new DateTimeImmutable('2026-12-10 00:00:00');
        if ($policy->isEligible('PASSED', '2026-12-09 23:59:59', $now)
            || $policy->isEligible('PASSED', 'not-a-date', $now)) {
            throw new RuntimeException('Expired or malformed assurance must deny eligibility.');
        }
    },
];
