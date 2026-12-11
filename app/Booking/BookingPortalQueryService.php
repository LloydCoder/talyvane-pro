<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Talyvane\Identity\Authorization\AuthorizationService;

final class BookingPortalQueryService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly PrivatePayloadCipher $cipher,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function clientBookings(string $clientUserId, int $limit = 50): array
    {
        self::assertLimit($limit);
        $query = $this->pdo->prepare(
            'SELECT id, status, service_code, jurisdiction_code, requested_start_at,
                    requested_end_at, timezone_name, offer_expires_at, created_at, updated_at
             FROM booking_requests WHERE client_user_id = :client
             ORDER BY created_at DESC, id DESC LIMIT ' . $limit
        );
        $query->execute(['client' => $clientUserId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    public function clientDetail(string $clientUserId, string $bookingId): array
    {
        $query = $this->pdo->prepare(
            'SELECT id, client_user_id, status, service_code, jurisdiction_code, requested_start_at,
                    requested_end_at, timezone_name, offer_expires_at, private_payload_ciphertext,
                    private_payload_key_version, created_at, updated_at
             FROM booking_requests WHERE id = :id AND client_user_id = :client LIMIT 1'
        );
        $query->execute(['id' => $bookingId, 'client' => $clientUserId]);
        $booking = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)) {
            throw new DomainException('Booking request was not found.');
        }
        $payload = $this->decryptForAuthorizedRead($booking, $clientUserId, 'CLIENT');
        return [
            'booking' => self::safeBookingProjection($booking),
            'private_details' => $payload,
            'timeline' => $this->timeline($bookingId),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function companionOffers(string $companionUserId, int $limit = 50): array
    {
        self::assertLimit($limit);
        $query = $this->pdo->prepare(
            'SELECT o.id AS offer_id, o.booking_id, o.status AS offer_status, o.expires_at,
                    o.responded_at, b.status AS booking_status, b.service_code,
                    b.jurisdiction_code, b.requested_start_at, b.requested_end_at, b.timezone_name,
                    o.created_at
             FROM booking_offers o
             INNER JOIN companion_profiles p ON p.id = o.companion_profile_id
             INNER JOIN booking_requests b ON b.id = o.booking_id
             WHERE p.owner_user_id = :companion
             ORDER BY o.created_at DESC, o.id DESC LIMIT ' . $limit
        );
        $query->execute(['companion' => $companionUserId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed> */
    public function companionOfferDetail(string $companionUserId, string $offerId): array
    {
        $query = $this->pdo->prepare(
            'SELECT o.id AS offer_id, o.booking_id, o.status AS offer_status, o.expires_at,
                    o.responded_at, o.reason_code, b.status AS booking_status, b.service_code,
                    b.jurisdiction_code, b.requested_start_at, b.requested_end_at, b.timezone_name,
                    o.created_at
             FROM booking_offers o
             INNER JOIN companion_profiles p ON p.id = o.companion_profile_id
             INNER JOIN booking_requests b ON b.id = o.booking_id
             WHERE o.id = :offer AND p.owner_user_id = :companion LIMIT 1'
        );
        $query->execute(['offer' => $offerId, 'companion' => $companionUserId]);
        $offer = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($offer)) {
            throw new DomainException('Offer was not found.');
        }
        // Companion views intentionally omit client identifiers and private contact/itinerary payloads.
        return $offer;
    }

    /** @return array<string, mixed> */
    public function conciergeDetail(string $conciergeUserId, int $authLevel, string $bookingId): array
    {
        $query = $this->pdo->prepare(
            'SELECT id, client_user_id, status, service_code, jurisdiction_code, requested_start_at,
                    requested_end_at, timezone_name, offer_expires_at, private_payload_ciphertext,
                    private_payload_key_version, assigned_concierge_user_id, created_at, updated_at
             FROM booking_requests WHERE id = :id LIMIT 1'
        );
        $query->execute(['id' => $bookingId]);
        $booking = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)
            || !is_string($booking['assigned_concierge_user_id'])
            || !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])
            || !$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $booking['client_user_id']],
                $authLevel
            )) {
            throw new DomainException('Booking request was not found.');
        }
        (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant($bookingId, $conciergeUserId);
        $payload = $this->decryptForAuthorizedRead($booking, $conciergeUserId, 'CONCIERGE');
        $holdQuery = $this->pdo->prepare(
            "SELECT id, status, starts_at_utc, ends_at_utc, expires_at
             FROM booking_availability_holds
             WHERE booking_id = :booking AND status IN ('HELD', 'CONFIRMED')
             ORDER BY created_at DESC, id DESC LIMIT 1"
        );
        $holdQuery->execute(['booking' => $bookingId]);
        $hold = $holdQuery->fetch(PDO::FETCH_ASSOC);
        $completionQuery = $this->pdo->prepare(
            'SELECT id FROM booking_completion_reviews WHERE booking_id = :booking LIMIT 1'
        );
        $completionQuery->execute(['booking' => $bookingId]);
        $completionRecorded = is_string($completionQuery->fetchColumn());
        return [
            'booking' => self::safeBookingProjection($booking),
            'private_details' => $payload,
            'timeline' => $this->timeline($bookingId),
            'availability_hold' => is_array($hold) ? $hold : null,
            'completion_recorded' => $completionRecorded,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function timeline(string $bookingId): array
    {
        $query = $this->pdo->prepare(
            'SELECT sequence_number, from_state, to_state, actor_role, reason_code, occurred_at
             FROM booking_events WHERE booking_id = :booking ORDER BY sequence_number ASC'
        );
        $query->execute(['booking' => $bookingId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $booking
     *  @return array<string, string>|null
     */
    private function decryptForAuthorizedRead(array $booking, string $actorUserId, string $actorRole): ?array
    {
        if (!is_string($booking['private_payload_ciphertext'])
            || !is_string($booking['private_payload_key_version'])) {
            return null;
        }
        $plaintext = $this->cipher->decrypt(
            $booking['private_payload_ciphertext'],
            $booking['private_payload_key_version'],
            (string) $booking['id']
        );
        $decoded = json_decode($plaintext, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new DomainException('Private booking details are unavailable.');
        }
        $audit = $this->pdo->prepare(
            'INSERT INTO security_events (user_id, event_code, context_json, created_at)
             VALUES (:user, \'BOOKING_PRIVATE_PAYLOAD_READ\', :context, UTC_TIMESTAMP())'
        );
        $audit->execute([
            'user' => $actorUserId,
            'context' => json_encode([
                'booking_id' => (string) $booking['id'],
                'actor_role' => $actorRole,
            ], JSON_THROW_ON_ERROR),
        ]);
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }
        return $result;
    }

    /** @param array<string, mixed> $booking
     *  @return array<string, mixed>
     */
    private static function safeBookingProjection(array $booking): array
    {
        unset(
            $booking['client_user_id'],
            $booking['private_payload_ciphertext'],
            $booking['private_payload_key_version'],
            $booking['assigned_concierge_user_id']
        );
        return $booking;
    }

    private static function assertLimit(int $limit): void
    {
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('Booking portal page size must be between 1 and 100.');
        }
    }
}
