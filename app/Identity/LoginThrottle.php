<?php

declare(strict_types=1);

namespace Talyvane\Identity;

use PDO;
use RuntimeException;
use Throwable;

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
        $bucket = $this->bucket($email, $ipAddress);
        $this->pdo->beginTransaction();

        try {
            $query = $this->pdo->prepare('SELECT attempts, window_started_at FROM auth_rate_limits WHERE bucket_hash = :bucket_hash FOR UPDATE');
            $query->execute(['bucket_hash' => $bucket]);
            $row = $query->fetch();
            $windowStart = gmdate('Y-m-d H:i:s', $now);
            $blockedUntil = null;

            if (!is_array($row) || strtotime((string) $row['window_started_at'] . ' UTC') <= $now - $this->windowSeconds) {
                $attempts = 1;
                $statement = $this->pdo->prepare(
                    'INSERT INTO auth_rate_limits (bucket_hash, attempts, window_started_at, blocked_until)
                     VALUES (:bucket_hash, 1, :window_started_at, NULL)
                     ON DUPLICATE KEY UPDATE attempts = 1, window_started_at = VALUES(window_started_at), blocked_until = NULL'
                );
                $statement->execute(['bucket_hash' => $bucket, 'window_started_at' => $windowStart]);
            } else {
                $attempts = (int) $row['attempts'] + 1;
                if ($attempts >= $this->maximumAttempts) {
                    $blockedUntil = gmdate('Y-m-d H:i:s', $now + $this->blockSeconds);
                }
                $statement = $this->pdo->prepare(
                    'UPDATE auth_rate_limits SET attempts = :attempts, blocked_until = :blocked_until
                     WHERE bucket_hash = :bucket_hash'
                );
                $statement->execute([
                    'attempts' => $attempts,
                    'blocked_until' => $blockedUntil,
                    'bucket_hash' => $bucket,
                ]);
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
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
