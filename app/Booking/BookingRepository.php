<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use PDOException;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;

final class BookingRepository
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly BookingStateMachine $stateMachine = new BookingStateMachine(),
    ) {
    }

    /**
     * Create a client-owned draft. Private details must be encrypted by the caller
     * before they are passed here; plaintext is never accepted by this repository.
     */
    public function createDraft(
        string $clientUserId,
        string $serviceCode,
        string $jurisdictionCode,
        string $timezoneName,
        string $idempotencyKey,
        ?string $encryptedPrivatePayload = null,
        ?string $keyVersion = null,
        ?string $bookingId = null,
        ?string $requestFingerprint = null,
    ): string {
        foreach ([$clientUserId, $serviceCode, $jurisdictionCode, $timezoneName, $idempotencyKey] as $value) {
            if (trim($value) === '') {
                throw new DomainException('Required booking input is missing.');
            }
        }
        if (strlen($idempotencyKey) > 200 || preg_match('/\A[A-Z0-9_-]+\z/i', $serviceCode) !== 1
            || preg_match('/\A[A-Z]{2}\z/D', $jurisdictionCode) !== 1) {
            throw new DomainException('Booking input is invalid.');
        }
        try {
            new \DateTimeZone($timezoneName);
        } catch (\Throwable) {
            throw new DomainException('Booking timezone is invalid.');
        }
        if (($encryptedPrivatePayload === null) !== ($keyVersion === null)) {
            throw new DomainException('Encrypted private payload and key version must be supplied together.');
        }
        if ($bookingId !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $bookingId) !== 1) {
            throw new DomainException('Booking identifier is invalid.');
        }
        if ($requestFingerprint !== null && preg_match('/\A[a-f0-9]{64}\z/iD', $requestFingerprint) !== 1) {
            throw new DomainException('Booking request fingerprint is invalid.');
        }

        $operationKey = hash('sha256', $idempotencyKey);
        $payloadIdentity = $requestFingerprint !== null
            ? $requestFingerprint
            : [$encryptedPrivatePayload, $keyVersion];
        $requestHash = hash('sha256', json_encode([
            $serviceCode, $jurisdictionCode, $timezoneName, $payloadIdentity,
        ], JSON_THROW_ON_ERROR));

        $this->pdo->beginTransaction();
        try {
            $existing = $this->pdo->prepare(
                'SELECT request_hash, resource_id FROM booking_idempotency
                 WHERE actor_user_id = :actor AND operation_key = :operation_key FOR UPDATE'
            );
            $existing->execute(['actor' => $clientUserId, 'operation_key' => $operationKey]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if (!hash_equals((string) $row['request_hash'], $requestHash)) {
                    throw new DomainException('Idempotency key was already used with different booking data.');
                }
                $this->pdo->commit();
                return (string) $row['resource_id'];
            }

            $this->assertActiveVerifiedClient($clientUserId);
            $this->assertIntakeRateLimit($clientUserId);
            $bookingId ??= self::uuidV4();
            $now = gmdate('Y-m-d H:i:s');
            $insert = $this->pdo->prepare(
                "INSERT INTO booking_requests
                 (id, client_user_id, status, service_code, jurisdiction_code, timezone_name,
                  private_payload_ciphertext, private_payload_key_version, created_at, updated_at)
                 VALUES (:id, :client, 'DRAFT', :service, :jurisdiction, :timezone, :payload, :key_version, :created, :updated)"
            );
            $insert->execute([
                'id' => $bookingId, 'client' => $clientUserId, 'service' => $serviceCode,
                'jurisdiction' => $jurisdictionCode, 'timezone' => $timezoneName,
                'payload' => $encryptedPrivatePayload, 'key_version' => $keyVersion,
                'created' => $now, 'updated' => $now,
            ]);

            $event = $this->pdo->prepare(
                "INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role, context_json, occurred_at)
                 VALUES (:booking, 1, NULL, 'DRAFT', :actor, 'CLIENT', JSON_OBJECT(), :occurred)"
            );
            $event->execute(['booking' => $bookingId, 'actor' => $clientUserId, 'occurred' => $now]);

            $idempotency = $this->pdo->prepare(
                'INSERT INTO booking_idempotency (actor_user_id, operation_key, request_hash, resource_id, created_at)
                 VALUES (:actor, :operation_key, :request_hash, :resource, :created)'
            );
            $idempotency->execute([
                'actor' => $clientUserId, 'operation_key' => $operationKey,
                'request_hash' => $requestHash, 'resource' => $bookingId, 'created' => $now,
            ]);
            $this->pdo->commit();
            return $bookingId;
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (($exception->errorInfo[1] ?? null) === 1062) {
                $existing = $this->pdo->prepare(
                    'SELECT request_hash, resource_id FROM booking_idempotency
                     WHERE actor_user_id = :actor AND operation_key = :operation_key LIMIT 1'
                );
                $existing->execute(['actor' => $clientUserId, 'operation_key' => $operationKey]);
                $row = $existing->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    if (!hash_equals((string) $row['request_hash'], $requestHash)) {
                        throw new DomainException('Idempotency key was already used with different booking data.', 0, $exception);
                    }
                    return (string) $row['resource_id'];
                }
            }
            throw $exception;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Apply a state transition and append its immutable event in one transaction.
     * Confirmation gate values must be obtained from live server-side services,
     * never copied from request parameters.
     *
     * @param array<string, mixed> $context
     */
    public function transition(
        string $bookingId,
        string $actorUserId,
        string $actorRole,
        string $nextState,
        array $context = [],
        int $authLevel = 1,
    ): void {
        if ($bookingId === '' || $actorUserId === '') {
            throw new DomainException('Booking actor and resource are required.');
        }
        $actorRole = strtoupper($actorRole);
        if (!in_array($actorRole, ['CLIENT', 'COMPANION', 'CONCIERGE'], true)) {
            throw new DomainException('Unsupported booking actor role.');
        }
        if (in_array($nextState, ['CONFIRMED', 'COMPLETED'], true)) {
            throw new DomainException('Confirmation and completion require their dedicated verified workflow coordinators.');
        }

        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT * FROM booking_requests WHERE id = :id FOR UPDATE');
            $query->execute(['id' => $bookingId]);
            $booking = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking)) {
                throw new DomainException('Booking request was not found.');
            }

            $this->assertActorCanAccess($booking, $actorUserId, $actorRole, $authLevel);
            $fromState = (string) $booking['status'];
            $toState = $this->stateMachine->transition($fromState, $nextState, $actorRole, $context);
            $sequenceQuery = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :booking'
            );
            $sequenceQuery->execute(['booking' => $bookingId]);
            $sequence = (int) $sequenceQuery->fetchColumn();
            $now = gmdate('Y-m-d H:i:s');

            $update = $this->pdo->prepare(
                'UPDATE booking_requests SET status = :status, updated_at = :updated,
                 submitted_at = CASE WHEN :submitted_state = "SUBMITTED" THEN :submitted_at ELSE submitted_at END,
                 confirmed_at = CASE WHEN :confirmed_state = "CONFIRMED" THEN :confirmed_at ELSE confirmed_at END,
                 cancelled_at = CASE WHEN :cancelled_state = "CANCELLED" THEN :cancelled_at ELSE cancelled_at END
                 WHERE id = :id'
            );
            $update->execute([
                'status' => $toState, 'updated' => $now,
                'submitted_state' => $toState, 'submitted_at' => $now,
                'confirmed_state' => $toState, 'confirmed_at' => $now,
                'cancelled_state' => $toState, 'cancelled_at' => $now,
                'id' => $bookingId,
            ]);

            $eventContext = [];
            foreach (['reason_code', 'policy_version', 'availability_hold_id'] as $key) {
                if (isset($context[$key]) && is_string($context[$key])) {
                    $eventContext[$key] = $context[$key];
                }
            }
            $event = $this->pdo->prepare(
                'INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role, reason_code, context_json, occurred_at)
                 VALUES (:booking, :sequence, :from_state, :to_state, :actor, :role, :reason, :context, :occurred)'
            );
            $event->execute([
                'booking' => $bookingId, 'sequence' => $sequence, 'from_state' => $fromState,
                'to_state' => $toState, 'actor' => $actorUserId, 'role' => $actorRole,
                'reason' => $eventContext['reason_code'] ?? null,
                'context' => json_encode($eventContext, JSON_THROW_ON_ERROR),
                'occurred' => $now,
            ]);
            if ($toState === 'CANCELLED') {
                $closeOffer = $this->pdo->prepare(
                    "UPDATE booking_offers SET status = 'CANCELLED'
                     WHERE booking_id = :booking AND status = 'OPEN'"
                );
                $closeOffer->execute(['booking' => $bookingId]);
            }
            if ($toState === 'CANCELLED') {
                $releaseHolds = $this->pdo->prepare(
                    "UPDATE booking_availability_holds
                     SET status = 'RELEASED'
                     WHERE booking_id = :booking AND status IN ('HELD', 'CONFIRMED')"
                );
                $releaseHolds->execute(['booking' => $bookingId]);
            }
            $this->enqueueStatusNotifications($booking, $bookingId, $sequence, $toState, $now);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string, mixed> $booking */
    private function enqueueStatusNotifications(array $booking, string $bookingId, int $sequence, string $state, string $now): void
    {
        $clientTemplate = $state === 'EXPIRED' ? 'booking.offer_expired' : 'booking.status_updated';
        $insert = $this->pdo->prepare(
            "INSERT INTO booking_notification_outbox
             (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
              status, attempts, available_at, created_at)
             VALUES (:booking, :sequence, :recipient, 'EMAIL', :template, JSON_OBJECT(),
                     'PENDING', 0, :available, :created)"
        );
        $insert->execute([
            'booking' => $bookingId, 'sequence' => $sequence,
            'recipient' => $booking['client_user_id'], 'template' => $clientTemplate,
            'available' => $now, 'created' => $now,
        ]);

        if (!is_string($booking['companion_profile_id'] ?? null)) {
            return;
        }
        $owner = $this->pdo->prepare('SELECT owner_user_id FROM companion_profiles WHERE id = :id LIMIT 1');
        $owner->execute(['id' => $booking['companion_profile_id']]);
        $companionUserId = $owner->fetchColumn();
        if (!is_string($companionUserId) || $companionUserId === ''
            || hash_equals((string) $booking['client_user_id'], $companionUserId)) {
            return;
        }

        $companionTemplate = match ($state) {
            'OFFERED' => 'booking.offer_available',
            'EXPIRED' => 'booking.offer_expired',
            default => 'booking.status_updated',
        };
        $insert->execute([
            'booking' => $bookingId, 'sequence' => $sequence,
            'recipient' => $companionUserId, 'template' => $companionTemplate,
            'available' => $now, 'created' => $now,
        ]);
    }

    /** @param array<string, mixed> $booking */
    private function assertActorCanAccess(array $booking, string $actorUserId, string $actorRole, int $authLevel): void
    {
        if ($actorRole === 'CLIENT' && hash_equals((string) $booking['client_user_id'], $actorUserId)) {
            $this->assertActiveVerifiedClient($actorUserId);
            return;
        }
        if ($actorRole === 'COMPANION' && is_string($booking['companion_profile_id'])) {
            $owner = $this->pdo->prepare('SELECT owner_user_id FROM companion_profiles WHERE id = :id LIMIT 1');
            $owner->execute(['id' => $booking['companion_profile_id']]);
            $ownerId = $owner->fetchColumn();
            if (is_string($ownerId) && hash_equals($ownerId, $actorUserId)) {
                return;
            }
        }
        if ($actorRole === 'CONCIERGE'
            && is_string($booking['assigned_concierge_user_id'])
            && hash_equals($actorUserId, $booking['assigned_concierge_user_id'])
            && $this->authorization->allows(
                $actorUserId,
                'booking.manage',
                ['owner_id' => (string) $booking['client_user_id']],
                $authLevel
            )) {
            return;
        }
        throw new DomainException('Actor is not authorized for this booking request.');
    }

    private function assertActiveVerifiedClient(string $userId): void
    {
        $query = $this->pdo->prepare(
            "SELECT 1 FROM users WHERE id = :id AND status = 'ACTIVE' AND email_verified_at IS NOT NULL LIMIT 1 FOR UPDATE"
        );
        $query->execute(['id' => $userId]);
        if ($query->fetchColumn() === false) {
            throw new DomainException('An active verified account is required.');
        }
    }

    private function assertIntakeRateLimit(string $userId): void
    {
        $query = $this->pdo->prepare(
            'SELECT COUNT(*) FROM booking_idempotency
             WHERE actor_user_id = :user
               AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)'
        );
        $query->execute(['user' => $userId]);
        if ((int) $query->fetchColumn() >= 10) {
            throw new DomainException('Private enquiry rate limit reached. Please try again later.');
        }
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
