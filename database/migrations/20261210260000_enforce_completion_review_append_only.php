<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TRIGGER booking_completion_reviews_reject_update
            BEFORE UPDATE ON booking_completion_reviews FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Booking completion reviews are append-only'");
        $pdo->exec("CREATE TRIGGER booking_completion_reviews_reject_delete
            BEFORE DELETE ON booking_completion_reviews FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Booking completion reviews are append-only'");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TRIGGER IF EXISTS booking_completion_reviews_reject_delete');
        $pdo->exec('DROP TRIGGER IF EXISTS booking_completion_reviews_reject_update');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
