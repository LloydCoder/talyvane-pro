<?php

declare(strict_types=1);

namespace Talyvane\Companion\Discovery;

use PDO;

final class PublicDiscoveryRateLimiter
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $applicationKey,
        private readonly int $limit = 60,
        private readonly int $windowSeconds = 60,
    ) {
    }

    public function consume(string $clientAddress, ?int $now = null): bool
    {
        if (filter_var($clientAddress, FILTER_VALIDATE_IP) === false
            || strlen($this->applicationKey) < 32 || $this->limit < 1 || $this->windowSeconds < 1) {
            return false;
        }
        $now ??= time();
        $windowStart = intdiv($now, $this->windowSeconds) * $this->windowSeconds;
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $window = gmdate('Y-m-d H:i:s', $windowStart);
        $bucket = hash_hmac('sha256', $clientAddress, $this->applicationKey);

        $upsert = $this->pdo->prepare(
            "INSERT INTO public_discovery_rate_limits (bucket_key, window_started_at, request_count, updated_at)
             VALUES (:bucket, :window_start, 1, :updated_at)
             ON DUPLICATE KEY UPDATE
               request_count = IF(window_started_at = :window_compare, request_count + 1, 1),
               window_started_at = :window_reset,
               updated_at = :updated_at_reset"
        );
        $upsert->execute([
            'bucket' => $bucket,
            'window_start' => $window,
            'updated_at' => $timestamp,
            'window_compare' => $window,
            'window_reset' => $window,
            'updated_at_reset' => $timestamp,
        ]);
        $query = $this->pdo->prepare('SELECT request_count FROM public_discovery_rate_limits WHERE bucket_key=:bucket');
        $query->execute(['bucket' => $bucket]);
        $count = (int) $query->fetchColumn();
        if (($now % 1000) === 0) {
            $cleanup = $this->pdo->prepare('DELETE FROM public_discovery_rate_limits WHERE updated_at < :cutoff');
            $cleanup->execute(['cutoff' => gmdate('Y-m-d H:i:s', $now - 86400)]);
        }
        return $count <= $this->limit;
    }
}
