<?php

declare(strict_types=1);

namespace Talyvane\Identity\Mfa;

use PDO;
use RuntimeException;
use Throwable;

final class MfaService
{
    private string $encryptionKey;

    public function __construct(private readonly PDO $pdo, string $applicationKey)
    {
        if (preg_match('/\A[a-f0-9]{64}\z/iD', $applicationKey) !== 1 || !extension_loaded('openssl')) {
            throw new RuntimeException('A valid application key and OpenSSL are required for MFA secrets.');
        }
        $this->encryptionKey = hash('sha256', hex2bin($applicationKey), true);
    }

    public function beginTotpEnrollment(string $userId): array
    {
        $secret = Totp::generateSecret();
        $methodId = self::uuid();
        $statement = $this->pdo->prepare(
            "INSERT INTO mfa_methods (id, user_id, method_type, secret_ciphertext, status, created_at)
             VALUES (:id, :user_id, 'TOTP', :secret, 'PENDING', UTC_TIMESTAMP())"
        );
        $statement->execute([
            'id' => $methodId,
            'user_id' => $userId,
            'secret' => $this->encrypt($secret),
        ]);

        return ['method_id' => $methodId, 'secret' => $secret];
    }

    /** @return list<string> */
    public function confirmTotpEnrollment(string $userId, string $methodId, string $code, ?int $now = null): array
    {
        $now ??= time();
        $query = $this->pdo->prepare(
            "SELECT secret_ciphertext FROM mfa_methods
             WHERE id = :id AND user_id = :user_id AND method_type = 'TOTP' AND status = 'PENDING' LIMIT 1"
        );
        $query->execute(['id' => $methodId, 'user_id' => $userId]);
        $ciphertext = $query->fetchColumn();
        if (!is_string($ciphertext)) {
            return [];
        }

        $secret = $this->decrypt($ciphertext);
        $step = Totp::verify($secret, $code, $now);
        if ($step === null) {
            return [];
        }

        $this->pdo->beginTransaction();
        try {
            $update = $this->pdo->prepare(
                "UPDATE mfa_methods SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), last_used_step = :step
                 WHERE id = :id AND user_id = :user_id AND status = 'PENDING'"
            );
            $update->execute(['step' => $step, 'id' => $methodId, 'user_id' => $userId]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return [];
            }

            $codes = [];
            $insert = $this->pdo->prepare(
                'INSERT INTO mfa_recovery_codes (id, user_id, code_hash, created_at)
                 VALUES (:id, :user_id, :code_hash, UTC_TIMESTAMP())'
            );
            for ($index = 0; $index < 10; ++$index) {
                $codeValue = bin2hex(random_bytes(10));
                $codes[] = $codeValue;
                $insert->execute([
                    'id' => self::uuid(),
                    'user_id' => $userId,
                    'code_hash' => hash('sha256', $codeValue),
                ]);
            }

            $this->pdo->commit();
            return $codes;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function verifyTotp(string $userId, string $code, ?int $now = null): bool
    {
        $now ??= time();
        $query = $this->pdo->prepare(
            "SELECT id, secret_ciphertext, last_used_step FROM mfa_methods
             WHERE user_id = :user_id AND method_type = 'TOTP' AND status = 'ACTIVE'"
        );
        $query->execute(['user_id' => $userId]);

        foreach ($query->fetchAll() as $row) {
            $secret = $this->decrypt((string) $row['secret_ciphertext']);
            $step = Totp::verify($secret, $code, $now);
            if ($step === null || ($row['last_used_step'] !== null && $step <= (int) $row['last_used_step'])) {
                continue;
            }

            $update = $this->pdo->prepare(
                'UPDATE mfa_methods SET last_used_step = :step
                 WHERE id = :id AND status = :active
                   AND (last_used_step IS NULL OR last_used_step < :previous_step)'
            );
            $update->execute([
                'step' => $step,
                'id' => $row['id'],
                'active' => 'ACTIVE',
                'previous_step' => $step,
            ]);
            if ($update->rowCount() === 1) {
                return true;
            }
        }

        return false;
    }

    public function consumeRecoveryCode(string $userId, string $code, ?int $now = null): bool
    {
        if (preg_match('/\A[a-f0-9]{20}\z/iD', $code) !== 1) {
            return false;
        }
        $statement = $this->pdo->prepare(
            'UPDATE mfa_recovery_codes SET used_at = :used_at
             WHERE user_id = :user_id AND code_hash = :code_hash AND used_at IS NULL'
        );
        $statement->execute([
            'used_at' => gmdate('Y-m-d H:i:s', $now ?? time()),
            'user_id' => $userId,
            'code_hash' => hash('sha256', strtolower($code)),
        ]);

        return $statement->rowCount() === 1;
    }

    public function hasActiveMfa(string $userId): bool
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM mfa_methods WHERE user_id = :user_id AND status = 'ACTIVE'");
        $statement->execute(['user_id' => $userId]);
        return (int) $statement->fetchColumn() > 0;
    }

    private function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag);
        if (!is_string($ciphertext)) {
            throw new RuntimeException('Unable to protect MFA secret.');
        }

        return base64_encode($nonce . $tag . $ciphertext);
    }

    private function decrypt(string $encoded): string
    {
        $payload = base64_decode($encoded, true);
        if (!is_string($payload) || strlen($payload) < 29) {
            throw new RuntimeException('Stored MFA secret is invalid.');
        }

        $nonce = substr($payload, 0, 12);
        $tag = substr($payload, 12, 16);
        $ciphertext = substr($payload, 28);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag);
        if (!is_string($plaintext)) {
            throw new RuntimeException('Stored MFA secret could not be decrypted.');
        }

        return $plaintext;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
