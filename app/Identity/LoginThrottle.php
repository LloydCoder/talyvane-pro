<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use RuntimeException;

final class LoginThrottle
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $applicationKey,
        private readonly int $maximumAttempts = 5,
        private readonly int $windowSeconds = 900,
        private readonly int $blockSeconds = 300,
    ) {
        if (
            preg_match('/\A[a-f0-9]{64}\z/iD', $applicationKey) !== 1
            || $maximumAttempts < 2
            || $windowSeconds < 60
            || $blockSeconds < 30
        ) {
            throw new RuntimeException('Invalid login throttling configuration.');
        }
    }

    public function isBlocked(string $email, string $ipAddress, ?int $now = null): bool
    {
        $now ??= time();
        $statement = $this->pdo->prepare('SELECT blocked_until FROM auth_rate_limits WHERE bucket_hash = :bucket_hash LIMIT 1');
        $statement->execute(['bucket_hash' => $this->bucket($email, $ipAddress)]);
        $blockedUntil = $statement->fetchColumn();

        return is_string($blockedUntil) && strtotime($blockedUntil . ' UTC') > $now;
    }

    public function recordFailure(string $email, string $ipAddress, ?int $now = null): void
    {
        $now ??= time();
        $windowStart = gmdate('Y-m-d H:i:s', $now);
        $cutoff = gmdate('Y-m-d H:i:s', $now - $this->windowSeconds);
        $statement = $this->pdo->prepare(
            'INSERT INTO auth_rate_limits (bucket_hash, attempts, window_started_at, blocked_until)
             VALUES (:bucket_hash, 1, :window_started_at, NULL)
             ON DUPLICATE KEY UPDATE
                blocked_until = IF(
                    IF(window_started_at < :cutoff_for_block, 1, attempts + 1) >= :maximum_for_block,
                    :blocked_until,
                    IF(window_started_at < :cutoff_for_reset, NULL, blocked_until)
                ),
                attempts = IF(window_started_at < :cutoff_for_attempts, 1, attempts + 1),
                window_started_at = IF(window_started_at < :cutoff_for_window, VALUES(window_started_at), window_started_at)'
        );
        $statement->execute([
            'bucket_hash' => $this->bucket($email, $ipAddress),
            'window_started_at' => $windowStart,
            'cutoff_for_block' => $cutoff,
            'maximum_for_block' => $this->maximumAttempts,
            'blocked_until' => gmdate('Y-m-d H:i:s', $now + $this->blockSeconds),
            'cutoff_for_reset' => $cutoff,
            'cutoff_for_attempts' => $cutoff,
            'cutoff_for_window' => $cutoff,
        ]);
    }

    public function clear(string $email, string $ipAddress): void
    {
        $statement = $this->pdo->prepare('DELETE FROM auth_rate_limits WHERE bucket_hash = :bucket_hash');
        $statement->execute(['bucket_hash' => $this->bucket($email, $ipAddress)]);
    }

    private function bucket(string $email, string $ipAddress): string
    {
        $normalized = strtolower(trim($email));
        $ip = filter_var($ipAddress, FILTER_VALIDATE_IP) !== false ? $ipAddress : 'invalid';
        return hash_hmac('sha256', $normalized . '|' . $ip, hex2bin($this->applicationKey));
    }
}
