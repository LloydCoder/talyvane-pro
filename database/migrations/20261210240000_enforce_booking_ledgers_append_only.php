<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TRIGGER booking_events_reject_update
            BEFORE UPDATE ON booking_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Booking event ledger is append-only'");
        $pdo->exec("CREATE TRIGGER booking_events_reject_delete
            BEFORE DELETE ON booking_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Booking event ledger is append-only'");
        $pdo->exec("CREATE TRIGGER booking_activity_consent_reject_update
            BEFORE UPDATE ON booking_activity_consent_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity consent ledger is append-only'");
        $pdo->exec("CREATE TRIGGER booking_activity_consent_reject_delete
            BEFORE DELETE ON booking_activity_consent_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Activity consent ledger is append-only'");
    }

    public function down(PDO $pdo): void
    {
        foreach ([
            'booking_activity_consent_reject_delete',
            'booking_activity_consent_reject_update',
            'booking_events_reject_delete',
            'booking_events_reject_update',
        ] as $trigger) {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
