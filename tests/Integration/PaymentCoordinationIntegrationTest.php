<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'phase seven payment schema is encrypted scoped and MFA gated' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();

        try {
        $expected = [
            'payment_method_approvals',
            'booking_payment_terms',
            'private_payment_instructions',
            'payment_receipt_submissions',
            'payment_coordination_audit',
            'payment_notification_outbox',
        ];
        $query = $pdo->prepare(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(',', array_fill(0, count($expected), '?')) . ')'
        );
        $query->execute($expected);
        $tables = $query->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($expected as $table) {
            if (($tables[$table] ?? null) !== 'InnoDB') {
                throw new RuntimeException('Payment coordination table missing or not transactional: ' . $table);
            }
        }

        $approvalColumns = $pdo->query('SHOW COLUMNS FROM payment_method_approvals')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['created_by', 'reviewed_by', 'reviewed_at', 'evidence_reference', 'jurisdiction_code', 'legal_entity', 'activity_scope'] as $column) {
            if (!in_array($column, $approvalColumns, true)) {
                throw new RuntimeException('Payment approval registry is missing independent-review scope: ' . $column);
            }
        }

        $instructionColumns = $pdo->query('SHOW COLUMNS FROM private_payment_instructions')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['instruction_ciphertext', 'key_version', 'recipient_user_id', 'expires_at', 'revoked_at', 'approval_id'] as $column) {
            if (!in_array($column, $instructionColumns, true)) {
                throw new RuntimeException('Private payment instruction schema is missing: ' . $column);
            }
        }
        foreach (['wallet_address', 'bank_account_number', 'card_number', 'cvv', 'instruction_text'] as $forbidden) {
            if (in_array($forbidden, $instructionColumns, true)) {
                throw new RuntimeException('Private payment instructions must not have plaintext secret columns.');
            }
        }

        $outboxColumns = $pdo->query('SHOW COLUMNS FROM payment_notification_outbox')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['attempts', 'available_at', 'claim_token', 'claimed_at', 'sent_at', 'last_error_code', 'failed_at'] as $column) {
            if (!in_array($column, $outboxColumns, true)) {
                throw new RuntimeException('Payment notification outbox is missing retry/lease column: ' . $column);
            }
        }

        $permissions = $pdo->query(
            "SELECT p.permission_key, p.requires_mfa, r.role_slug
             FROM permissions p INNER JOIN role_permissions rp ON rp.permission_id = p.id
             INNER JOIN roles r ON r.id = rp.role_id
             WHERE p.permission_key LIKE 'payment.%'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        foreach ($permissions as $permission) {
            $allowedRoles = $permission['permission_key'] === 'payment.approval.review'
                ? ['super_admin']
                : ['finance_operator', 'super_admin'];
            if ((int) $permission['requires_mfa'] !== 1
                || !in_array($permission['role_slug'], $allowedRoles, true)) {
                throw new RuntimeException('Payment coordination permissions must be MFA-gated and narrowly assigned.');
            }
            $seen[$permission['permission_key']] = true;
        }
        foreach (['payment.approval.manage', 'payment.approval.review', 'payment.instructions.manage', 'payment.receipt.review'] as $key) {
            if (!isset($seen[$key])) {
                throw new RuntimeException('Missing MFA-gated payment permission: ' . $key);
            }
        }
        } finally {
            $directory = dirname(__DIR__, 2) . '/database/migrations/';
            foreach ([
                '20261211060000_create_payment_coordination',
                '20261210290000_create_session_csrf_tokens',
                '20261210280000_add_booking_outbox_dead_letter_metadata',
                '20261210270000_add_booking_private_retention_controls',
                '20261210250000_create_booking_completion_reviews',
                '20261210230000_create_booking_offers',
                '20261210200000_add_booking_outbox_claim_leases',
                '20261210220000_add_booking_manage_permission',
                '20261210190000_create_booking_activity_consent_events',
                '20261210310000_create_booking_privacy_hold_events',
                '20261210160000_create_private_booking_domain',
                '20261210140000_verification_operations',
                '20261210130000_create_companion_profile_domain',
                '20261210110000_create_identity_access_schema',
            ] as $migrationName) {
                $migration = require $directory . $migrationName . '.php';
                $migration->down($pdo);
            }
            $removeLedger = $pdo->prepare('DELETE FROM app_migrations WHERE migration = :migration');
            foreach ([
                '20261211060000_create_payment_coordination',
                '20261210290000_create_session_csrf_tokens',
                '20261210280000_add_booking_outbox_dead_letter_metadata',
                '20261210270000_add_booking_private_retention_controls',
                '20261210250000_create_booking_completion_reviews',
                '20261210230000_create_booking_offers',
                '20261210200000_add_booking_outbox_claim_leases',
                '20261210220000_add_booking_manage_permission',
                '20261210190000_create_booking_activity_consent_events',
                '20261210310000_create_booking_privacy_hold_events',
                '20261210160000_create_private_booking_domain',
                '20261210140000_verification_operations',
                '20261210130000_create_companion_profile_domain',
                '20261210110000_create_identity_access_schema',
            ] as $migrationName) {
                $removeLedger->execute(['migration' => $migrationName]);
            }
        }
    },
];
