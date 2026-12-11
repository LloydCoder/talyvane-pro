<?php

declare(strict_types=1);

use Talyvane\\Core\\Database\\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $index = $pdo->prepare(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'booking_availability_holds'
               AND INDEX_NAME = 'uq_booking_active_hold'"
        );
        $index->execute();
        if ($index->fetchColumn() !== false) {
            $pdo->exec('ALTER TABLE booking_availability_holds DROP INDEX uq_booking_active_hold');
        }

        $column = $pdo->prepare(
            "SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'booking_availability_holds'
               AND COLUMN_NAME = 'active_window_id'"
        );
        $column->execute();
        if ($column->fetchColumn() === false) {
            $pdo->exec(
                "ALTER TABLE booking_availability_holds
                 ADD COLUMN active_window_id CHAR(36)
                 GENERATED ALWAYS AS (
                    CASE WHEN status IN ('HELD', 'CONFIRMED')
                         THEN availability_window_id ELSE NULL END
                 ) STORED"
            );
        }

        $replacement = $pdo->prepare(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'booking_availability_holds'
               AND INDEX_NAME = 'uq_booking_active_hold'"
        );
        $replacement->execute();
        if ($replacement->fetchColumn() === false) {
            $pdo->exec(
                'ALTER TABLE booking_availability_holds
                 ADD UNIQUE KEY uq_booking_active_hold (booking_id, active_window_id)'
            );
        }
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('ALTER TABLE booking_availability_holds DROP INDEX uq_booking_active_hold');
        $pdo->exec('ALTER TABLE booking_availability_holds DROP COLUMN active_window_id');
        $pdo->exec(
            'ALTER TABLE booking_availability_holds
             ADD UNIQUE KEY uq_booking_active_hold (booking_id, availability_window_id)'
        );
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
