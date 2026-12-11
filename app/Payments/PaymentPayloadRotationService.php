<?php

declare(strict_types=1);

namespace Talyvane\Payments;

use DomainException;
use PDO;
use Throwable;
use Talyvane\Payments\PaymentPayloadCipher;

final class PaymentPayloadRotationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly PaymentPayloadCipher $cipher,
        private readonly string $activeKeyVersion,
    ) {
        if (preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $activeKeyVersion) !== 1
            || $cipher->activeKeyVersion() !== $activeKeyVersion) {
            throw new DomainException('Active payment payload key version is invalid.');
        }
    }

    public function rotateDue(int $limit = 50): int
    {
        if ($limit < 1 || $limit > 500) {
            throw new DomainException('Payment payload rotation batch must be between 1 and 500.');
        }
        $this->pdo->beginTransaction();
        try {
            $count = $this->rotateTable('private_payment_instructions', 'instruction_ciphertext', 'id', 'instruction', $limit);
            $count += $this->rotateTable('payment_receipt_submissions', 'reference_ciphertext', 'id', 'receipt', $limit);
            $this->pdo->commit();
            return $count;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function rotateTable(string $table, string $cipherColumn, string $idColumn, string $purpose, int $limit): int
    {
        $query = $this->pdo->prepare(
            'SELECT id FROM ' . $table . ' WHERE ' . $cipherColumn . ' IS NOT NULL
             AND key_version <> :active ORDER BY created_at, id LIMIT ' . $limit . ' FOR UPDATE SKIP LOCKED'
        );
        $query->execute(['active' => $this->activeKeyVersion]);
        $ids = $query->fetchAll(PDO::FETCH_COLUMN);
        $count = 0;
        foreach ($ids as $id) {
            if (!is_string($id)) continue;
            $lock = $this->pdo->prepare(
                'SELECT booking_id, ' . $cipherColumn . ' AS payload, key_version
                 FROM ' . $table . ' WHERE ' . $idColumn . ' = :id FOR UPDATE'
            );
            $lock->execute(['id' => $id]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !is_string($row['payload']) || !is_string($row['key_version'])
                || $row['key_version'] === $this->activeKeyVersion) {
                continue;
            }
            $oldVersion = $row['key_version'];
            $bookingId = (string) $row['booking_id'];
            $plaintext = $this->cipher->decrypt($row['payload'], $oldVersion, $bookingId, $id, $purpose);
            $encrypted = $this->cipher->encrypt($plaintext, $bookingId, $id, $purpose);
            $update = $this->pdo->prepare(
                'UPDATE ' . $table . ' SET ' . $cipherColumn . ' = :ciphertext, key_version = :version
                 WHERE id = :id AND key_version = :old_version'
            );
            $update->execute([
                'ciphertext' => $encrypted['ciphertext'], 'version' => $encrypted['key_version'],
                'id' => $id, 'old_version' => $oldVersion,
            ]);
            if ($update->rowCount() !== 1) continue;
            $audit = $this->pdo->prepare(
                "INSERT INTO payment_coordination_audit
                 (actor_user_id, booking_id, instruction_id, event_code, metadata_json, occurred_at)
                 VALUES (NULL, :booking, :instruction, 'PAYLOAD_KEY_ROTATED', :metadata, UTC_TIMESTAMP())"
            );
            $instructionId = $table === 'private_payment_instructions' ? $id : null;
            if ($table === 'payment_receipt_submissions') {
                $receiptQuery = $this->pdo->prepare('SELECT instruction_id FROM payment_receipt_submissions WHERE id = :id');
                $receiptQuery->execute(['id' => $id]);
                $instructionId = $receiptQuery->fetchColumn() ?: null;
            }
            $audit->execute([
                'booking' => $bookingId, 'instruction' => $instructionId,
                'metadata' => json_encode([
                    'table' => $table, 'record_id' => $id,
                    'from_key_version' => $oldVersion, 'to_key_version' => $this->activeKeyVersion,
                ], JSON_THROW_ON_ERROR),
            ]);
            ++$count;
        }
        return $count;
    }
}
