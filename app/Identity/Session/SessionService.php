<?php

declare(strict_types=1);

namespace Talyvane\Identity\Session;

use PDO;
use RuntimeException;
use Throwable;
use Talyvane\Core\Security\CsrfToken;

final class SessionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionPolicy $policy = new SessionPolicy(),
    ) {
    }

    public function create(
        string $userId,
        int $authLevel = 1,
        ?string $ipFingerprint = null,
        ?string $userAgentFingerprint = null,
        ?int $now = null,
    ): SessionGrant {
        if ($userId === '' || !in_array($authLevel, [1, 2, 3], true)) {
            throw new RuntimeException('Invalid session identity or assurance level.');
        }

        $now ??= time();
        $token = self::base64Url(random_bytes(32));
        $csrf = CsrfToken::generate();
        $expires = $now + 28800;
        $id = self::uuid();

        $statement = $this->pdo->prepare(
            'INSERT INTO auth_sessions
                (id, user_id, token_hash, csrf_hash, auth_level, created_at, last_activity_at, expires_at, ip_fingerprint, user_agent_fingerprint)
             SELECT :id, u.id, :token_hash, :csrf_hash, :auth_level, :created_at, :last_activity_at, :expires_at, :ip_fingerprint, :user_agent_fingerprint
             FROM users u WHERE u.id = :user_id AND u.status = :active AND u.email_verified_at IS NOT NULL'
        );
        $statement->execute([
            'id' => $id,
            'token_hash' => hash('sha256', $token),
            'csrf_hash' => hash('sha256', $csrf),
            'auth_level' => $authLevel,
            'created_at' => gmdate('Y-m-d H:i:s', $now),
            'last_activity_at' => gmdate('Y-m-d H:i:s', $now),
            'expires_at' => gmdate('Y-m-d H:i:s', $expires),
            'ip_fingerprint' => $ipFingerprint,
            'user_agent_fingerprint' => $userAgentFingerprint,
            'user_id' => $userId,
            'active' => 'ACTIVE',
        ]);

        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Active, email-verified account is required to create a session.');
        }

        return new SessionGrant($token, $csrf, $expires);
    }

    public function authenticate(string $token, ?int $now = null): ?SessionIdentity
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token) !== 1) {
            return null;
        }

        $now ??= time();
        $statement = $this->pdo->prepare(
            'SELECT id, user_id, auth_level, UNIX_TIMESTAMP(created_at) AS created_at,
                    UNIX_TIMESTAMP(last_activity_at) AS last_activity_at,
                    UNIX_TIMESTAMP(revoked_at) AS revoked_at
             FROM auth_sessions WHERE token_hash = :token_hash LIMIT 1'
        );
        $statement->execute(['token_hash' => hash('sha256', $token)]);
        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        $created = (int) $row['created_at'];
        $lastActivity = (int) $row['last_activity_at'];
        $revoked = $row['revoked_at'] === null ? null : (int) $row['revoked_at'];

        if (!$this->policy->isValid($created, $lastActivity, $revoked, $now)) {
            $this->revokeById((string) $row['id'], $now);
            return null;
        }

        $update = $this->pdo->prepare(
            'UPDATE auth_sessions SET last_activity_at = :last_activity
             WHERE id = :id AND revoked_at IS NULL'
        );
        $update->execute([
            'last_activity' => gmdate('Y-m-d H:i:s', $now),
            'id' => $row['id'],
        ]);

        if ($update->rowCount() !== 1) {
            return null;
        }

        return new SessionIdentity(
            (string) $row['user_id'],
            (int) $row['auth_level'],
            (string) $row['id'],
            $created,
            $now
        );
    }

    public function verifyCsrf(string $sessionToken, string $submittedToken): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $sessionToken) !== 1) {
            return false;
        }

        $statement = $this->pdo->prepare(
            'SELECT csrf_hash FROM auth_sessions WHERE token_hash = :token_hash AND revoked_at IS NULL'
        );
        $statement->execute(['token_hash' => hash('sha256', $sessionToken)]);
        $stored = $statement->fetchColumn();

        return is_string($stored)
            && preg_match('/\A[a-f0-9]{64}\z/D', $submittedToken) === 1
            && hash_equals($stored, hash('sha256', $submittedToken));
    }

    public function revoke(string $token, ?int $now = null): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token) !== 1) {
            return;
        }

        $statement = $this->pdo->prepare(
            'UPDATE auth_sessions SET revoked_at = :revoked_at
             WHERE token_hash = :token_hash AND revoked_at IS NULL'
        );
        $statement->execute([
            'revoked_at' => gmdate('Y-m-d H:i:s', $now ?? time()),
            'token_hash' => hash('sha256', $token),
        ]);
    }

    public function revokeAllForUser(string $userId, ?int $now = null): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE auth_sessions SET revoked_at = :revoked_at WHERE user_id = :user_id AND revoked_at IS NULL'
        );
        $statement->execute([
            'revoked_at' => gmdate('Y-m-d H:i:s', $now ?? time()),
            'user_id' => $userId,
        ]);
    }

    public function rotate(string $oldToken, string $userId, int $authLevel = 1, ?int $now = null): SessionGrant
    {
        $now ??= time();
        $this->pdo->beginTransaction();

        try {
            $this->revoke($oldToken, $now);
            $grant = $this->create($userId, $authLevel, now: $now);
            $this->pdo->commit();
            return $grant;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function revokeById(string $id, int $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE auth_sessions SET revoked_at = :revoked_at WHERE id = :id AND revoked_at IS NULL'
        );
        $statement->execute([
            'revoked_at' => gmdate('Y-m-d H:i:s', $now),
            'id' => $id,
        ]);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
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
