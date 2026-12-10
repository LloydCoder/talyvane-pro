<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE booking_offers (
            id CHAR(36) NOT NULL PRIMARY KEY,
            booking_id CHAR(36) NOT NULL,
            companion_profile_id CHAR(36) NOT NULL,
            offered_by_user_id CHAR(36) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'OPEN',
            expires_at DATETIME NOT NULL,
            responded_at DATETIME NULL,
            reason_code VARCHAR(64) NULL,
            created_at DATETIME NOT NULL,
            KEY idx_booking_offer_expiry (status, expires_at, id),
            KEY idx_booking_offer_companion (companion_profile_id, status, expires_at),
            KEY idx_booking_offer_booking (booking_id, created_at),
            CONSTRAINT fk_booking_offer_request FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
            CONSTRAINT fk_booking_offer_profile FOREIGN KEY (companion_profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
            CONSTRAINT fk_booking_offer_actor FOREIGN KEY (offered_by_user_id) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS booking_offers');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
