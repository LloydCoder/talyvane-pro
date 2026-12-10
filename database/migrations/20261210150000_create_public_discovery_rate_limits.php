<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE public_discovery_rate_limits (
            bucket_key CHAR(64) NOT NULL PRIMARY KEY,
            window_started_at DATETIME NOT NULL,
            request_count INT UNSIGNED NOT NULL,
            updated_at DATETIME NOT NULL,
            KEY idx_public_discovery_rate_updated (updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE public_discovery_rate_limits');
    }
};
