<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Payments\PaymentCoordinationPolicy;
use Talyvane\Payments\PaymentCoordinationService;
use Talyvane\Payments\PaymentPayloadCipher;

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

        $uuid = static function (): string {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
            $hex = bin2hex($bytes);
            return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
        };
        $now = time();
        $adminIds = [$uuid(), $uuid()];
        $approvalId = null;
        try {
            $insertUser = $pdo->prepare(
                "INSERT INTO users (id,email,email_normalized,password_hash,status,email_verified_at,created_at,updated_at)
                 VALUES (:id,:email,:normalized,'test-only-hash','ACTIVE',:verified,:created,:updated)"
            );
            $role = $pdo->query("SELECT id FROM roles WHERE role_slug='super_admin'")->fetchColumn();
            if (!is_string($role) && !is_int($role)) {
                throw new RuntimeException('Super administrator role is required for dual-control verification.');
            }
            $sessionTokens = [];
            foreach ($adminIds as $index => $adminId) {
                $email = 'phase7-approval-' . bin2hex(random_bytes(6)) . '@example.test';
                $date = gmdate('Y-m-d H:i:s', $now);
                $insertUser->execute(['id' => $adminId, 'email' => $email, 'normalized' => $email, 'verified' => $date, 'created' => $date, 'updated' => $date]);
                $pdo->prepare("INSERT INTO user_roles (user_id,role_id,scope_type,scope_id) VALUES (:user,:role,'global',NULL)")
                    ->execute(['user' => $adminId, 'role' => $role]);
                $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $sessionTokens[] = $token;
                $pdo->prepare(
                    'INSERT INTO auth_sessions (id,user_id,token_hash,csrf_hash,auth_level,created_at,last_activity_at,expires_at)
                     VALUES (:id,:user,:token,:csrf,2,:created,:activity,:expires)'
                )->execute([
                    'id' => $uuid(), 'user' => $adminId, 'token' => hash('sha256', $token),
                    'csrf' => hash('sha256', random_bytes(32)), 'created' => $date, 'activity' => $date,
                    'expires' => gmdate('Y-m-d H:i:s', $now + 3600),
                ]);
            }
            $sessions = new SessionService($pdo);
            $authorization = new AuthorizationService($pdo);
            $service = new PaymentCoordinationService(
                $pdo, $sessions, $authorization,
                new PaymentPayloadCipher(['test-v1' => random_bytes(32)], 'test-v1'),
                new PaymentCoordinationPolicy()
            );
            $input = [
                'method_code' => 'BANK_TRANSFER',
                'provider_name' => 'Test Bank',
                'jurisdiction_code' => 'NG',
                'legal_entity' => 'Test Legal Entity Limited',
                'activity_scope' => 'DINNER_DATES',
                'evidence_reference' => 'evidence-vault://phase7/test-approval',
                'policy_version' => 'phase7-test-v1',
                'effective_at' => gmdate('Y-m-d H:i:s', $now - 60),
                'expires_at' => gmdate('Y-m-d H:i:s', $now + 3600),
            ];
            $approvalId = $service->recordApproval($sessionTokens[0], $input, $now);
            if ($service->publicApprovedMethods('NG', $input['legal_entity'], $input['activity_scope'], $now) !== []) {
                throw new RuntimeException('A submitted provider approval must remain hidden until independent review.');
            }
            if (count($service->adminPendingApprovals($sessionTokens[1], $now)) !== 1) {
                throw new RuntimeException('A distinct MFA administrator must be able to see the pending approval.');
            }
            try {
                $service->approveApproval($sessionTokens[0], $approvalId, $now);
                throw new RuntimeException('The approval submitter must not approve their own provider evidence.');
            } catch (DomainException $exception) {
                if (!str_contains($exception->getMessage(), 'different authorized administrator')) {
                    throw $exception;
                }
            }
            $service->approveApproval($sessionTokens[1], $approvalId, $now);
            if (count($service->publicApprovedMethods('NG', $input['legal_entity'], $input['activity_scope'], $now)) !== 1) {
                throw new RuntimeException('An independently approved exact scope should become eligible.');
            }
            $service->suspendApproval($sessionTokens[1], $approvalId, 'PROVIDER_SCOPE_REVIEW', $now);
            if ($service->publicApprovedMethods('NG', $input['legal_entity'], $input['activity_scope'], $now) !== []) {
                throw new RuntimeException('Suspending an approval must immediately remove it from eligible methods.');
            }
        } finally {
            if (is_string($approvalId)) {
                $pdo->prepare('DELETE FROM payment_method_approvals WHERE id=:id')->execute(['id' => $approvalId]);
            }
            $deleteUser = $pdo->prepare('DELETE FROM users WHERE id=:id');
            foreach ($adminIds as $adminId) $deleteUser->execute(['id' => $adminId]);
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
