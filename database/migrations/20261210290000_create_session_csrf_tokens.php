<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE auth_session_csrf_tokens (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            session_id CHAR(36) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_auth_session_csrf_token (token_hash),
            KEY idx_auth_session_csrf_expiry (session_id, expires_at, id),
            CONSTRAINT fk_auth_session_csrf_session FOREIGN KEY (session_id)
                REFERENCES auth_sessions(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS auth_session_csrf_tokens');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
