<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use Throwable;
use Talyvane\Identity\Security\TokenDigest;
use Talyvane\Identity\Security\PasswordHasher;
use Talyvane\Identity\Session\SessionService;

final class AccountService
{
    private string $dummyHash;

    public function __construct(
        private readonly PDO $pdo,
        private readonly PasswordHasher $passwordHasher,
        private readonly IdentityNotifier $notifier,
        private readonly SessionService $sessions,
    ) {
        $this->dummyHash = $this->passwordHasher->hash(bin2hex(random_bytes(32)));
    }

    public function registerClient(string $email, string $password): bool
    {
        $normalized = self::normalizeEmail($email);
        self::validatePassword($password);
        $userId = self::uuid();
        $token = TokenDigest::generate();

        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(
                "INSERT INTO users (id, email, email_normalized, password_hash, status, created_at, updated_at)
                 VALUES (:id, :email, :email_normalized, :password_hash, 'PENDING_EMAIL', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            try {
                $insert->execute([
                    'id' => $userId,
                    'email' => trim($email),
                    'email_normalized' => $normalized,
                    'password_hash' => $this->passwordHasher->hash($password),
                ]);
            } catch (\PDOException $exception) {
                if ((string) $exception->getCode() === '23000') {
                    $this->pdo->rollBack();
                    return false;
                }
                throw $exception;
            }

            $role = $this->pdo->prepare(
                "INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                 SELECT :user_id, id, 'own', NULL FROM roles WHERE role_slug = 'client' AND is_active = 1"
            );
            $role->execute(['user_id' => $userId]);
            if ($role->rowCount() !== 1) {
                throw new \RuntimeException('Default client role is unavailable.');
            }

            $this->storeToken($userId, 'EMAIL_VERIFICATION', $token, 86400);
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $this->notifier->sendEmailVerification(trim($email), $token);
        return true;
    }

    public function requestEmailVerification(string $email): void
    {
        $normalized = self::normalizeEmail($email);
        $query = $this->pdo->prepare("SELECT id FROM users WHERE email_normalized = :email AND status = 'PENDING_EMAIL' LIMIT 1");
        $query->execute(['email' => $normalized]);
        $userId = $query->fetchColumn();
        if (!is_string($userId)) {
            return;
        }

        $token = TokenDigest::generate();
        $this->invalidateTokens($userId, 'EMAIL_VERIFICATION');
        $this->storeToken($userId, 'EMAIL_VERIFICATION', $token, 86400);
        $this->notifier->sendEmailVerification($email, $token);
    }

    public function verifyEmail(string $token, ?int $now = null): bool
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) {
            return false;
        }

        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare(
                "SELECT id, user_id FROM identity_tokens
                 WHERE token_hash = :token_hash AND purpose = 'EMAIL_VERIFICATION'
                   AND consumed_at IS NULL AND expires_at > :now FOR UPDATE"
            );
            $query->execute([
                'token_hash' => TokenDigest::hash($token),
                'now' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $row = $query->fetch();
            if (!is_array($row)) {
                $this->pdo->commit();
                return false;
            }

            $update = $this->pdo->prepare(
                "UPDATE users SET status = 'ACTIVE', email_verified_at = :verified_at, updated_at = :updated_at
                 WHERE id = :user_id AND status = 'PENDING_EMAIL'"
            );
            $date = gmdate('Y-m-d H:i:s', $now);
            $update->execute(['verified_at' => $date, 'updated_at' => $date, 'user_id' => $row['user_id']]);
            if ($update->rowCount() !== 1) {
                $this->pdo->commit();
                return false;
            }

            $consume = $this->pdo->prepare('UPDATE identity_tokens SET consumed_at = :consumed_at WHERE id = :id AND consumed_at IS NULL');
            $consume->execute(['consumed_at' => $date, 'id' => $row['id']]);
            $this->pdo->commit();
            return $consume->rowCount() === 1;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function requestPasswordReset(string $email): void
    {
        $normalized = self::normalizeEmail($email);
        $query = $this->pdo->prepare(
            "SELECT id, email FROM users
             WHERE email_normalized = :email AND status = 'ACTIVE' AND email_verified_at IS NOT NULL LIMIT 1"
        );
        $query->execute(['email' => $normalized]);
        $row = $query->fetch();
        if (!is_array($row)) {
            return;
        }

        $userId = (string) $row['id'];
        $token = TokenDigest::generate();
        $this->invalidateTokens($userId, 'PASSWORD_RESET');
        $this->storeToken($userId, 'PASSWORD_RESET', $token, 1800);
        $this->notifier->sendPasswordReset((string) $row['email'], $token);
    }

    public function resetPassword(string $token, string $newPassword, ?int $now = null): bool
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) {
            return false;
        }
        self::validatePassword($newPassword);
        $now ??= time();
        $this->pdo->beginTransaction();

        try {
            $query = $this->pdo->prepare(
                "SELECT id, user_id FROM identity_tokens
                 WHERE token_hash = :token_hash AND purpose = 'PASSWORD_RESET'
                   AND consumed_at IS NULL AND expires_at > :now FOR UPDATE"
            );
            $query->execute([
                'token_hash' => TokenDigest::hash($token),
                'now' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $row = $query->fetch();
            if (!is_array($row)) {
                $this->pdo->commit();
                return false;
            }

            $date = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                'UPDATE users SET password_hash = :password_hash, password_changed_at = :changed_at, updated_at = :updated_at
                 WHERE id = :user_id AND status = :active'
            );
            $update->execute([
                'password_hash' => $this->passwordHasher->hash($newPassword),
                'changed_at' => $date,
                'updated_at' => $date,
                'user_id' => $row['user_id'],
                'active' => 'ACTIVE',
            ]);
            if ($update->rowCount() !== 1) {
                $this->pdo->commit();
                return false;
            }

            $consume = $this->pdo->prepare('UPDATE identity_tokens SET consumed_at = :consumed_at WHERE user_id = :user_id AND purpose = :purpose AND consumed_at IS NULL');
            $consume->execute(['consumed_at' => $date, 'user_id' => $row['user_id'], 'purpose' => 'PASSWORD_RESET']);
            $this->sessions->revokeAllForUser((string) $row['user_id'], $now);
            $this->pdo->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function authenticate(string $email, string $password): AuthenticationAttempt
    {
        $normalized = self::normalizeEmail($email);
        $query = $this->pdo->prepare(
            'SELECT id, password_hash, status, email_verified_at
             FROM users WHERE email_normalized = :email LIMIT 1'
        );
        $query->execute(['email' => $normalized]);
        $row = $query->fetch();

        if (!is_array($row)) {
            $this->passwordHasher->verify($password, $this->dummyHash);
            return AuthenticationAttempt::rejected();
        }

        $passwordValid = $this->passwordHasher->verify($password, (string) $row['password_hash']);
        if (!$passwordValid || $row['status'] !== 'ACTIVE' || $row['email_verified_at'] === null) {
            return AuthenticationAttempt::rejected();
        }

        if ($this->passwordHasher->needsRehash((string) $row['password_hash'])) {
            $update = $this->pdo->prepare('UPDATE users SET password_hash = :hash, updated_at = UTC_TIMESTAMP() WHERE id = :id');
            $update->execute(['hash' => $this->passwordHasher->hash($password), 'id' => $row['id']]);
        }

        $mfa = $this->pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM mfa_methods WHERE user_id = :user_id AND status = 'ACTIVE') AS active_methods,
                (SELECT COUNT(*) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id
                 WHERE ur.user_id = :user_id2 AND r.mfa_required = 1) AS required_roles"
        );
        $mfa->execute(['user_id' => $row['id'], 'user_id2' => $row['id']]);
        $mfaState = $mfa->fetch();

        $mfaEnrolled = is_array($mfaState) && (int) $mfaState['active_methods'] > 0;
        $required = $mfaEnrolled || (is_array($mfaState) && (int) $mfaState['required_roles'] > 0);

        return new AuthenticationAttempt(true, (string) $row['id'], $required, $mfaEnrolled);
    }

    private function storeToken(string $userId, string $purpose, string $token, int $ttl): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO identity_tokens (user_id, purpose, token_hash, expires_at, created_at)
             VALUES (:user_id, :purpose, :token_hash, :expires_at, UTC_TIMESTAMP())'
        );
        $statement->execute([
            'user_id' => $userId,
            'purpose' => $purpose,
            'token_hash' => TokenDigest::hash($token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttl),
        ]);
    }

    private function invalidateTokens(string $userId, string $purpose): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE identity_tokens SET consumed_at = UTC_TIMESTAMP()
             WHERE user_id = :user_id AND purpose = :purpose AND consumed_at IS NULL'
        );
        $statement->execute(['user_id' => $userId, 'purpose' => $purpose]);
    }

    private static function normalizeEmail(string $email): string
    {
        $email = trim($email);
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('A valid email address is required.');
        }

        return strtolower($email);
    }

    private static function validatePassword(string $password): void
    {
        $characters = preg_match_all('/./us', $password);
        $characterCount = $characters === false ? strlen($password) : $characters;
        if ($characterCount < 15 || strlen($password) > 1024) {
            throw new \InvalidArgumentException('Password must contain at least 15 characters and no more than 1024 bytes.');
        }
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
