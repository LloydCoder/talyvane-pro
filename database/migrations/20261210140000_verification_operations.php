<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec(
            "ALTER TABLE verification_cases
             ADD COLUMN assigned_reviewer_id CHAR(36) NULL AFTER reviewed_by,
             ADD COLUMN assigned_at DATETIME NULL AFTER assigned_reviewer_id,
             ADD KEY idx_verification_assigned_queue (assigned_reviewer_id, status, created_at),
             ADD CONSTRAINT fk_verification_assigned_reviewer
                FOREIGN KEY (assigned_reviewer_id) REFERENCES users(id) ON DELETE SET NULL"
        );

        $pdo->exec(
            "CREATE TABLE verification_assignment_requests (
                id CHAR(36) NOT NULL PRIMARY KEY,
                case_id CHAR(36) NOT NULL,
                target_reviewer_id CHAR(36) NOT NULL,
                requested_by CHAR(36) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
                decided_by CHAR(36) NULL,
                created_at DATETIME NOT NULL,
                decided_at DATETIME NULL,
                KEY idx_verification_assignment_queue (status, created_at),
                KEY idx_verification_assignment_case (case_id, status),
                CONSTRAINT fk_verification_assignment_case FOREIGN KEY (case_id) REFERENCES verification_cases(id) ON DELETE CASCADE,
                CONSTRAINT fk_verification_assignment_target FOREIGN KEY (target_reviewer_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_verification_assignment_requester FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_verification_assignment_decider FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS verification_assignment_requests');
        $pdo->exec(
            "ALTER TABLE verification_cases
             DROP FOREIGN KEY fk_verification_assigned_reviewer,
             DROP INDEX idx_verification_assigned_queue,
             DROP COLUMN assigned_at,
             DROP COLUMN assigned_reviewer_id"
        );
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
