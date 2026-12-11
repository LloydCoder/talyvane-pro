<?php

declare(strict_types=1);

namespace Talyvane\Identity\Mfa;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Identity\Session\SessionService;

final class MfaService
{
    private string $encryptionKey;

    public function __construct(
        private readonly PDO $pdo,
        string $applicationKey,
        private readonly SessionService $sessions,
    )
    {
        if (preg_match('/\A[a-f0-9]{64}\z/iD', $applicationKey) !== 1 || !extension_loaded('openssl')) {
            throw new RuntimeException('A valid application key and OpenSSL are required for MFA secrets.');
        }
        $this->encryptionKey = hash_hkdf('sha256', hex2bin($applicationKey), 32, 'talyvane.mfa.totp.encryption.v1');
    }

    public function beginTotpEnrollment(string $userId, ?int $now = null): array
    {
        $now ??= time();
        $secret = Totp::generateSecret();
        $methodId = self::uuid();
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->prepare("SELECT id FROM users WHERE id = :user_id AND status = 'ACTIVE' FOR UPDATE");
            $lock->execute(['user_id' => $userId]);
            if (!is_string($lock->fetchColumn())) {
                throw new RuntimeException('An active account is required to enrol MFA.');
            }

            $count = $this->pdo->prepare(
                "SELECT
                    SUM(status = 'ACTIVE') AS active_count,
                    SUM(status = 'PENDING' AND expires_at > :now) AS pending_count
                 FROM mfa_methods WHERE user_id = :user_id"
            );
            $count->execute(['now' => gmdate('Y-m-d H:i:s', $now), 'user_id' => $userId]);
            $state = $count->fetch();
            if (!is_array($state) || (int) $state['active_count'] >= 5 || (int) $state['pending_count'] >= 1) {
                throw new RuntimeException('MFA enrollment limit reached or an enrollment is already pending.');
            }

            $statement = $this->pdo->prepare(
                "INSERT INTO mfa_methods (id, user_id, method_type, secret_ciphertext, status, attempts, expires_at, created_at)
                 VALUES (:id, :user_id, 'TOTP', :secret, 'PENDING', 0, :expires_at, :created_at)"
            );
            $statement->execute([
                'id' => $methodId,
                'user_id' => $userId,
                'secret' => $this->encrypt($secret, $userId, $methodId),
                'expires_at' => gmdate('Y-m-d H:i:s', $now + 900),
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        return ['method_id' => $methodId, 'secret' => $secret, 'expires_at' => $now + 900];
    }

    /** @return list<string> */
    public function confirmTotpEnrollment(string $userId, string $methodId, string $code, ?int $now = null): array
    {
        $now ??= time();
        $query = $this->pdo->prepare(
            "SELECT secret_ciphertext, attempts FROM mfa_methods
             WHERE id = :id AND user_id = :user_id AND method_type = 'TOTP'
               AND status = 'PENDING' AND attempts < 5 AND expires_at > :now LIMIT 1"
        );
        $query->execute([
            'id' => $methodId,
            'user_id' => $userId,
            'now' => gmdate('Y-m-d H:i:s', $now),
        ]);
        $row = $query->fetch();
        if (!is_array($row)) {
            return [];
        }

        $secret = $this->decrypt((string) $row['secret_ciphertext'], $userId, $methodId);
        $step = Totp::verify($secret, $code, $now);
        if ($step === null) {
            $failed = $this->pdo->prepare(
                "UPDATE mfa_methods SET attempts = attempts + 1,
                 status = IF(attempts + 1 >= 5, 'EXPIRED', status)
                 WHERE id = :id AND user_id = :user_id AND status = 'PENDING' AND attempts < 5"
            );
            $failed->execute(['id' => $methodId, 'user_id' => $userId]);
            return [];
        }

        $this->pdo->beginTransaction();
        try {
            $update = $this->pdo->prepare(
                "UPDATE mfa_methods SET status = 'ACTIVE', confirmed_at = :confirmed_at,
                    last_used_step = :step, expires_at = NULL
                 WHERE id = :id AND user_id = :user_id AND status = 'PENDING'
                   AND attempts < 5 AND expires_at > :now"
            );
            $date = gmdate('Y-m-d H:i:s', $now);
            $update->execute([
                'confirmed_at' => $date,
                'step' => $step,
                'id' => $methodId,
                'user_id' => $userId,
                'now' => $date,
            ]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return [];
            }

            $codes = [];
            $insert = $this->pdo->prepare(
                'INSERT INTO mfa_recovery_codes (id, user_id, code_hash, created_at)
                 VALUES (:id, :user_id, :code_hash, :created_at)'
            );
            for ($index = 0; $index < 10; ++$index) {
                $codeValue = bin2hex(random_bytes(10));
                $codes[] = $codeValue;
                $insert->execute([
                    'id' => self::uuid(),
                    'user_id' => $userId,
                    'code_hash' => hash('sha256', $codeValue),
                    'created_at' => $date,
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
            $secret = $this->decrypt((string) $row['secret_ciphertext'], $userId, (string) $row['id']);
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
        $statement = $this->pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM mfa_methods WHERE user_id = :user_id AND status = 'ACTIVE')
                + (SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = :user_id2 AND revoked_at IS NULL)"
        );
        $statement->execute(['user_id' => $userId, 'user_id2' => $userId]);
        return (int) $statement->fetchColumn() > 0;
    }

    public function disableTotp(string $sessionToken, string $methodId, ?int $now = null): bool
    {
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            // Validate and lock the elevated session inside the factor-revocation transaction.
            $identity = $this->sessions->authenticate($sessionToken, $now);
            if ($identity === null || $identity->authLevel < 2) {
                $this->pdo->rollBack();
                return false;
            }
            $userId = $identity->userId;
            $lock = $this->pdo->prepare('SELECT id FROM users WHERE id = :user_id FOR UPDATE');
            $lock->execute(['user_id' => $userId]);
            if (!is_string($lock->fetchColumn())) {
                $this->pdo->rollBack();
                return false;
            }

            $required = $this->pdo->prepare(
                'SELECT COUNT(*) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id
                 WHERE ur.user_id = :user_id AND r.mfa_required = 1'
            );
            $required->execute(['user_id' => $userId]);
            $active = $this->pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM mfa_methods WHERE user_id = :user_id AND status = 'ACTIVE')
                    + (SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = :user_id2 AND revoked_at IS NULL)"
            );
            $active->execute(['user_id' => $userId, 'user_id2' => $userId]);
            if ((int) $required->fetchColumn() > 0 && (int) $active->fetchColumn() <= 1) {
                $this->pdo->rollBack();
                return false;
            }

            $statement = $this->pdo->prepare(
                "UPDATE mfa_methods SET status = 'REVOKED', secret_ciphertext = '', expires_at = NULL
                 WHERE id = :id AND user_id = :user_id AND status = 'ACTIVE'"
            );
            $statement->execute(['id' => $methodId, 'user_id' => $userId]);
            if ($statement->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }

            $remaining = $this->pdo->prepare(
                "SELECT COUNT(*) FROM mfa_methods WHERE user_id = :user_id AND status = 'ACTIVE'"
            );
            $remaining->execute(['user_id' => $userId]);
            $date = gmdate('Y-m-d H:i:s', $now);
            if ((int) $remaining->fetchColumn() === 0) {
                $invalidateRecovery = $this->pdo->prepare(
                    'UPDATE mfa_recovery_codes SET used_at = :used_at
                     WHERE user_id = :user_id AND used_at IS NULL'
                );
                $invalidateRecovery->execute(['used_at' => $date, 'user_id' => $userId]);
            }

            $revoke = $this->pdo->prepare(
                'UPDATE auth_sessions SET revoked_at = :revoked_at WHERE user_id = :user_id AND revoked_at IS NULL'
            );
            $revoke->execute(['revoked_at' => $date, 'user_id' => $userId]);

            $audit = $this->pdo->prepare(
                "INSERT INTO security_events (user_id, event_code, context_json, created_at)
                 VALUES (:user_id, 'MFA_FACTOR_REVOKED', :context_json, :created_at)"
            );
            $audit->execute([
                'user_id' => $userId,
                'context_json' => json_encode(['method' => 'TOTP'], JSON_THROW_ON_ERROR),
                'created_at' => $date,
            ]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function encrypt(string $plaintext, string $userId, string $methodId): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $aad = self::associatedData($userId, $methodId);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        if (!is_string($ciphertext)) {
            throw new RuntimeException('Unable to protect MFA secret.');
        }

        return 'v1:' . base64_encode($nonce . $tag . $ciphertext);
    }

    private function decrypt(string $encoded, string $userId, string $methodId): string
    {
        if (!str_starts_with($encoded, 'v1:')) {
            throw new RuntimeException('Stored MFA secret version is unsupported.');
        }
        $payload = base64_decode(substr($encoded, 3), true);
        if (!is_string($payload) || strlen($payload) < 29) {
            throw new RuntimeException('Stored MFA secret is invalid.');
        }

        $nonce = substr($payload, 0, 12);
        $tag = substr($payload, 12, 16);
        $ciphertext = substr($payload, 28);
        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::associatedData($userId, $methodId)
        );
        if (!is_string($plaintext)) {
            throw new RuntimeException('Stored MFA secret could not be decrypted.');
        }

        return $plaintext;
    }

    private static function associatedData(string $userId, string $methodId): string
    {
        if ($userId === '' || $methodId === '') {
            throw new RuntimeException('MFA secret ownership context is required.');
        }

        return "talyvane:mfa:totp:v1\0" . $userId . "\0" . $methodId;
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
