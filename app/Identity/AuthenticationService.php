<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use Throwable;
use Talyvane\Identity\Mfa\MfaService;
use Talyvane\Identity\Security\TokenDigest;
use Talyvane\Identity\Session\SessionService;

final class AuthenticationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AccountService $accounts,
        private readonly SessionService $sessions,
        private readonly MfaService $mfa,
        private readonly LoginThrottle $throttle,
        private readonly MfaAttemptThrottle $mfaThrottle,
        private readonly ?SecurityEventRecorder $events = null,
    ) {
    }

    public function login(
        string $email,
        string $password,
        string $ipAddress,
        ?string $userAgentFingerprint = null,
        ?int $now = null,
    ): AuthenticationResult {
        $now ??= time();
        if ($this->throttle->isBlocked($email, $ipAddress, $now)) {
            $this->events?->record('LOGIN_THROTTLED', null, $ipAddress, $userAgentFingerprint);
            return AuthenticationResult::denied();
        }

        $attempt = $this->accounts->authenticate($email, $password);
        if (!$attempt->authenticated || $attempt->userId === null) {
            $this->throttle->recordFailure($email, $ipAddress, $now);
            $this->events?->record('LOGIN_FAILED', null, $ipAddress, $userAgentFingerprint);
            return AuthenticationResult::denied();
        }

        $this->throttle->clear($email, $ipAddress);
        $this->events?->record('LOGIN_PASSWORD_ACCEPTED', $attempt->userId, $ipAddress, $userAgentFingerprint, ['method' => $attempt->requiresMfa ? 'MFA_REQUIRED' : 'PASSWORD']);
        if ($attempt->requiresMfa && $attempt->mfaEnrolled) {
            if ($this->mfaThrottle->isBlocked($attempt->userId, $now)) {
                $this->events?->record('MFA_ACCOUNT_THROTTLED', $attempt->userId, $ipAddress, $userAgentFingerprint);
                return AuthenticationResult::denied();
            }
            $challenge = TokenDigest::generate();
            $statement = $this->pdo->prepare(
                'INSERT INTO auth_challenges (id, user_id, challenge_hash, attempts, expires_at, created_at)
                 VALUES (:id, :user_id, :challenge_hash, 0, :expires_at, :created_at)'
            );
            $statement->execute([
                'id' => self::uuid(),
                'user_id' => $attempt->userId,
                'challenge_hash' => TokenDigest::hash($challenge),
                'expires_at' => gmdate('Y-m-d H:i:s', $now + 300),
                'created_at' => gmdate('Y-m-d H:i:s', $now),
            ]);

            return AuthenticationResult::mfaRequired($challenge);
        }

        $session = $this->sessions->create(
            $attempt->userId,
            $this->fingerprint($ipAddress),
            $this->fingerprint($userAgentFingerprint ?? ''),
            $now
        );

        return $attempt->requiresMfa
            ? AuthenticationResult::mfaEnrollmentRequired($session)
            : AuthenticationResult::authenticated($session);
    }

    public function completeMfa(string $challengeToken, string $code, ?int $now = null): AuthenticationResult
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $challengeToken) !== 1) {
            return AuthenticationResult::denied();
        }

        $now ??= time();
        $this->pdo->beginTransaction();

        try {
            $query = $this->pdo->prepare(
                'SELECT id, user_id, attempts FROM auth_challenges
                 WHERE challenge_hash = :challenge_hash AND consumed_at IS NULL
                   AND expires_at > :now FOR UPDATE'
            );
            $query->execute([
                'challenge_hash' => TokenDigest::hash($challengeToken),
                'now' => gmdate('Y-m-d H:i:s', $now),
            ]);
            $row = $query->fetch();

            if (!is_array($row) || (int) $row['attempts'] >= 5) {
                $this->pdo->commit();
                $this->events?->record('MFA_CHALLENGE_REJECTED');
                return AuthenticationResult::denied();
            }

            $userId = (string) $row['user_id'];
            if ($this->mfaThrottle->isBlocked($userId, $now)) {
                $this->pdo->commit();
                $this->events?->record('MFA_ACCOUNT_THROTTLED', $userId);
                return AuthenticationResult::denied();
            }
            $valid = preg_match('/\A[0-9]{6}\z/D', $code) === 1
                ? $this->mfa->verifyTotp($userId, $code, $now)
                : $this->mfa->consumeRecoveryCode($userId, $code, $now);

            if (!$valid) {
                $this->mfaThrottle->recordFailure($userId, $now);
                $failed = $this->pdo->prepare(
                    'UPDATE auth_challenges SET attempts = attempts + 1,
                     consumed_at = IF(attempts + 1 >= 5, :consumed_at, consumed_at)
                     WHERE id = :id AND consumed_at IS NULL'
                );
                $failed->execute([
                    'consumed_at' => gmdate('Y-m-d H:i:s', $now),
                    'id' => $row['id'],
                ]);
                $this->pdo->commit();
                $this->events?->record('MFA_CHALLENGE_FAILED', $userId);
                return AuthenticationResult::denied();
            }

            $consume = $this->pdo->prepare(
                'UPDATE auth_challenges SET consumed_at = :consumed_at, verified_at = :verified_at WHERE id = :id AND consumed_at IS NULL'
            );
            $consume->execute([
                'consumed_at' => gmdate('Y-m-d H:i:s', $now),
                'verified_at' => gmdate('Y-m-d H:i:s', $now),
                'id' => $row['id'],
            ]);
            if ($consume->rowCount() !== 1) {
                $this->pdo->rollBack();
                return AuthenticationResult::denied();
            }

            $this->mfaThrottle->clear($userId);
            $session = $this->sessions->createFromMfaChallenge($userId, (string) $row['id'], $now);
            $this->pdo->commit();
            $this->events?->record('MFA_CHALLENGE_SUCCEEDED', $userId, null, null, ['auth_level' => 2]);
            return AuthenticationResult::authenticated($session);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function logout(string $sessionToken, ?int $now = null): void
    {
        $this->sessions->revoke($sessionToken, $now);
    }

    private function fingerprint(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        $key = getenv('APP_KEY');
        if (!is_string($key) || preg_match('/\\A[a-f0-9]{64}\\z/iD', $key) !== 1) {
            return null;
        }

        return hash_hmac('sha256', $value, hex2bin($key));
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
