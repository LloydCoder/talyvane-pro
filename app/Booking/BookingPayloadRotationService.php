<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;
use PDO;
use Throwable;

final class BookingPayloadRotationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly PrivatePayloadCipher $cipher,
        private readonly string $activeKeyVersion,
    ) {
        if (preg_match('/\\A[a-zA-Z0-9._-]{1,32}\\z/D', $activeKeyVersion) !== 1) {
            throw new DomainException('Active booking payload key version is invalid.');
        }
    }

    public function rotateDue(int $limit = 50): int
    {
        if ($limit < 1 || $limit > 500) {
            throw new DomainException('Payload rotation batch must be between 1 and 500.');
        }
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                'SELECT id FROM booking_requests
                 WHERE private_payload_ciphertext IS NOT NULL
                   AND private_payload_purged_at IS NULL
                   AND private_payload_key_version <> :active
                 ORDER BY created_at, id LIMIT ' . $limit . ' FOR UPDATE SKIP LOCKED'
            );
            $query->execute(['active' => $this->activeKeyVersion]);
            $ids = $query->fetchAll(PDO::FETCH_COLUMN);
            $count = 0;
            foreach ($ids as $bookingId) {
                if (!is_string($bookingId)) {
                    continue;
                }
                $lock = $this->pdo->prepare(
                    'SELECT private_payload_ciphertext, private_payload_key_version
                     FROM booking_requests WHERE id = :id FOR UPDATE'
                );
                $lock->execute(['id' => $bookingId]);
                $row = $lock->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row) || !is_string($row['private_payload_ciphertext'])
                    || !is_string($row['private_payload_key_version'])
                    || $row['private_payload_key_version'] === $this->activeKeyVersion) {
                    continue;
                }
                $oldVersion = $row['private_payload_key_version'];
                $plaintext = $this->cipher->decrypt(
                    $row['private_payload_ciphertext'],
                    $oldVersion,
                    $bookingId
                );
                $encrypted = $this->cipher->encrypt($plaintext, $bookingId);
                $update = $this->pdo->prepare(
                    'UPDATE booking_requests
                     SET private_payload_ciphertext = :ciphertext, private_payload_key_version = :version,
                         updated_at = UTC_TIMESTAMP()
                     WHERE id = :id AND private_payload_key_version = :old_version
                       AND private_payload_purged_at IS NULL'
                );
                $update->execute([
                    'ciphertext' => $encrypted['ciphertext'],
                    'version' => $encrypted['key_version'],
                    'id' => $bookingId,
                    'old_version' => $oldVersion,
                ]);
                if ($update->rowCount() !== 1) {
                    continue;
                }
                $audit = $this->pdo->prepare(
                    "INSERT INTO security_events (user_id, event_code, context_json, created_at)
                     VALUES (NULL, 'BOOKING_PRIVATE_PAYLOAD_KEY_ROTATED', :context, UTC_TIMESTAMP())"
                );
                $audit->execute([
                    'context' => json_encode([
                        'booking_id' => $bookingId,
                        'from_key_version' => $oldVersion,
                        'to_key_version' => $this->activeKeyVersion,
                    ], JSON_THROW_ON_ERROR),
                ]);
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
}
