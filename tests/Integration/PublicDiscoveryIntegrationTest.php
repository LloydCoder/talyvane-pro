<?php

declare(strict_types=1);

use Talyvane\Companion\Discovery\PublicDiscoveryRateLimiter;
use Talyvane\Core\Database\MigrationRunner;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'public discovery rate limiter stores HMAC buckets and enforces a fixed window' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();
        $address = '198.51.100.' . random_int(1, 254);
        $key = str_repeat('k', 64);
        $limiter = new PublicDiscoveryRateLimiter($pdo, $key, 2, 60);
        $now = 2_000_000_000;
        if (!$limiter->consume($address, $now) || !$limiter->consume($address, $now + 1)
            || $limiter->consume($address, $now + 2) || !$limiter->consume($address, $now + 60)) {
            throw new RuntimeException('The public discovery rate limit must enforce a per-IP fixed window.');
        }
        $bucket = hash_hmac('sha256', $address, $key);
        $stored = $pdo->prepare('SELECT bucket_key FROM public_discovery_rate_limits WHERE bucket_key=:bucket');
        $stored->execute(['bucket' => $bucket]);
        if (!hash_equals($bucket, (string) $stored->fetchColumn())) {
            throw new RuntimeException('Rate-limit persistence must use an HMAC-derived bucket rather than the raw IP address.');
        }
        if ($limiter->consume('not-an-ip', $now)) {
            throw new RuntimeException('Invalid client addresses must fail closed.');
        }
    },
];
