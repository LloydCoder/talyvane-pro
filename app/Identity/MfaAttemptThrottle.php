<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use RuntimeException;

final class MfaAttemptThrottle
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $maximumAttempts = 5,
        private readonly int $windowSeconds = 900,
        private readonly int $blockSeconds = 900,
    ) {
        if ($maximumAttempts < 2 || $windowSeconds < 60 || $blockSeconds < 60) {
            throw new RuntimeException('Invalid MFA throttling configuration.');
        }
    }

    public function isBlocked(string $userId, ?int $now = null): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT blocked_until FROM auth_mfa_rate_limits WHERE user_id = :user_id LIMIT 1'
        );
        $statement->execute(['user_id' => $userId]);
        $blockedUntil = $statement->fetchColumn();

        return is_string($blockedUntil) && strtotime($blockedUntil . ' UTC') > ($now ?? time());
    }

    public function recordFailure(string $userId, ?int $now = null): void
    {
        $now ??= time();
        $date = gmdate('Y-m-d H:i:s', $now);
        $cutoff = gmdate('Y-m-d H:i:s', $now - $this->windowSeconds);
        $statement = $this->pdo->prepare(
            'INSERT INTO auth_mfa_rate_limits (user_id, attempts, window_started_at, blocked_until)
             VALUES (:user_id, 1, :window_started_at, NULL)
             ON DUPLICATE KEY UPDATE
                blocked_until = CASE
                    WHEN window_started_at < :cutoff_for_block THEN NULL
                    WHEN attempts + 1 >= :maximum_for_block THEN :blocked_until
                    ELSE blocked_until
                END,
                attempts = IF(window_started_at < :cutoff_for_attempts, 1, attempts + 1),
                window_started_at = IF(window_started_at < :cutoff_for_window, VALUES(window_started_at), window_started_at)'
        );
        $statement->execute([
            'user_id' => $userId,
            'window_started_at' => $date,
            'cutoff_for_block' => $cutoff,
            'maximum_for_block' => $this->maximumAttempts,
            'blocked_until' => gmdate('Y-m-d H:i:s', $now + $this->blockSeconds),
            'cutoff_for_attempts' => $cutoff,
            'cutoff_for_window' => $cutoff,
        ]);
    }

    public function clear(string $userId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM auth_mfa_rate_limits WHERE user_id = :user_id');
        $statement->execute(['user_id' => $userId]);
    }
}
