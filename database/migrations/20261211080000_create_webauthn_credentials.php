<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE webauthn_credentials (
            id CHAR(36) NOT NULL PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            credential_id_hash CHAR(64) NOT NULL,
            credential_record_json MEDIUMTEXT NOT NULL,
            sign_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
            backup_eligible TINYINT(1) NULL,
            backup_status TINYINT(1) NULL,
            uv_initialized TINYINT(1) NULL,
            counter_anomaly_at DATETIME NULL,
            display_name VARCHAR(80) NULL,
            created_at DATETIME NOT NULL,
            last_used_at DATETIME NULL,
            revoked_at DATETIME NULL,
            UNIQUE KEY uq_webauthn_credential_hash (credential_id_hash),
            KEY idx_webauthn_credentials_user_active (user_id, revoked_at),
            CONSTRAINT fk_webauthn_credentials_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE webauthn_challenges (
            id CHAR(36) NOT NULL PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            session_id CHAR(36) NULL,
            auth_challenge_id CHAR(36) NULL,
            purpose VARCHAR(24) NOT NULL,
            challenge_hash CHAR(64) NOT NULL,
            options_json MEDIUMTEXT NOT NULL,
            expires_at DATETIME NOT NULL,
            consumed_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_webauthn_challenge_hash (challenge_hash),
            KEY idx_webauthn_challenges_user_purpose (user_id, purpose, expires_at),
            KEY idx_webauthn_challenges_auth (auth_challenge_id, consumed_at),
            KEY idx_webauthn_challenges_expiry (expires_at, consumed_at),
            CONSTRAINT fk_webauthn_challenges_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_webauthn_challenges_session FOREIGN KEY (session_id) REFERENCES auth_sessions(id) ON DELETE CASCADE,
            CONSTRAINT fk_webauthn_challenges_auth FOREIGN KEY (auth_challenge_id) REFERENCES auth_challenges(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS webauthn_challenges');
        $pdo->exec('DROP TABLE IF EXISTS webauthn_credentials');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
