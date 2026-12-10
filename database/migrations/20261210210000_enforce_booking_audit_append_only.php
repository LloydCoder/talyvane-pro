<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TRIGGER trg_booking_events_no_update
            BEFORE UPDATE ON booking_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Booking events are append-only'");
        $pdo->exec("CREATE TRIGGER trg_booking_events_no_delete
            BEFORE DELETE ON booking_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Booking events are append-only'");
        $pdo->exec("CREATE TRIGGER trg_booking_consent_no_update
            BEFORE UPDATE ON booking_activity_consent_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity consent events are append-only'");
        $pdo->exec("CREATE TRIGGER trg_booking_consent_no_delete
            BEFORE DELETE ON booking_activity_consent_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity consent events are append-only'");
    }

    public function down(PDO $pdo): void
    {
        foreach ([
            'trg_booking_consent_no_delete',
            'trg_booking_consent_no_update',
            'trg_booking_events_no_delete',
            'trg_booking_events_no_update',
        ] as $trigger) {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
