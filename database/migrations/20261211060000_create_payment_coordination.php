<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $tables = [
            "CREATE TABLE payment_method_approvals (
                id CHAR(36) NOT NULL PRIMARY KEY,
                method_code VARCHAR(32) NOT NULL,
                provider_name VARCHAR(120) NOT NULL,
                jurisdiction_code CHAR(2) NOT NULL,
                legal_entity VARCHAR(190) NOT NULL,
                activity_scope VARCHAR(500) NOT NULL,
                evidence_reference VARCHAR(512) NOT NULL,
                policy_version VARCHAR(32) NOT NULL,
                logo_asset_path VARCHAR(255) NULL,
                logo_alt_text VARCHAR(160) NULL,
                logo_asset_sha256 CHAR(64) NULL,
                logo_license_reference VARCHAR(512) NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
                effective_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                created_by CHAR(36) NOT NULL,
                reviewed_by CHAR(36) NULL,
                reviewed_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_payment_approval_scope (method_code, jurisdiction_code, status, effective_at, expires_at),
                CONSTRAINT fk_payment_approval_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_approval_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE booking_payment_terms (
                id CHAR(36) NOT NULL PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                client_user_id CHAR(36) NOT NULL,
                legal_entity VARCHAR(190) NOT NULL,
                currency_code CHAR(3) NOT NULL,
                total_amount_minor BIGINT UNSIGNED NOT NULL,
                deposit_amount_minor BIGINT UNSIGNED NOT NULL,
                deposit_due_at DATETIME NOT NULL,
                balance_due_condition VARCHAR(255) NOT NULL,
                cancellation_terms TEXT NOT NULL,
                reschedule_terms TEXT NOT NULL,
                refund_terms TEXT NOT NULL,
                policy_version VARCHAR(32) NOT NULL,
                agreed_by CHAR(36) NOT NULL,
                acknowledged_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_booking_payment_terms_booking (booking_id),
                KEY idx_payment_terms_client (client_user_id, created_at),
                CONSTRAINT fk_payment_terms_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_terms_client FOREIGN KEY (client_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_terms_agreed_by FOREIGN KEY (agreed_by) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE private_payment_instructions (
                id CHAR(36) NOT NULL PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                terms_id CHAR(36) NOT NULL,
                approval_id CHAR(36) NOT NULL,
                recipient_user_id CHAR(36) NOT NULL,
                issued_by CHAR(36) NOT NULL,
                instruction_ciphertext LONGTEXT NOT NULL,
                key_version VARCHAR(32) NOT NULL,
                expires_at DATETIME NOT NULL,
                revoked_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                KEY idx_payment_instruction_recipient (recipient_user_id, expires_at, revoked_at),
                KEY idx_payment_instruction_booking (booking_id, created_at),
                CONSTRAINT fk_payment_instruction_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_instruction_terms FOREIGN KEY (terms_id) REFERENCES booking_payment_terms(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_instruction_approval FOREIGN KEY (approval_id) REFERENCES payment_method_approvals(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_instruction_recipient FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_instruction_issuer FOREIGN KEY (issued_by) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE payment_receipt_submissions (
                id CHAR(36) NOT NULL PRIMARY KEY,
                instruction_id CHAR(36) NOT NULL,
                booking_id CHAR(36) NOT NULL,
                submitted_by CHAR(36) NOT NULL,
                amount_minor BIGINT UNSIGNED NOT NULL,
                currency_code CHAR(3) NOT NULL,
                reference_ciphertext TEXT NOT NULL,
                key_version VARCHAR(32) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'SUBMITTED',
                reviewed_by CHAR(36) NULL,
                reviewed_at DATETIME NULL,
                decision_reason_code VARCHAR(64) NULL,
                created_at DATETIME NOT NULL,
                KEY idx_payment_receipt_booking (booking_id, status, created_at),
                CONSTRAINT fk_payment_receipt_instruction FOREIGN KEY (instruction_id) REFERENCES private_payment_instructions(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_receipt_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_receipt_submitter FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_receipt_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE payment_coordination_audit (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                actor_user_id CHAR(36) NULL,
                booking_id CHAR(36) NULL,
                instruction_id CHAR(36) NULL,
                event_code VARCHAR(64) NOT NULL,
                metadata_json JSON NOT NULL,
                occurred_at DATETIME NOT NULL,
                KEY idx_payment_audit_booking (booking_id, occurred_at),
                KEY idx_payment_audit_actor (actor_user_id, occurred_at),
                CONSTRAINT fk_payment_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_payment_audit_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_audit_instruction FOREIGN KEY (instruction_id) REFERENCES private_payment_instructions(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE payment_notification_outbox (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                recipient_user_id CHAR(36) NOT NULL,
                booking_id CHAR(36) NOT NULL,
                event_code VARCHAR(48) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                available_at DATETIME NOT NULL,
                claim_token CHAR(64) NULL,
                claimed_at DATETIME NULL,
                sent_at DATETIME NULL,
                last_error_code VARCHAR(64) NULL,
                failed_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                KEY idx_payment_notification_delivery (status, available_at),
                CONSTRAINT fk_payment_notification_recipient FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_payment_notification_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($tables as $sql) {
            $pdo->exec($sql);
        }

        $permissions = [
            ['payment.approval.manage', 'Submit written payment-provider approval evidence for independent review'],
            ['payment.approval.review', 'Independently approve or suspend written payment-provider approvals'],
            ['payment.instructions.manage', 'Issue and revoke private booking payment instructions'],
            ['payment.receipt.review', 'Review manually submitted payment receipts'],
        ];
        $insert = $pdo->prepare('INSERT IGNORE INTO permissions (permission_key, description, requires_mfa) VALUES (:key, :description, 1)');
        foreach ($permissions as [$key, $description]) {
            $insert->execute(['key' => $key, 'description' => $description]);
        }
        $roles = [
            'finance_operator' => ['payment.approval.manage', 'payment.instructions.manage', 'payment.receipt.review'],
            'super_admin' => ['payment.approval.manage', 'payment.approval.review', 'payment.instructions.manage', 'payment.receipt.review'],
        ];
        $link = $pdo->prepare(
            'INSERT IGNORE INTO role_permissions (role_id, permission_id)
             SELECT r.id, p.id FROM roles r CROSS JOIN permissions p
             WHERE r.role_slug = :role AND p.permission_key = :permission'
        );
        foreach ($roles as $role => $keys) {
            foreach ($keys as $key) {
                $link->execute(['role' => $role, 'permission' => $key]);
            }
        }
    }

    public function down(PDO $pdo): void
    {
        foreach (['payment_notification_outbox', 'payment_coordination_audit', 'payment_receipt_submissions', 'private_payment_instructions', 'booking_payment_terms', 'payment_method_approvals'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
        $pdo->exec("DELETE rp FROM role_permissions rp INNER JOIN permissions p ON p.id = rp.permission_id WHERE p.permission_key LIKE 'payment.%'");
        $pdo->exec("DELETE FROM permissions WHERE permission_key LIKE 'payment.%'");
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
