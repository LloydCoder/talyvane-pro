<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE booking_activity_consent_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            consent_id CHAR(36) NOT NULL,
            booking_id CHAR(36) NOT NULL,
            actor_user_id CHAR(36) NOT NULL,
            activity_code VARCHAR(64) NOT NULL,
            event_type VARCHAR(16) NOT NULL,
            policy_version VARCHAR(32) NULL,
            occurred_at DATETIME NOT NULL,
            KEY idx_booking_activity_consent_latest (booking_id, actor_user_id, activity_code, id),
            KEY idx_booking_activity_consent_id (consent_id, id),
            CONSTRAINT fk_booking_activity_consent_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
            CONSTRAINT fk_booking_activity_consent_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS booking_activity_consent_events');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
