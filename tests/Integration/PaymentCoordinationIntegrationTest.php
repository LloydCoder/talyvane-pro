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
            if ((int) $permission['requires_mfa'] !== 1
                || !in_array($permission['role_slug'], ['finance_operator', 'super_admin'], true)) {
                throw new RuntimeException('Payment coordination permissions must be MFA-gated and narrowly assigned.');
            }
            $seen[$permission['permission_key']] = true;
        }
        foreach (['payment.approval.manage', 'payment.instructions.manage', 'payment.receipt.review'] as $key) {
            if (!isset($seen[$key])) {
                throw new RuntimeException('Missing MFA-gated payment permission: ' . $key);
            }
        }
    },
];
