<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;

final class BookingPrivacyRetentionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $retentionDays,
    ) {
        if ($retentionDays < 1 || $retentionDays > 3650) {
            throw new DomainException('Private booking retention must be configured between 1 and 3650 days.');
        }
    }

    public function purgeDue(int $limit = 50): int
    {
        if ($limit < 1 || $limit > 500) {
            throw new DomainException('Private payload retention batch must be between 1 and 500.');
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        $savepoint = 'booking_retention_' . bin2hex(random_bytes(4));
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $query = $this->pdo->query(
                "SELECT id FROM booking_requests
                 WHERE private_payload_ciphertext IS NOT NULL
                   AND private_payload_purged_at IS NULL
                   AND privacy_hold_at IS NULL
                   AND status IN ('COMPLETED', 'CANCELLED', 'DECLINED', 'EXPIRED')
                   AND COALESCE(requested_end_at, created_at) <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$this->retentionDays} DAY)
                 ORDER BY created_at, id LIMIT {$limit} FOR UPDATE SKIP LOCKED"
            );
            $ids = $query->fetchAll(PDO::FETCH_COLUMN);
            $count = 0;
            foreach ($ids as $bookingId) {
                if (is_string($bookingId) && $this->purgeLockedBooking($bookingId, 'RETENTION_POLICY')) {
                    ++$count;
                }
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $count;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            } elseif (!$ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    /** Purges private payloads for an erasure request, while respecting an active legal hold. */
    public function purgeForUser(string $userId): int
    {
        if ($userId === '') {
            throw new DomainException('A user identity is required for private-data erasure.');
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        $savepoint = 'booking_erasure_' . bin2hex(random_bytes(4));
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $query = $this->pdo->prepare(
                "SELECT id FROM booking_requests
                 WHERE client_user_id = :user AND private_payload_ciphertext IS NOT NULL
                   AND private_payload_purged_at IS NULL AND privacy_hold_at IS NULL
                   AND status IN ('COMPLETED', 'CANCELLED', 'DECLINED', 'EXPIRED')
                   AND (requested_end_at IS NULL OR requested_end_at <= UTC_TIMESTAMP())
                 ORDER BY created_at, id"
            );
            $query->execute(['user' => $userId]);
            $ids = $query->fetchAll(PDO::FETCH_COLUMN);
            $count = 0;
            foreach ($ids as $bookingId) {
                if (is_string($bookingId) && $this->purgeLockedBooking($bookingId, 'ERASURE_REQUEST')) {
                    ++$count;
                }
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $count;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            } elseif (!$ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    private function purgeLockedBooking(string $bookingId, string $reason): bool
    {
        $lock = $this->pdo->prepare(
            'SELECT id, private_payload_ciphertext, privacy_hold_at, status, requested_end_at, created_at
             FROM booking_requests WHERE id = :id FOR UPDATE'
        );
        $lock->execute(['id' => $bookingId]);
        $booking = $lock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking) || $booking['private_payload_ciphertext'] === null
            || $booking['privacy_hold_at'] !== null
            || !in_array($booking['status'], ['COMPLETED', 'CANCELLED', 'DECLINED', 'EXPIRED'], true)
            || ($booking['requested_end_at'] !== null
                && strtotime((string) $booking['requested_end_at'] . ' UTC') > time())) {
            return false;
        }

        $update = $this->pdo->prepare(
            'UPDATE booking_requests
             SET private_payload_ciphertext = NULL, private_payload_key_version = NULL,
                 private_payload_purged_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
             WHERE id = :id AND private_payload_ciphertext IS NOT NULL AND privacy_hold_at IS NULL'
        );
        $update->execute(['id' => $bookingId]);
        if ($update->rowCount() !== 1) {
            return false;
        }
        $audit = $this->pdo->prepare(
            "INSERT INTO security_events (user_id, event_code, context_json, created_at)
             VALUES (NULL, 'BOOKING_PRIVATE_PAYLOAD_PURGED', :context, UTC_TIMESTAMP())"
        );
        $audit->execute([
            'context' => json_encode(['booking_id' => $bookingId, 'reason' => $reason], JSON_THROW_ON_ERROR),
        ]);
        return true;
    }
}
