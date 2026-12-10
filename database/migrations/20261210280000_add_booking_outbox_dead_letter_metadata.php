<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("ALTER TABLE booking_notification_outbox
            ADD COLUMN last_error_code VARCHAR(32) NULL,
            ADD COLUMN failed_at DATETIME NULL,
            ADD KEY idx_booking_outbox_failed (status, failed_at)");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('ALTER TABLE booking_notification_outbox DROP INDEX idx_booking_outbox_failed, DROP COLUMN failed_at, DROP COLUMN last_error_code');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
