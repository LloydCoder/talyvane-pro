<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DateTimeImmutable;
use DomainException;
use PDO;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class BookingParticipantEligibility
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function assertVerifiedAdult(string $userId, string $jurisdictionCode, ?int $now = null): void
    {
        $jurisdictionCode = strtoupper(trim($jurisdictionCode));
        if (!JurisdictionPolicyService::validJurisdictionCode($jurisdictionCode)) {
            throw new DomainException('Age assurance is unavailable for an invalid jurisdiction.');
        }
        $decision = (new JurisdictionPolicyService($this->pdo))->evaluate(
            $jurisdictionCode,
            'AGE_ASSURANCE',
            new DateTimeImmutable('@' . ($now ?? time()))
        );
        if ($decision['allowed'] !== true) {
            throw new DomainException('Age assurance is not approved for this exact jurisdiction.');
        }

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

    public function assertNotBookingParticipant(string $bookingId, string $actorUserId): void
    {
        $query = $this->pdo->prepare(
            'SELECT b.client_user_id, p.owner_user_id
             FROM booking_requests b
             LEFT JOIN companion_profiles p ON p.id = b.companion_profile_id
             WHERE b.id = :booking LIMIT 1 FOR UPDATE'
        );
        $query->execute(['booking' => $bookingId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Booking request was not found.');
        }
        if (hash_equals((string) $row['client_user_id'], $actorUserId)
            || (is_string($row['owner_user_id']) && hash_equals($row['owner_user_id'], $actorUserId))) {
            throw new DomainException('Booking participants cannot act as concierge for their own booking.');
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
