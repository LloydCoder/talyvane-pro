<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;

final class BookingParticipantEligibility
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function assertVerifiedAdult(string $userId): void
    {
        $account = $this->pdo->prepare(
            "SELECT 1 FROM users
             WHERE id = :id AND status = 'ACTIVE' AND email_verified_at IS NOT NULL
             LIMIT 1 FOR UPDATE"
        );
        $account->execute(['id' => $userId]);
        if ($account->fetchColumn() === false) {
            throw new DomainException('Participant account is not eligible.');
        }

        foreach (['AGE', 'IDENTITY'] as $type) {
            $verification = $this->pdo->prepare(
                'SELECT status, expires_at FROM verification_cases
                 WHERE user_id = :user AND verification_type = :type
                 ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE'
            );
            $verification->execute(['user' => $userId, 'type' => $type]);
            $row = $verification->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['status'] !== 'PASSED'
                || !is_string($row['expires_at'])
                || strtotime($row['expires_at'] . ' UTC') <= time()) {
                throw new DomainException('Current age and identity assurance are required.');
            }
        }
    }

    /** @param list<string> $approvedJurisdictions */
    public function assertJurisdiction(string $jurisdictionCode, array $approvedJurisdictions): void
    {
        $normalized = array_values(array_unique(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            $approvedJurisdictions
        )));
        if ($normalized === [] || !in_array(strtoupper($jurisdictionCode), $normalized, true)) {
            throw new DomainException('Booking jurisdiction is not approved.');
        }
    }
}
