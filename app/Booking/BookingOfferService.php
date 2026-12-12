<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class BookingOfferService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly BookingOfferPolicy $policy = new BookingOfferPolicy(),
        private readonly BookingStateMachine $stateMachine = new BookingStateMachine(),
        private readonly array $approvedJurisdictions = [],
    ) {
    }

    public function createOffer(
        string $bookingId,
        string $conciergeUserId,
        int $authLevel,
        string $companionProfileId,
        string $expiresAtUtc,
    ): string {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $expiry = $this->policy->assertExpiry($expiresAtUtc, $now);
        $this->pdo->beginTransaction();
        try {
            $bookingQuery = $this->pdo->prepare(
                'SELECT id, client_user_id, jurisdiction_code, assigned_concierge_user_id, status FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || $booking['status'] !== 'TRIAGED') {
                throw new DomainException('Only a triaged request can receive an offer.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant($bookingId, $conciergeUserId);
            if (!$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $booking['client_user_id']],
                $authLevel
            )) {
                throw new DomainException('Concierge is not authorized to create this offer.');
            }
            if (!is_string($booking['assigned_concierge_user_id'])
                || !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])) {
                throw new DomainException('Only the assigned concierge may create this offer.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertJurisdiction((string) $booking['jurisdiction_code'], $this->approvedJurisdictions);
            $jurisdictionDecision = (new JurisdictionPolicyService($this->pdo))->evaluate(
                (string) $booking['jurisdiction_code'],
                'BOOKING',
                $now
            );
            if ($jurisdictionDecision['allowed'] !== true) {
                throw new DomainException('Offer creation is unavailable without a current exact-jurisdiction BOOKING approval.');
            }
            (new BookingParticipantEligibility($this->pdo))->assertVerifiedAdult((string) $booking['client_user_id'], (string) $booking['jurisdiction_code'], $now->getTimestamp());

            $profileQuery = $this->pdo->prepare(
                'SELECT id, owner_user_id, country_code, lifecycle_state, publication_consent_at,
                        publication_consent_revoked_at, jurisdiction_status
                 FROM companion_profiles WHERE id = :id FOR UPDATE'
            );
            $profileQuery->execute(['id' => $companionProfileId]);
            $profile = $profileQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($profile)
                || hash_equals((string) $booking['client_user_id'], (string) $profile['owner_user_id'])
                || !hash_equals((string) $booking['jurisdiction_code'], (string) $profile['country_code'])
                || $profile['lifecycle_state'] !== 'PUBLISHED'
                || $profile['publication_consent_at'] === null
                || $profile['publication_consent_revoked_at'] !== null
                || $profile['jurisdiction_status'] !== 'APPROVED') {
                throw new DomainException('Selected companion profile is unavailable.');
            }

            $open = $this->pdo->prepare(
                "SELECT id FROM booking_offers WHERE booking_id = :booking AND status = 'OPEN' LIMIT 1 FOR UPDATE"
            );
            $open->execute(['booking' => $bookingId]);
            if ($open->fetchColumn() !== false) {
                throw new DomainException('A live offer already exists for this request.');
            }

            (new BookingParticipantEligibility($this->pdo))->assertVerifiedAdult((string) $profile['owner_user_id'], (string) $booking['jurisdiction_code'], $now->getTimestamp());
            $this->stateMachine->transition('TRIAGED', 'OFFERED', 'CONCIERGE');
            $offerId = self::uuidV4();
            $created = $now->format('Y-m-d H:i:s');
            $insert = $this->pdo->prepare(
                "INSERT INTO booking_offers
                 (id, booking_id, companion_profile_id, offered_by_user_id, status, expires_at, created_at)
                 VALUES (:id, :booking, :profile, :actor, 'OPEN', :expires, :created)"
            );
            $insert->execute([
                'id' => $offerId, 'booking' => $bookingId, 'profile' => $companionProfileId,
                'actor' => $conciergeUserId, 'expires' => $expiry->format('Y-m-d H:i:s'), 'created' => $created,
            ]);

            $update = $this->pdo->prepare(
                "UPDATE booking_requests
                 SET status = 'OFFERED', companion_profile_id = :profile,
                     assigned_concierge_user_id = :concierge, offer_expires_at = :expires, updated_at = :updated
                 WHERE id = :id AND status = 'TRIAGED'"
            );
            $update->execute([
                'profile' => $companionProfileId, 'concierge' => $conciergeUserId,
                'expires' => $expiry->format('Y-m-d H:i:s'), 'updated' => $created, 'id' => $bookingId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Booking state changed while creating the offer.');
            }

            $sequence = $this->nextSequence($bookingId);
            $this->appendEvent($bookingId, $sequence, 'TRIAGED', 'OFFERED', $conciergeUserId, 'CONCIERGE', null, [
                'offer_id' => $offerId,
                'companion_profile_id' => $companionProfileId,
                'expires_at' => $expiry->format('Y-m-d H:i:s'),
            ], $created);
            $this->enqueue($bookingId, $sequence, (string) $booking['client_user_id'], 'booking.status_updated', $created);
            $this->enqueue($bookingId, $sequence, (string) $profile['owner_user_id'], 'booking.offer_available', $created);
            $this->pdo->commit();
            return $offerId;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function respond(string $offerId, string $companionUserId, string $decision, ?string $reasonCode = null): void
    {
        $this->policy->assertResponse($decision, $reasonCode);
        $this->pdo->beginTransaction();
        try {
            // Lock the booking before its offer so cancellation and expiry use one lock order.
            $offerReference = $this->pdo->prepare(
                'SELECT booking_id FROM booking_offers WHERE id = :id LIMIT 1'
            );
            $offerReference->execute(['id' => $offerId]);
            $bookingId = $offerReference->fetchColumn();
            if (!is_string($bookingId)) {
                throw new DomainException('Offer is unavailable or has expired.');
            }
            $bookingQuery = $this->pdo->prepare(
                'SELECT id, client_user_id, jurisdiction_code, status FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || $booking['status'] !== 'OFFERED') {
                throw new DomainException('Offer is no longer actionable.');
            }
            $offerQuery = $this->pdo->prepare(
                'SELECT id, booking_id, companion_profile_id, status, expires_at
                 FROM booking_offers
                 WHERE id = :id AND booking_id = :booking
                   AND status = \'OPEN\' AND expires_at > UTC_TIMESTAMP()
                 FOR UPDATE'
            );
            $offerQuery->execute(['id' => $offerId, 'booking' => $bookingId]);
            $offer = $offerQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($offer)) {
                throw new DomainException('Offer is unavailable or has expired.');
            }

            $ownerQuery = $this->pdo->prepare(
                "SELECT cp.owner_user_id FROM companion_profiles cp
                 INNER JOIN users u ON u.id = cp.owner_user_id
                 INNER JOIN user_roles ur ON ur.user_id = u.id
                 INNER JOIN roles r ON r.id = ur.role_id
                 WHERE cp.id = :id AND cp.lifecycle_state = 'PUBLISHED'
                   AND cp.publication_consent_at IS NOT NULL AND cp.publication_consent_revoked_at IS NULL
                   AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
                   AND r.role_slug = 'companion' AND r.is_active = 1
                 LIMIT 1 FOR UPDATE"
            );
            $ownerQuery->execute(['id' => $offer['companion_profile_id']]);
            $owner = $ownerQuery->fetchColumn();
            if (!is_string($owner) || !hash_equals($owner, $companionUserId)) {
                throw new DomainException('Only the selected companion may respond to this offer.');
            }

            $eligibility = new BookingParticipantEligibility($this->pdo);
            $decisionAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $eligibility->assertVerifiedAdult($companionUserId, (string) $booking['jurisdiction_code'], $decisionAt->getTimestamp());
            $eligibility->assertJurisdiction((string) $booking['jurisdiction_code'], $this->approvedJurisdictions);
            $jurisdictionDecision = (new JurisdictionPolicyService($this->pdo))->evaluate(
                (string) $booking['jurisdiction_code'],
                'BOOKING',
                $decisionAt
            );
            if ($jurisdictionDecision['allowed'] !== true) {
                throw new DomainException('Offer response is unavailable without a current exact-jurisdiction BOOKING approval.');
            }
            $eligibility->assertVerifiedAdult((string) $booking['client_user_id'], (string) $booking['jurisdiction_code'], $decisionAt->getTimestamp());
            $now = $decisionAt->format('Y-m-d H:i:s');
            $accepted = $decision === 'ACCEPT';
            $next = $accepted ? 'ACCEPTED' : 'DECLINED';
            $this->stateMachine->transition('OFFERED', $next, 'COMPANION', ['reason_code' => $reasonCode]);
            $offerUpdate = $this->pdo->prepare(
                'UPDATE booking_offers SET status = :status, responded_at = :responded, reason_code = :reason
                 WHERE id = :id AND status = \'OPEN\''
            );
            $offerUpdate->execute([
                'status' => $accepted ? 'ACCEPTED' : 'DECLINED',
                'responded' => $now, 'reason' => $reasonCode, 'id' => $offerId,
            ]);
            if ($offerUpdate->rowCount() !== 1) {
                throw new DomainException('Offer response was already recorded.');
            }
            $bookingUpdate = $this->pdo->prepare(
                'UPDATE booking_requests SET status = :status, updated_at = :updated
                 WHERE id = :id AND status = \'OFFERED\''
            );
            $bookingUpdate->execute(['status' => $next, 'updated' => $now, 'id' => $offer['booking_id']]);
            if ($bookingUpdate->rowCount() !== 1) {
                throw new DomainException('Booking state changed while responding to the offer.');
            }

            $sequence = $this->nextSequence((string) $offer['booking_id']);
            $this->appendEvent(
                (string) $offer['booking_id'], $sequence, 'OFFERED', $next, $companionUserId,
                'COMPANION', $reasonCode, ['offer_id' => $offerId], $now
            );
            $this->enqueue((string) $offer['booking_id'], $sequence, (string) $booking['client_user_id'], 'booking.status_updated', $now);
            $this->enqueue((string) $offer['booking_id'], $sequence, $companionUserId, 'booking.status_updated', $now);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function expireDue(int $limit = 50): int
    {
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('Offer expiry batch must be between 1 and 100.');
        }
        $this->pdo->beginTransaction();
        try {
            // Candidate discovery is deliberately non-locking. Each item is then
            // serialized by locking its booking before locking the offer row.
            $query = $this->pdo->prepare(
                "SELECT id, booking_id FROM booking_offers
                 WHERE status = 'OPEN' AND expires_at <= UTC_TIMESTAMP()
                 ORDER BY expires_at, id LIMIT {$limit}"
            );
            $query->execute();
            $candidates = $query->fetchAll(PDO::FETCH_ASSOC);
            $count = 0;
            foreach ($candidates as $candidate) {
                $bookingQuery = $this->pdo->prepare(
                    'SELECT client_user_id, status FROM booking_requests WHERE id = :id FOR UPDATE'
                );
                $bookingQuery->execute(['id' => $candidate['booking_id']]);
                $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
                if (!is_array($booking)) {
                    continue;
                }
                $offerQuery = $this->pdo->prepare(
                    'SELECT id, booking_id, companion_profile_id, status, expires_at
                     FROM booking_offers WHERE id = :id AND booking_id = :booking FOR UPDATE'
                );
                $offerQuery->execute(['id' => $candidate['id'], 'booking' => $candidate['booking_id']]);
                $offer = $offerQuery->fetch(PDO::FETCH_ASSOC);
                if (!is_array($offer) || $offer['status'] !== 'OPEN'
                    || strtotime((string) $offer['expires_at'] . ' UTC') > time()) {
                    continue;
                }
                if ($booking['status'] !== 'OFFERED') {
                    $closeStale = $this->pdo->prepare(
                        "UPDATE booking_offers SET status = 'CANCELLED'
                         WHERE id = :id AND status = 'OPEN'"
                    );
                    $closeStale->execute(['id' => $offer['id']]);
                    continue;
                }
                $this->stateMachine->transition('OFFERED', 'EXPIRED', 'SYSTEM');
                $now = gmdate('Y-m-d H:i:s');
                $updateOffer = $this->pdo->prepare(
                    "UPDATE booking_offers SET status = 'EXPIRED'
                     WHERE id = :id AND status = 'OPEN' AND expires_at <= UTC_TIMESTAMP()"
                );
                $updateOffer->execute(['id' => $offer['id']]);
                if ($updateOffer->rowCount() !== 1) {
                    continue;
                }
                $updateBooking = $this->pdo->prepare(
                    "UPDATE booking_requests SET status = 'EXPIRED', updated_at = :updated
                     WHERE id = :id AND status = 'OFFERED'"
                );
                $updateBooking->execute(['updated' => $now, 'id' => $candidate['booking_id']]);
                if ($updateBooking->rowCount() !== 1) {
                    throw new DomainException('Booking state changed during offer expiry.');
                }
                $sequence = $this->nextSequence((string) $candidate['booking_id']);
                $this->appendEvent((string) $candidate['booking_id'], $sequence, 'OFFERED', 'EXPIRED', null, 'SYSTEM', 'OFFER_EXPIRED', [
                    'offer_id' => (string) $offer['id'],
                ], $now);
                $this->enqueue((string) $candidate['booking_id'], $sequence, (string) $booking['client_user_id'], 'booking.offer_expired', $now);
                $ownerQuery = $this->pdo->prepare(
                    'SELECT cp.owner_user_id FROM companion_profiles cp
                     INNER JOIN booking_offers bo ON bo.companion_profile_id = cp.id
                     WHERE bo.id = :offer LIMIT 1'
                );
                $ownerQuery->execute(['offer' => $offer['id']]);
                $companionOwner = $ownerQuery->fetchColumn();
                if (is_string($companionOwner) && $companionOwner !== ''
                    && !hash_equals((string) $booking['client_user_id'], $companionOwner)) {
                    $this->enqueue((string) $candidate['booking_id'], $sequence, $companionOwner, 'booking.offer_expired', $now);
                }
                ++$count;
            }
            $this->pdo->commit();
            return $count;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function nextSequence(string $bookingId): int
    {
        $query = $this->pdo->prepare('SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :id');
        $query->execute(['id' => $bookingId]);
        return (int) $query->fetchColumn();
    }

    /** @param array<string, string> $context */
    private function appendEvent(
        string $bookingId,
        int $sequence,
        string $from,
        string $to,
        ?string $actor,
        string $role,
        ?string $reason,
        array $context,
        string $now,
    ): void {
        $insert = $this->pdo->prepare(
            'INSERT INTO booking_events
             (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role, reason_code, context_json, occurred_at)
             VALUES (:booking, :sequence, :from_state, :to_state, :actor, :role, :reason, :context, :occurred)'
        );
        $insert->execute([
            'booking' => $bookingId, 'sequence' => $sequence, 'from_state' => $from,
            'to_state' => $to, 'actor' => $actor, 'role' => $role, 'reason' => $reason,
            'context' => json_encode($context, JSON_THROW_ON_ERROR), 'occurred' => $now,
        ]);
    }

    private function enqueue(string $bookingId, int $sequence, string $recipient, string $template, string $now): void
    {
        $insert = $this->pdo->prepare(
            "INSERT INTO booking_notification_outbox
             (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
              status, attempts, available_at, created_at)
             VALUES (:booking, :sequence, :recipient, 'EMAIL', :template, JSON_OBJECT(),
                     'PENDING', 0, :available, :created)"
        );
        $insert->execute([
            'booking' => $bookingId, 'sequence' => $sequence, 'recipient' => $recipient,
            'template' => $template, 'available' => $now, 'created' => $now,
        ]);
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
