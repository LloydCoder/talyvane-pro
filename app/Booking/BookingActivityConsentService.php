<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;

final class BookingActivityConsentService
{
    /** @param list<string> $allowedActivities */
    public function __construct(
        private readonly PDO $pdo,
        private readonly BookingActivityConsentPolicy $policy,
        private readonly array $approvedJurisdictions = [],
    ) {
    }

    /** @return list<string> */
    public function allowedActivityCodes(): array
    {
        return $this->policy->allowedActivities();
    }

    public function grant(
        string $bookingId,
        string $actorUserId,
        string $activityCode,
        string $policyVersion,
    ): string {
        if ($bookingId === '' || $actorUserId === '') {
            throw new DomainException('Booking and participant are required.');
        }

        $this->pdo->beginTransaction();
        try {
            $booking = $this->lockBooking($bookingId);
            $participant = $this->isParticipant($booking, $actorUserId);
            $this->policy->assertGrantAllowed(
                (string) $booking['status'],
                $participant,
                $activityCode,
                $policyVersion
            );
            $eligibility = new BookingParticipantEligibility($this->pdo);
            $eligibility->assertJurisdiction((string) $booking['jurisdiction_code'], $this->approvedJurisdictions);
            $eligibility->assertVerifiedAdult((string) $booking['client_user_id'], (string) $booking['jurisdiction_code']);
            if (!is_string($booking['companion_profile_id'])) {
                throw new DomainException('A confirmed booking must retain its selected companion profile.');
            }
            $profile = $this->pdo->prepare(
                'SELECT owner_user_id, country_code, lifecycle_state, publication_consent_at,
                        publication_consent_revoked_at, jurisdiction_status
                 FROM companion_profiles WHERE id = :id FOR UPDATE'
            );
            $profile->execute(['id' => $booking['companion_profile_id']]);
            $profileRow = $profile->fetch(PDO::FETCH_ASSOC);
            if (!is_array($profileRow)
                || $profileRow['lifecycle_state'] !== 'PUBLISHED'
                || $profileRow['publication_consent_at'] === null
                || $profileRow['publication_consent_revoked_at'] !== null
                || $profileRow['jurisdiction_status'] !== 'APPROVED'
                || !hash_equals((string) $booking['jurisdiction_code'], (string) $profileRow['country_code'])) {
                throw new DomainException('Current companion publication and jurisdiction eligibility are required.');
            }
            $eligibility->assertVerifiedAdult((string) $profileRow['owner_user_id'], (string) $booking['jurisdiction_code']);
            $clearance = $this->pdo->prepare(
                "SELECT outcome FROM booking_safeguarding_reviews
                 WHERE booking_id = :booking AND superseded_at IS NULL
                 ORDER BY reviewed_at DESC, id DESC LIMIT 1 FOR UPDATE"
            );
            $clearance->execute(['booking' => $bookingId]);
            if ($clearance->fetchColumn() !== 'CLEARED') {
                throw new DomainException('A current safeguarding clearance is required for activity consent.');
            }

            $latest = $this->pdo->prepare(
                'SELECT event_type FROM booking_activity_consent_events
                 WHERE booking_id = :booking AND actor_user_id = :actor AND activity_code = :activity
                 ORDER BY id DESC LIMIT 1 FOR UPDATE'
            );
            $latest->execute(['booking' => $bookingId, 'actor' => $actorUserId, 'activity' => $activityCode]);
            if ($latest->fetchColumn() === 'GRANTED') {
                throw new DomainException('An active consent for this activity already exists.');
            }

            $consentId = self::uuidV4();
            $insert = $this->pdo->prepare(
                "INSERT INTO booking_activity_consent_events
                 (consent_id, booking_id, actor_user_id, activity_code, event_type, policy_version, occurred_at)
                 VALUES (:consent, :booking, :actor, :activity, 'GRANTED', :version, :occurred)"
            );
            $insert->execute([
                'consent' => $consentId,
                'booking' => $bookingId,
                'actor' => $actorUserId,
                'activity' => $activityCode,
                'version' => $policyVersion,
                'occurred' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->pdo->commit();
            return $consentId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function withdraw(string $consentId, string $actorUserId): void
    {
        if ($consentId === '' || $actorUserId === '') {
            throw new DomainException('Consent and participant are required.');
        }

        $lookup = $this->pdo->prepare(
            'SELECT booking_id FROM booking_activity_consent_events
             WHERE consent_id = :consent AND actor_user_id = :actor LIMIT 1'
        );
        $lookup->execute(['consent' => $consentId, 'actor' => $actorUserId]);
        $bookingId = $lookup->fetchColumn();
        if (!is_string($bookingId)) {
            throw new DomainException('Consent record was not found.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->lockBooking($bookingId);
            $latest = $this->pdo->prepare(
                'SELECT event_type, activity_code FROM booking_activity_consent_events
                 WHERE consent_id = :consent AND actor_user_id = :actor
                 ORDER BY id DESC LIMIT 1 FOR UPDATE'
            );
            $latest->execute(['consent' => $consentId, 'actor' => $actorUserId]);
            $event = $latest->fetch(PDO::FETCH_ASSOC);
            if (!is_array($event)) {
                throw new DomainException('Consent record was not found.');
            }
            $this->policy->assertWithdrawalAllowed(true, (string) $event['event_type']);

            $insert = $this->pdo->prepare(
                "INSERT INTO booking_activity_consent_events
                 (consent_id, booking_id, actor_user_id, activity_code, event_type, policy_version, occurred_at)
                 VALUES (:consent, :booking, :actor, :activity, 'WITHDRAWN', NULL, :occurred)"
            );
            $insert->execute([
                'consent' => $consentId,
                'booking' => $bookingId,
                'actor' => $actorUserId,
                'activity' => $event['activity_code'],
                'occurred' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @return list<array{consent_id:string,activity_code:string,event_type:string,policy_version:?string,occurred_at:string}> */
    public function listForParticipant(string $bookingId, string $actorUserId): array
    {
        if ($bookingId === '' || $actorUserId === '') {
            throw new DomainException('Booking and participant are required.');
        }
        $booking = $this->pdo->prepare(
            'SELECT id, client_user_id, companion_profile_id FROM booking_requests WHERE id = :id LIMIT 1'
        );
        $booking->execute(['id' => $bookingId]);
        $row = $booking->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !$this->isParticipant($row, $actorUserId)) {
            throw new DomainException('Activity consent history is unavailable.');
        }
        $query = $this->pdo->prepare(
            'SELECT e.consent_id, e.activity_code, e.event_type, e.policy_version, e.occurred_at
             FROM booking_activity_consent_events e
             WHERE e.booking_id = :booking AND e.actor_user_id = :actor
               AND e.id = (
                   SELECT MAX(latest.id) FROM booking_activity_consent_events latest
                   WHERE latest.consent_id = e.consent_id AND latest.actor_user_id = e.actor_user_id
               )
             ORDER BY e.occurred_at DESC, e.id DESC'
        );
        $query->execute(['booking' => $bookingId, 'actor' => $actorUserId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    private function lockBooking(string $bookingId): array
    {
        $query = $this->pdo->prepare('SELECT id, client_user_id, companion_profile_id, jurisdiction_code, status FROM booking_requests WHERE id = :id FOR UPDATE');
        $query->execute(['id' => $bookingId]);
        $booking = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)) {
            throw new DomainException('Booking request was not found.');
        }
        return $booking;
    }

    /** @param array<string, mixed> $booking */
    private function isParticipant(array $booking, string $actorUserId): bool
    {
        if (hash_equals((string) $booking['client_user_id'], $actorUserId)) {
            return true;
        }
        if (!is_string($booking['companion_profile_id'])) {
            return false;
        }
        $owner = $this->pdo->prepare('SELECT owner_user_id FROM companion_profiles WHERE id = :id LIMIT 1');
        $owner->execute(['id' => $booking['companion_profile_id']]);
        $ownerId = $owner->fetchColumn();
        return is_string($ownerId) && hash_equals($ownerId, $actorUserId);
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
