<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("ALTER TABLE booking_requests
            ADD COLUMN private_payload_purged_at DATETIME NULL,
            ADD COLUMN privacy_hold_at DATETIME NULL,
            ADD KEY idx_booking_private_retention (private_payload_purged_at, privacy_hold_at, created_at)");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('ALTER TABLE booking_requests DROP INDEX idx_booking_private_retention, DROP COLUMN privacy_hold_at, DROP COLUMN private_payload_purged_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
