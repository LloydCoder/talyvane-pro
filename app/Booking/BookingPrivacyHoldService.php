<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class BookingPrivacyHoldService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function place(string $sessionToken, string $bookingId, string $reasonCode, ?int $now = null): void
    {
        $this->change($sessionToken, $bookingId, 'PLACED', $reasonCode, $now);
    }

    public function release(string $sessionToken, string $bookingId, string $reasonCode, ?int $now = null): void
    {
        $this->change($sessionToken, $bookingId, 'RELEASED', $reasonCode, $now);
    }

    private function change(
        string $sessionToken,
        string $bookingId,
        string $eventType,
        string $reasonCode,
        ?int $now,
    ): void {
        $now ??= time();
        if ($bookingId === '' || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            throw new DomainException('A booking and valid privacy-hold reason code are required.');
        }
        $this->pdo->beginTransaction();
        try {
            $identity = $this->sessions->authenticate($sessionToken, $now);
            if ($identity === null) {
                $this->pdo->commit();
                throw new DomainException('An authorized MFA-authenticated privacy administrator is required.');
            }
            // Lock and revalidate the exact session row. authenticate() performs a read,
            // so without this lock a concurrent revocation could race the hold mutation.
            $sessionLock = $this->pdo->prepare(
                'SELECT revoked_at, expires_at FROM auth_sessions WHERE id = :id FOR UPDATE'
            );
            $sessionLock->execute(['id' => $identity->sessionId]);
            $sessionState = $sessionLock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($sessionState) || $sessionState['revoked_at'] !== null
                || strtotime((string) $sessionState['expires_at'] . ' UTC') <= $now) {
                throw new DomainException('The authenticated session is no longer active.');
            }

            if ($identity->authLevel < 2
                || !$this->authorization->allows(
                    $identity->userId,
                    'booking.privacy.manage',
                    ['booking_id' => $bookingId],
                    $identity->authLevel
                )) {
                throw new DomainException('An authorized MFA-authenticated privacy administrator is required.');
            }

            $query = $this->pdo->prepare(
                'SELECT privacy_hold_at FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $query->execute(['id' => $bookingId]);
            $current = $query->fetchColumn();
            if ($current === false) {
                throw new DomainException('Booking record was not found.');
            }
            if ($eventType === 'PLACED' && $current !== null) {
                throw new DomainException('A privacy hold is already active.');
            }
            if ($eventType === 'RELEASED' && $current === null) {
                throw new DomainException('No active privacy hold exists.');
            }

            $timestamp = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                'UPDATE booking_requests SET privacy_hold_at = :held WHERE id = :id'
            );
            $update->execute([
                'held' => $eventType === 'PLACED' ? $timestamp : null,
                'id' => $bookingId,
            ]);
            $sequenceQuery = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1
                 FROM booking_privacy_hold_events WHERE booking_id = :booking'
            );
            $sequenceQuery->execute(['booking' => $bookingId]);
            $event = $this->pdo->prepare(
                'INSERT INTO booking_privacy_hold_events
                 (id, booking_id, sequence_number, actor_user_id, event_type, reason_code, occurred_at)
                 VALUES (:id, :booking, :sequence, :actor, :type, :reason, :occurred)'
            );
            $event->execute([
                'id' => self::uuidV4(),
                'booking' => $bookingId,
                'sequence' => (int) $sequenceQuery->fetchColumn(),
                'actor' => $identity->userId,
                'type' => $eventType,
                'reason' => $reasonCode,
                'occurred' => $timestamp,
            ]);
            $audit = $this->pdo->prepare(
                'INSERT INTO security_events (user_id, event_code, context_json, created_at)
                 VALUES (:user, :event, :context, :created)'
            );
            $audit->execute([
                'user' => $identity->userId,
                'event' => 'BOOKING_PRIVACY_HOLD_' . $eventType,
                'context' => json_encode([
                    'booking_id' => $bookingId,
                    'reason_code' => $reasonCode,
                ], JSON_THROW_ON_ERROR),
                'created' => $timestamp,
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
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
