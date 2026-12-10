<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE booking_completion_reviews (
            id CHAR(36) NOT NULL PRIMARY KEY,
            booking_id CHAR(36) NOT NULL,
            reviewer_user_id CHAR(36) NOT NULL,
            outcome VARCHAR(16) NOT NULL,
            reason_code VARCHAR(64) NOT NULL,
            reviewed_at DATETIME NOT NULL,
            UNIQUE KEY uq_booking_completion_review (booking_id),
            CONSTRAINT fk_booking_completion_request FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
            CONSTRAINT fk_booking_completion_reviewer FOREIGN KEY (reviewer_user_id) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS booking_completion_reviews');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
