<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("ALTER TABLE booking_notification_outbox
            ADD COLUMN claimed_at DATETIME NULL AFTER available_at,
            ADD COLUMN claim_token CHAR(64) NULL AFTER claimed_at,
            ADD KEY idx_booking_outbox_claim (status, claimed_at)");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec("ALTER TABLE booking_notification_outbox
            DROP INDEX idx_booking_outbox_claim,
            DROP COLUMN claim_token,
            DROP COLUMN claimed_at");
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
