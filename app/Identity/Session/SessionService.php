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

    /**
     * Creates an ordinary password-authenticated session (assurance level 1).
     * Elevated sessions can only be issued by consuming a verified MFA challenge.
     */
    public function create(
        string $userId,
        ?string $ipFingerprint = null,
        ?string $userAgentFingerprint = null,
        ?int $now = null,
    ): SessionGrant {
        return $this->insertSession($userId, 1, $ipFingerprint, $userAgentFingerprint, $now ?? time());
    }

    public function createFromMfaChallenge(string $userId, string $challengeId, ?int $now = null): SessionGrant
    {
        $now ??= time();
        if ($userId === '' || $challengeId === '') {
            throw new RuntimeException('A verified MFA challenge is required for an elevated session.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $proof = $this->pdo->prepare(
                'SELECT id FROM auth_challenges
                 WHERE id = :id AND user_id = :user_id
                   AND consumed_at IS NOT NULL AND verified_at IS NOT NULL
                   AND assurance_consumed_at IS NULL
                   AND verified_at <= :now AND verified_at >= :valid_after
                 FOR UPDATE'
            );
            $proof->execute([
                'id' => $challengeId,
                'user_id' => $userId,
                'now' => gmdate('Y-m-d H:i:s', $now),
                'valid_after' => gmdate('Y-m-d H:i:s', $now - 300),
            ]);
            if (!is_string($proof->fetchColumn())) {
                throw new RuntimeException('The MFA challenge is invalid, expired or already consumed.');
            }

            $consume = $this->pdo->prepare(
                'UPDATE auth_challenges SET assurance_consumed_at = :consumed_at
                 WHERE id = :id AND user_id = :user_id AND assurance_consumed_at IS NULL'
            );
            $consume->execute([
                'consumed_at' => gmdate('Y-m-d H:i:s', $now),
                'id' => $challengeId,
                'user_id' => $userId,
            ]);
            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('The MFA challenge has already issued an elevated session.');
            }

            $grant = $this->insertSession($userId, 2, null, null, $now);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $grant;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function authenticate(string $token, ?int $now = null): ?SessionIdentity
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token) !== 1) {
            return null;
        }

        $now ??= time();
        $statement = $this->pdo->prepare(
            "SELECT s.id, s.user_id, s.auth_level, UNIX_TIMESTAMP(s.created_at) AS created_at,
                    UNIX_TIMESTAMP(s.last_activity_at) AS last_activity_at,
                    UNIX_TIMESTAMP(s.expires_at) AS expires_at,
                    UNIX_TIMESTAMP(s.revoked_at) AS revoked_at
             FROM auth_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = :token_hash AND u.status = 'ACTIVE' AND u.email_verified_at IS NOT NULL
             LIMIT 1"
        );
        $statement->execute(['token_hash' => hash('sha256', $token)]);
        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        $created = (int) $row['created_at'];
        $lastActivity = (int) $row['last_activity_at'];
        $revoked = $row['revoked_at'] === null ? null : (int) $row['revoked_at'];

        if ((int) $row['expires_at'] <= $now || !$this->policy->isValid($created, $lastActivity, $revoked, $now)) {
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

        $check = $this->pdo->prepare('SELECT revoked_at FROM auth_sessions WHERE id = :id');
        $check->execute(['id' => $row['id']]);
        if ($check->fetchColumn() !== null) {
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
        if (preg_match('/\\A[A-Za-z0-9_-]{43}\\z/D', $sessionToken) !== 1
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $submittedToken) !== 1) {
            return false;
        }
        $statement = $this->pdo->prepare(
            "SELECT s.id, s.csrf_hash FROM auth_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = :token_hash AND s.revoked_at IS NULL
               AND s.expires_at > UTC_TIMESTAMP() AND u.status = 'ACTIVE'
               AND u.email_verified_at IS NOT NULL"
        );
        $statement->execute(['token_hash' => hash('sha256', $sessionToken)]);
        $session = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($session)) {
            return false;
        }
        $submittedHash = hash('sha256', $submittedToken);
        if (is_string($session['csrf_hash']) && hash_equals($session['csrf_hash'], $submittedHash)) {
            return true;
        }
        $additional = $this->pdo->prepare(
            'SELECT 1 FROM auth_session_csrf_tokens
             WHERE session_id = :session AND token_hash = :hash AND expires_at > UTC_TIMESTAMP()
             LIMIT 1'
        );
        $additional->execute(['session' => $session['id'], 'hash' => $submittedHash]);
        return $additional->fetchColumn() !== false;
    }

    public function issueCsrfToken(string $sessionToken, ?int $now = null): ?string
    {
        $identity = $this->authenticate($sessionToken, $now);
        if ($identity === null) {
            return null;
        }
        $now ??= time();
        $this->pdo->beginTransaction();
        try {
            $sessionQuery = $this->pdo->prepare(
                'SELECT id FROM auth_sessions
                 WHERE token_hash = :token_hash AND revoked_at IS NULL AND expires_at > :now
                 LIMIT 1 FOR UPDATE'
            );
            $sessionQuery->execute([
                'token_hash' => hash('sha256', $sessionToken),
                'now' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $sessionId = $sessionQuery->fetchColumn();
            if (!is_string($sessionId)) {
                $this->pdo->rollBack();
                return null;
            }
            $this->pdo->prepare(
                'DELETE FROM auth_session_csrf_tokens
                 WHERE session_id = :session AND expires_at <= UTC_TIMESTAMP()'
            )->execute(['session' => $sessionId]);
            $token = CsrfToken::generate();
            $createdAt = gmdate('Y-m-d H:i:s', $now);
            $insert = $this->pdo->prepare(
                'INSERT INTO auth_session_csrf_tokens (session_id, token_hash, expires_at, created_at)
                 VALUES (:session, :hash, DATE_ADD(:created, INTERVAL 30 MINUTE), :created_at)'
            );
            $insert->execute([
                'session' => $sessionId,
                'hash' => hash('sha256', $token),
                'created' => $createdAt,
                'created_at' => $createdAt,
            ]);
            $this->pdo->prepare(
                'DELETE FROM auth_session_csrf_tokens
                 WHERE session_id = :session_a AND id NOT IN (
                     SELECT id FROM (
                         SELECT id FROM auth_session_csrf_tokens
                         WHERE session_id = :session_b ORDER BY id DESC LIMIT 10
                     ) AS retained_tokens
                 )'
            )->execute(['session_a' => $sessionId, 'session_b' => $sessionId]);
            $this->pdo->commit();
            return $token;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function revoke(string $token, ?int $now = null): void
    {
        if (preg_match('/\\A[A-Za-z0-9_-]{43}\\z/D', $token) !== 1) {
            return;
        }
        $tokenHash = hash('sha256', $token);
        $this->pdo->prepare(
            'DELETE csrf FROM auth_session_csrf_tokens csrf
             INNER JOIN auth_sessions s ON s.id = csrf.session_id
             WHERE s.token_hash = :token_hash'
        )->execute(['token_hash' => $tokenHash]);
        $statement = $this->pdo->prepare(
            'UPDATE auth_sessions SET revoked_at = :revoked_at
             WHERE token_hash = :token_hash AND revoked_at IS NULL'
        );
        $statement->execute([
            'revoked_at' => gmdate('Y-m-d H:i:s', $now ?? time()),
            'token_hash' => $tokenHash,
        ]);
    }

    public function revokeAllForUser(string $userId, ?int $now = null): void
    {
        $this->pdo->prepare(
            'DELETE csrf FROM auth_session_csrf_tokens csrf
             INNER JOIN auth_sessions s ON s.id = csrf.session_id
             WHERE s.user_id = :user_id'
        )->execute(['user_id' => $userId]);
        $statement = $this->pdo->prepare(
            'UPDATE auth_sessions SET revoked_at = :revoked_at
             WHERE user_id = :user_id AND revoked_at IS NULL'
        );
        $statement->execute([
            'revoked_at' => gmdate('Y-m-d H:i:s', $now ?? time()),
            'user_id' => $userId,
        ]);
    }

    /**
     * Rotates a live session without raising its assurance level or extending
     * the original absolute lifetime. The old bearer token is revoked in the
     * same transaction that issues the replacement.
     */
    public function rotate(string $oldToken, string $userId, ?int $now = null): SessionGrant
    {
        $now ??= time();
        if (preg_match('/\\A[A-Za-z0-9_-]{43}\\z/D', $oldToken) !== 1 || $userId === '') {
            throw new RuntimeException('An active matching session is required for rotation.');
        }

        $this->pdo->beginTransaction();
        try {
            $current = $this->pdo->prepare(
                'SELECT user_id, auth_level, ip_fingerprint, user_agent_fingerprint,
                        UNIX_TIMESTAMP(created_at) AS created_at,
                        UNIX_TIMESTAMP(last_activity_at) AS last_activity_at,
                        UNIX_TIMESTAMP(expires_at) AS expires_at,
                        UNIX_TIMESTAMP(revoked_at) AS revoked_at
                 FROM auth_sessions WHERE token_hash = :token_hash FOR UPDATE'
            );
            $current->execute(['token_hash' => hash('sha256', $oldToken)]);
            $row = $current->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)
                || !hash_equals((string) $row['user_id'], $userId)
                || (int) $row['expires_at'] <= $now
                || !$this->policy->isValid(
                    (int) $row['created_at'],
                    (int) $row['last_activity_at'],
                    $row['revoked_at'] === null ? null : (int) $row['revoked_at'],
                    $now
                )) {
                throw new RuntimeException('An active matching session is required for rotation.');
            }

            $this->revoke($oldToken, $now);
            $grant = $this->insertSession(
                $userId,
                (int) $row['auth_level'],
                $row['ip_fingerprint'] === null ? null : (string) $row['ip_fingerprint'],
                $row['user_agent_fingerprint'] === null ? null : (string) $row['user_agent_fingerprint'],
                $now,
                (int) $row['created_at'],
                (int) $row['expires_at']
            );
            $this->pdo->commit();
            return $grant;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function insertSession(
        string $userId,
        int $authLevel,
        ?string $ipFingerprint,
        ?string $userAgentFingerprint,
        int $now,
        ?int $createdAt = null,
        ?int $expiresAt = null,
    ): SessionGrant {
        if ($userId === '' || !in_array($authLevel, [1, 2], true)) {
            throw new RuntimeException('Invalid session identity or assurance level.');
        }

        $token = self::base64Url(random_bytes(32));
        $csrf = CsrfToken::generate();
        $createdAt ??= $now;
        $expiresAt ??= $now + 28800;
        if ($createdAt > $now || $expiresAt <= $now || $expiresAt <= $createdAt) {
            throw new RuntimeException('Session timestamps exceed the allowed lifetime.');
        }
        $id = self::uuid();
        $createdDate = gmdate('Y-m-d H:i:s', $createdAt);
        $activityDate = gmdate('Y-m-d H:i:s', $now);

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
            'created_at' => $createdDate,
            'last_activity_at' => $activityDate,
            'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt),
            'ip_fingerprint' => $ipFingerprint,
            'user_agent_fingerprint' => $userAgentFingerprint,
            'user_id' => $userId,
            'active' => 'ACTIVE',
        ]);

        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Active, email-verified account is required to create a session.');
        }

        return new SessionGrant($token, $csrf, $expiresAt);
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
