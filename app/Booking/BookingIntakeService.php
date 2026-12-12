<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use PDOException;
use Throwable;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class BookingIntakeService
{
    private const PRIVATE_FIELDS = [
        'contact_name',
        'contact_email',
        'contact_phone',
        'meeting_address',
        'itinerary',
        'special_requirements',
        'clarification_response',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly BookingRepository $bookings,
        private readonly PrivatePayloadCipher $cipher,
        private readonly BookingStateMachine $stateMachine = new BookingStateMachine(),
    ) {
    }

    public function createDraft(
        string $sessionToken,
        string $serviceCode,
        string $jurisdictionCode,
        string $timezoneName,
        string $idempotencyKey,
        ?string $privatePayloadJson,
    ): string {
        $identity = $this->sessions->authenticate($sessionToken);
        if ($identity === null || $idempotencyKey === '' || strlen($idempotencyKey) > 200) {
            throw new DomainException('An authenticated client and idempotency key are required.');
        }

        $clientRole = $this->pdo->prepare(
            "SELECT 1 FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :user AND r.role_slug = 'client' AND r.is_active = 1
             LIMIT 1"
        );
        $clientRole->execute(['user' => $identity->userId]);
        if ($clientRole->fetchColumn() === false) {
            throw new DomainException('Only an authenticated client can create a booking enquiry.');
        }

        $jurisdictionCode = strtoupper(trim($jurisdictionCode));
        $bookingPolicy = (new JurisdictionPolicyService($this->pdo))->evaluate($jurisdictionCode, 'BOOKING');
        if ($bookingPolicy['allowed'] !== true) {
            throw new DomainException('Booking intake is unavailable without a current exact-jurisdiction BOOKING approval.');
        }

        $canonicalPayload = $this->canonicalizePrivatePayload($privatePayloadJson);
        $bookingId = self::uuidV4();
        $encrypted = $canonicalPayload === null
            ? null
            : $this->cipher->encrypt($canonicalPayload, $bookingId);
        $fingerprint = $this->cipher->fingerprint($canonicalPayload ?? '');

        return $this->bookings->createDraft(
            $identity->userId,
            $serviceCode,
            strtoupper($jurisdictionCode),
            $timezoneName,
            $idempotencyKey,
            $encrypted['ciphertext'] ?? null,
            $encrypted['key_version'] ?? null,
            $bookingId,
            $fingerprint
        );
    }

    public function appendClarification(
        string $sessionToken,
        string $bookingId,
        string $idempotencyKey,
        ?string $privatePayloadJson,
    ): void {
        $identity = $this->sessions->authenticate($sessionToken);
        if ($identity === null || $idempotencyKey === '' || strlen($idempotencyKey) > 200
            || preg_match('/\A[A-Z0-9_-]+\z/iD', $idempotencyKey) !== 1) {
            throw new DomainException('An authenticated client and valid idempotency key are required.');
        }
        $incoming = $this->canonicalizePrivatePayload($privatePayloadJson);
        if ($incoming === null) {
            throw new DomainException('Clarification details are required.');
        }
        $role = $this->pdo->prepare(
            "SELECT 1 FROM user_roles ur
             INNER JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = :user AND r.role_slug = 'client' AND r.is_active = 1 LIMIT 1"
        );
        $role->execute(['user' => $identity->userId]);
        if ($role->fetchColumn() === false) {
            throw new DomainException('Only an authenticated client may submit clarification details.');
        }

        $operationKey = hash('sha256', 'clarification:' . $idempotencyKey);
        $requestHash = hash('sha256', $bookingId . '|' . $this->cipher->fingerprint($incoming));
        $this->pdo->beginTransaction();
        try {
            $bookingQuery = $this->pdo->prepare(
                'SELECT id, client_user_id, status, private_payload_ciphertext,
                        private_payload_key_version, assigned_concierge_user_id
                 FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || !hash_equals((string) $booking['client_user_id'], $identity->userId)) {
                throw new DomainException('Booking request is unavailable for clarification.');
            }

            // Lock the booking first so same-booking clarification retries serialize
            // without taking competing gap locks on a not-yet-created idempotency row.
            $existing = $this->pdo->prepare(
                'SELECT request_hash, resource_id FROM booking_idempotency
                 WHERE actor_user_id = :actor AND operation_key = :operation FOR UPDATE'
            );
            $existing->execute(['actor' => $identity->userId, 'operation' => $operationKey]);
            $prior = $existing->fetch(PDO::FETCH_ASSOC);
            if (is_array($prior)) {
                if (!hash_equals((string) $prior['request_hash'], $requestHash)
                    || !hash_equals((string) $prior['resource_id'], $bookingId)) {
                    throw new DomainException('Clarification idempotency key was already used with different request data.');
                }
                $this->pdo->commit();
                return;
            }
            if ($booking['status'] !== 'NEEDS_INFORMATION') {
                throw new DomainException('Booking request is unavailable for clarification.');
            }
            $this->stateMachine->transition('NEEDS_INFORMATION', 'TRIAGED', 'CLIENT');

            $previous = [];
            if (is_string($booking['private_payload_ciphertext'])
                && is_string($booking['private_payload_key_version'])) {
                $plaintext = $this->cipher->decrypt(
                    $booking['private_payload_ciphertext'],
                    $booking['private_payload_key_version'],
                    $bookingId
                );
                $decoded = json_decode($plaintext, true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($decoded)) {
                    throw new DomainException('Stored private booking details are invalid.');
                }
                $previous = $decoded;
            }
            $merged = array_merge($previous, json_decode($incoming, true, 8, JSON_THROW_ON_ERROR));
            ksort($merged, SORT_STRING);
            $canonical = json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $encrypted = $this->cipher->encrypt($canonical, $bookingId);
            $now = gmdate('Y-m-d H:i:s');
            $update = $this->pdo->prepare(
                "UPDATE booking_requests
                 SET status = 'TRIAGED', private_payload_ciphertext = :ciphertext,
                     private_payload_key_version = :key_version, updated_at = :updated
                 WHERE id = :id AND status = 'NEEDS_INFORMATION'"
            );
            $update->execute([
                'ciphertext' => $encrypted['ciphertext'], 'key_version' => $encrypted['key_version'],
                'updated' => $now, 'id' => $bookingId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Booking state changed while submitting clarification.');
            }

            $sequenceQuery = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1 FROM booking_events WHERE booking_id = :booking'
            );
            $sequenceQuery->execute(['booking' => $bookingId]);
            $sequence = (int) $sequenceQuery->fetchColumn();
            $event = $this->pdo->prepare(
                'INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role,
                  reason_code, context_json, occurred_at)
                 VALUES (:booking, :sequence, \'NEEDS_INFORMATION\', \'TRIAGED\', :actor, \'CLIENT\',
                         \'INFORMATION_SUBMITTED\', :context, :occurred)'
            );
            $fieldNames = array_keys(json_decode($incoming, true, 8, JSON_THROW_ON_ERROR));
            $event->execute([
                'booking' => $bookingId, 'sequence' => $sequence,
                'actor' => $identity->userId,
                'context' => json_encode(['field_names' => $fieldNames], JSON_THROW_ON_ERROR),
                'occurred' => $now,
            ]);

            if (is_string($booking['assigned_concierge_user_id'])
                && $booking['assigned_concierge_user_id'] !== '') {
                $notify = $this->pdo->prepare(
                    "INSERT INTO booking_notification_outbox
                     (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
                      status, attempts, available_at, created_at)
                     VALUES (:booking, :sequence, :recipient, 'EMAIL', 'booking.status_updated', JSON_OBJECT(),
                             'PENDING', 0, :available, :created)"
                );
                $notify->execute([
                    'booking' => $bookingId, 'sequence' => $sequence,
                    'recipient' => $booking['assigned_concierge_user_id'], 'available' => $now, 'created' => $now,
                ]);
            }

            $saveIdempotency = $this->pdo->prepare(
                'INSERT INTO booking_idempotency (actor_user_id, operation_key, request_hash, resource_id, created_at)
                 VALUES (:actor, :operation, :hash, :resource, :created)'
            );
            $saveIdempotency->execute([
                'actor' => $identity->userId, 'operation' => $operationKey, 'hash' => $requestHash,
                'resource' => $bookingId, 'created' => $now,
            ]);
            $this->pdo->commit();
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if (($exception->errorInfo[1] ?? null) === 1062) {
                $retry = $this->pdo->prepare(
                    'SELECT request_hash, resource_id FROM booking_idempotency
                     WHERE actor_user_id = :actor AND operation_key = :operation LIMIT 1'
                );
                $retry->execute(['actor' => $identity->userId, 'operation' => $operationKey]);
                $row = $retry->fetch(PDO::FETCH_ASSOC);
                if (is_array($row) && hash_equals((string) $row['request_hash'], $requestHash)
                    && hash_equals((string) $row['resource_id'], $bookingId)) {
                    return;
                }
                throw new DomainException('Clarification idempotency conflict.', 0, $exception);
            }
            throw $exception;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function canonicalizePrivatePayload(?string $payload): ?string
    {
        if ($payload === null || trim($payload) === '') {
            return null;
        }
        if (strlen($payload) > 16384) {
            throw new DomainException('Private booking details exceed the permitted size.');
        }

        try {
            $decoded = json_decode($payload, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('Private booking details must be valid JSON.');
        }
        if (!$decoded instanceof \stdClass) {
            throw new DomainException('Private booking details must be a JSON object.');
        }

        $fields = get_object_vars($decoded);
        foreach ($fields as $key => $value) {
            if (!in_array($key, self::PRIVATE_FIELDS, true)
                || !is_string($value) || strlen($value) > 4096) {
                throw new DomainException('Private booking details contain an unsupported field or value.');
            }
        }

        ksort($fields, SORT_STRING);
        return json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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
