<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Payments\PaymentCoordinationPolicy;
use Talyvane\Payments\PaymentCoordinationService;
use Talyvane\Payments\PaymentPayloadCipher;
use Talyvane\Payments\PublicPaymentMethodLogoQuery;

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
        foreach (['created_by', 'reviewed_by', 'reviewed_at', 'evidence_reference', 'jurisdiction_code', 'legal_entity', 'activity_scope', 'logo_asset_path', 'logo_alt_text', 'logo_asset_sha256', 'logo_license_reference'] as $column) {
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
        $jurisdictionPolicyIds = [];
        $lifecycleApprovalId = null;
        $bookingId = null;
        $clientId = null;
        $receiptId = null;
        $instructionId = null;
        $logoFile = null;
        $logoDirectory = dirname(__DIR__, 2) . '/public/assets/payment-methods';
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
            $jurisdictionPolicyId = $uuid();
            $policyDate = gmdate('Y-m-d H:i:s', $now);
            $policyDate = gmdate('Y-m-d H:i:s', $now);
            $pdo->prepare(
                "INSERT INTO reference_countries
                 (country_code,alpha3_code,numeric_code,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
                 VALUES ('NG','NGA','566',1,'test-fixture','https://example.test/countries',:checksum,'Synthetic fixture only',:imported)"
            )->execute(['checksum' => str_repeat('a', 64), 'imported' => $policyDate]);
            $insertJurisdictionPolicy = $pdo->prepare(
                "INSERT INTO jurisdiction_service_policies
                 (id,jurisdiction_code,jurisdiction_level,service_code,policy_version,status,effective_from,
                  legal_evidence_reference,evidence_expires_at,created_by,approved_by,approval_reason,
                  created_at,submitted_at,approved_at)
                 VALUES (:id,'NG','COUNTRY',:service,1,'APPROVED',:effective,
                         'controlled://phase8/payment-test',:expires,:creator,:approver,
                         'Integration fixture',:created,:submitted,:approved)"
            );
            foreach (['PAYMENTS', 'BOOKING'] as $serviceCode) {
                $policyId = $serviceCode === 'PAYMENTS' ? $uuid() : $uuid();
                $jurisdictionPolicyIds[] = $policyId;
                $insertJurisdictionPolicy->execute([
                    'id' => $policyId, 'service' => $serviceCode,
                    'effective' => gmdate('Y-m-d H:i:s', $now - 60),
                    'expires' => gmdate('Y-m-d H:i:s', $now + 86400),
                    'creator' => $adminIds[0], 'approver' => $adminIds[1],
                    'created' => $policyDate, 'submitted' => $policyDate, 'approved' => $policyDate,
                ]);
            }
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

            $lifecycleApproval = $input;
            $lifecycleApproval['provider_name'] = 'Verified Test Bank';
            $lifecycleApproval['evidence_reference'] = 'evidence-vault://phase7/lifecycle';
            if (!is_dir($logoDirectory) && !mkdir($logoDirectory, 0755, true) && !is_dir($logoDirectory)) {
                throw new RuntimeException('Unable to create temporary payment mark test directory.');
            }
            $logoFileName = 'phase7-test-' . bin2hex(random_bytes(4)) . '.png';
            $logoFile = $logoDirectory . '/' . $logoFileName;
            $logoBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/kXcAAAAASUVORK5CYII=', true);
            if (!is_string($logoBytes) || file_put_contents($logoFile, $logoBytes) !== strlen($logoBytes)) {
                throw new RuntimeException('Unable to write temporary payment mark test asset.');
            }
            $lifecycleApproval['logo_asset_path'] = '/assets/payment-methods/' . $logoFileName;
            $lifecycleApproval['logo_alt_text'] = 'Verified Test Bank';
            $lifecycleApproval['logo_asset_sha256'] = hash('sha256', $logoBytes);
            $lifecycleApproval['logo_license_reference'] = 'brand-rights-vault://phase7/test';
            $lifecycleApprovalId = $service->recordApproval($sessionTokens[0], $lifecycleApproval, $now);
            $service->approveApproval($sessionTokens[1], $lifecycleApprovalId, $now);
            $logoQuery = new PublicPaymentMethodLogoQuery($pdo, dirname(__DIR__, 2) . '/public');
            $approvedMarks = $logoQuery->approved('NG', $input['legal_entity'], $input['activity_scope'], $now);
            if (count($approvedMarks) !== 1 || $approvedMarks[0]['asset_url'] !== $lifecycleApproval['logo_asset_path']) {
                throw new RuntimeException('Only independently approved, licensed and hash-verified payment marks may render publicly.');
            }
            file_put_contents($logoFile, 'tampered asset bytes');
            if ($logoQuery->approved('NG', $input['legal_entity'], $input['activity_scope'], $now) !== []) {
                throw new RuntimeException('Tampered payment mark assets must fail closed.');
            }
            file_put_contents($logoFile, $logoBytes);
            if (count($service->adminActiveApprovals($sessionTokens[1], $now)) !== 1) {
                throw new RuntimeException('The MFA reviewer must be able to inspect active provider approvals.');
            }

            $clientId = $uuid();
            $clientEmail = 'phase7-client-' . bin2hex(random_bytes(6)) . '@example.test';
            $date = gmdate('Y-m-d H:i:s', $now);
            $insertUser->execute([
                'id' => $clientId, 'email' => $clientEmail, 'normalized' => $clientEmail,
                'verified' => $date, 'created' => $date, 'updated' => $date,
            ]);
            $clientToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $pdo->prepare(
                'INSERT INTO auth_sessions (id,user_id,token_hash,csrf_hash,auth_level,created_at,last_activity_at,expires_at)
                 VALUES (:id,:user,:token,:csrf,1,:created,:activity,:expires)'
            )->execute([
                'id' => $uuid(), 'user' => $clientId, 'token' => hash('sha256', $clientToken),
                'csrf' => hash('sha256', random_bytes(32)), 'created' => $date, 'activity' => $date,
                'expires' => gmdate('Y-m-d H:i:s', $now + 3600),
            ]);
            $bookingId = $uuid();
            $pdo->prepare(
                "INSERT INTO booking_requests
                 (id,client_user_id,status,service_code,jurisdiction_code,timezone_name,created_at,updated_at)
                 VALUES (:id,:client,'CONFIRMED','DINNER_DATES','NG','Africa/Lagos',:created,:updated)"
            )->execute(['id' => $bookingId, 'client' => $clientId, 'created' => $date, 'updated' => $date]);

            $termsId = $service->createTerms($sessionTokens[0], $bookingId, [
                'currency_code' => 'NGN',
                'total_amount_minor' => 1000000,
                'deposit_amount_minor' => 500000,
                'deposit_due_at' => gmdate('Y-m-d H:i:s', $now + 1800),
                'balance_due_condition' => 'The remaining balance is due after the scheduled appointment and completion of the agreed service.',
                'cancellation_terms' => 'Cancellation terms are agreed privately before payment.',
                'reschedule_terms' => 'Rescheduling terms are agreed privately before payment.',
                'refund_terms' => 'Refund terms are agreed privately before payment.',
                'policy_version' => 'phase7-test-v1',
                'legal_entity' => $input['legal_entity'],
            ], $now);
            if (count($service->clientPaymentTermsList($clientToken, $now)) !== 1
                || $service->clientPaymentTerms($clientToken, $termsId, $now)['acknowledged_at'] !== null) {
                throw new RuntimeException('A client must only see their own private terms before acknowledgement.');
            }
            $setJurisdictionPolicies = static function (string $status) use ($pdo, $jurisdictionPolicyIds): void {
                $update = $pdo->prepare('UPDATE jurisdiction_service_policies SET status=:status WHERE id IN (:payments,:booking)');
                $update->execute(['status' => $status, 'payments' => $jurisdictionPolicyIds[0], 'booking' => $jurisdictionPolicyIds[1]]);
            };
            $setJurisdictionPolicies('SUSPENDED');
            if ($service->clientPaymentTermsList($clientToken, $now) !== []) {
                throw new RuntimeException('Suspended jurisdiction policy must hide private payment terms.');
            }
            foreach ([
                static fn () => $service->clientPaymentTerms($clientToken, $termsId, $now),
                static fn () => $service->acknowledgeTerms($clientToken, $termsId, $now),
            ] as $operation) {
                try {
                    $operation();
                    throw new RuntimeException('Private payment terms must fail closed after jurisdiction policy suspension.');
                } catch (DomainException) {
                    // Exact-scope policy denial is expected.
                }
            }
            $setJurisdictionPolicies('APPROVED');
            $service->acknowledgeTerms($clientToken, $termsId, $now);
            if ($service->clientPaymentTerms($clientToken, $termsId, $now)['acknowledged_at'] === null) {
                throw new RuntimeException('Client acknowledgement must be recorded before instructions can be issued.');
            }

            $instructionId = $service->issueInstructions(
                $sessionTokens[0],
                $bookingId,
                $lifecycleApprovalId,
                'Use only the verified business payment details supplied in this private booking instruction. Confirm the method with administration before paying.',
                $now + 3600,
                $now
            );
            $clientInstructions = $service->clientInstructionsList($clientToken, $now);
            if (count($clientInstructions) !== 1 || $clientInstructions[0]['id'] !== $instructionId) {
                throw new RuntimeException('Private instructions must be listed only for the booking recipient.');
            }
            $private = $service->clientInstructions($clientToken, $instructionId, $now);
            if (!str_contains($private['instructions'], 'verified business payment details')) {
                throw new RuntimeException('The authorized recipient must be able to retrieve decrypted private instructions.');
            }
            $setJurisdictionPolicies('SUSPENDED');
            if ($service->clientInstructionsList($clientToken, $now) !== []) {
                throw new RuntimeException('Suspended jurisdiction policy must hide private payment instructions.');
            }
            foreach ([
                static fn () => $service->clientInstructions($clientToken, $instructionId, $now),
                static fn () => $service->submitReceipt($clientToken, $instructionId, 1, 'NGN', 'BLOCKED-BY-JURISDICTION', $now),
            ] as $operation) {
                try {
                    $operation();
                    throw new RuntimeException('Private payment instruction access and receipt submission must fail closed after policy suspension.');
                } catch (DomainException) {
                    // Exact-scope policy denial is expected.
                }
            }
            $setJurisdictionPolicies('APPROVED');
            $otherClientId = $uuid();
            $otherEmail = 'phase7-other-client-' . bin2hex(random_bytes(6)) . '@example.test';
            $insertUser->execute([
                'id' => $otherClientId, 'email' => $otherEmail, 'normalized' => $otherEmail,
                'verified' => $date, 'created' => $date, 'updated' => $date,
            ]);
            $otherToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $pdo->prepare(
                'INSERT INTO auth_sessions (id,user_id,token_hash,csrf_hash,auth_level,created_at,last_activity_at,expires_at)
                 VALUES (:id,:user,:token,:csrf,1,:created,:activity,:expires)'
            )->execute([
                'id' => $uuid(), 'user' => $otherClientId, 'token' => hash('sha256', $otherToken),
                'csrf' => hash('sha256', random_bytes(32)), 'created' => $date, 'activity' => $date,
                'expires' => gmdate('Y-m-d H:i:s', $now + 3600),
            ]);
            try {
                $service->clientInstructions($otherToken, $instructionId, $now);
                throw new RuntimeException('A different client must not retrieve another booking payment instruction.');
            } catch (DomainException) {
                // Recipient-bound access is enforced.
            }

            $receiptId = $service->submitReceipt($clientToken, $instructionId, 500000, 'NGN', 'BANK-REF-TEST-001', $now);
            try {
                $service->submitReceipt($clientToken, $instructionId, 1, 'NGN', 'BANK-REF-TEST-002', $now);
                throw new RuntimeException('Cumulative submitted receipts must not exceed the agreed deposit.');
            } catch (DomainException $exception) {
                if (!str_contains($exception->getMessage(), 'cannot exceed')) throw $exception;
            }
            if ($service->adminPendingReceipts($sessionTokens[0], $now) !== []) {
                throw new RuntimeException('The instruction issuer must not review their own payment receipt.');
            }
            try {
                $service->adminReceiptDetail($sessionTokens[0], $receiptId, $now);
                throw new RuntimeException('The instruction issuer must not decrypt their own payment receipt.');
            } catch (DomainException) {
                // Receipt review is separated from instruction issuance.
            }
            try {
                $service->reviewReceipt($sessionTokens[0], $receiptId, true, 'SELF_REVIEW_BLOCKED', $now);
                throw new RuntimeException('The instruction issuer must not verify their own receipt.');
            } catch (DomainException) {
                // Independent review is enforced.
            }
            $setJurisdictionPolicies('SUSPENDED');
            if ($service->adminPendingReceipts($sessionTokens[1], $now) !== []) {
                throw new RuntimeException('Suspended jurisdiction policy must hide pending receipts from administration.');
            }
            try {
                $service->adminReceiptDetail($sessionTokens[1], $receiptId, $now);
                throw new RuntimeException('Receipt detail must be unavailable after jurisdiction policy suspension.');
            } catch (DomainException) {
                // Exact-scope policy denial is expected.
            }
            try {
                $service->reviewReceipt($sessionTokens[1], $receiptId, true, 'POLICY_SUSPENDED', $now);
                throw new RuntimeException('Receipt review must fail closed after jurisdiction policy suspension.');
            } catch (DomainException) {
                // Exact-scope policy denial is expected.
            }
            $setJurisdictionPolicies('APPROVED');
            if (count($service->adminPendingReceipts($sessionTokens[1], $now)) !== 1
                || $service->adminReceiptDetail($sessionTokens[1], $receiptId, $now)['reference'] !== 'BANK-REF-TEST-001') {
                throw new RuntimeException('Only an MFA administrator may access the manual receipt review queue and decrypted reference.');
            }
            $service->reviewReceipt($sessionTokens[1], $receiptId, true, 'PROVIDER_CONFIRMED', $now);
            $receiptStatus = $pdo->prepare('SELECT status FROM payment_receipt_submissions WHERE id=:id');
            $receiptStatus->execute(['id' => $receiptId]);
            if ($receiptStatus->fetchColumn() !== 'VERIFIED') {
                throw new RuntimeException('A receipt becomes verified only after an explicit manual administrator decision.');
            }
            $service->revokeInstructions($sessionTokens[0], $instructionId, 'ADMIN_REVOKED', $now);
            try {
                $service->clientInstructions($clientToken, $instructionId, $now);
                throw new RuntimeException('Revoked private payment instructions must no longer be retrievable.');
            } catch (DomainException) {
                // Revocation is enforced on every retrieval.
            }

            $secondInstructionId = $service->issueInstructions(
                $sessionTokens[0],
                $bookingId,
                $lifecycleApprovalId,
                'Use only the verified business payment details supplied in this private booking instruction. Confirm the method with administration before paying.',
                $now + 3600,
                $now + 1
            );
            $service->suspendApproval($sessionTokens[1], $lifecycleApprovalId, 'PROVIDER_APPROVAL_WITHDRAWN', $now + 2);
            if ($service->adminActiveApprovals($sessionTokens[1], $now + 2) !== []) {
                throw new RuntimeException('Suspended approvals must disappear from the active approval queue.');
            }
            if ($logoQuery->approved('NG', $input['legal_entity'], $input['activity_scope'], $now + 2) !== []) {
                throw new RuntimeException('Suspending provider approval must immediately remove its public payment mark.');
            }
            if ($service->clientInstructionsList($clientToken, $now + 2) !== []) {
                throw new RuntimeException('Suspending provider approval must revoke all active recipient instructions.');
            }
            $revoked = $pdo->prepare('SELECT revoked_at FROM private_payment_instructions WHERE id=:id');
            $revoked->execute(['id' => $secondInstructionId]);
            if ($revoked->fetchColumn() === null) {
                throw new RuntimeException('Provider approval suspension must persist instruction revocation.');
            }
        } finally {
            if (is_string($logoFile) && is_file($logoFile)) unlink($logoFile);
            if (is_dir($logoDirectory)) @rmdir($logoDirectory);
            if (is_string($bookingId)) {
                $pdo->prepare('DELETE FROM payment_notification_outbox WHERE booking_id=:booking')->execute(['booking' => $bookingId]);
                $pdo->prepare('DELETE FROM payment_coordination_audit WHERE booking_id=:booking')->execute(['booking' => $bookingId]);
                $pdo->prepare('DELETE FROM payment_receipt_submissions WHERE booking_id=:booking')->execute(['booking' => $bookingId]);
                $pdo->prepare('DELETE FROM private_payment_instructions WHERE booking_id=:booking')->execute(['booking' => $bookingId]);
                $pdo->prepare('DELETE FROM booking_payment_terms WHERE booking_id=:booking')->execute(['booking' => $bookingId]);
                $pdo->prepare('DELETE FROM booking_requests WHERE id=:booking')->execute(['booking' => $bookingId]);
            }
            if (is_string($lifecycleApprovalId)) {
                $pdo->prepare('DELETE FROM payment_method_approvals WHERE id=:id')->execute(['id' => $lifecycleApprovalId]);
            }
            if (is_string($receiptId)) {
                $pdo->prepare('DELETE FROM payment_receipt_submissions WHERE id=:id')->execute(['id' => $receiptId]);
            }
            if (is_string($instructionId)) {
                $pdo->prepare('DELETE FROM private_payment_instructions WHERE id=:id')->execute(['id' => $instructionId]);
            }
            if (is_string($approvalId)) {
                $pdo->prepare('DELETE FROM payment_method_approvals WHERE id=:id')->execute(['id' => $approvalId]);
            }
            if ($jurisdictionPolicyIds !== []) {
                $deletePolicyEvents = $pdo->prepare('DELETE FROM jurisdiction_policy_events WHERE policy_id=:id');
                $deletePolicy = $pdo->prepare('DELETE FROM jurisdiction_service_policies WHERE id=:id');
                foreach ($jurisdictionPolicyIds as $policyId) {
                    $deletePolicyEvents->execute(['id' => $policyId]);
                    $deletePolicy->execute(['id' => $policyId]);
                }
            }
            $deleteUser = $pdo->prepare('DELETE FROM users WHERE id=:id');
            foreach ($adminIds as $adminId) $deleteUser->execute(['id' => $adminId]);
            if (is_string($clientId)) $deleteUser->execute(['id' => $clientId]);
            if (isset($otherClientId) && is_string($otherClientId)) $deleteUser->execute(['id' => $otherClientId]);
        }
        } finally {
            $directory = dirname(__DIR__, 2) . '/database/migrations/';
            foreach ([
                '20261212100000_add_private_globalisation_financial_primitives',
                '20261212100000_create_reference_locale_display_names',
                '20261212110000_extend_currency_lifecycle_metadata',
            ] as $migrationName) {
                $migration = require $directory . $migrationName . '.php';
                $migration->down($pdo);
            }
            foreach ([
                '20261212110000_extend_currency_lifecycle_metadata',
                '20261212100000_create_reference_locale_display_names',
                '20261212100000_add_private_globalisation_financial_primitives',
                '20261212110000_extend_currency_lifecycle_metadata',
                '20261212100000_create_reference_locale_display_names',
                '20261212100000_add_private_globalisation_financial_primitives',
                '20261211150000_add_reference_data_permissions',
                '20261211140000_create_reference_dataset_imports',
                '20261211130000_add_jurisdiction_policy_permissions',
                '20261211120000_create_jurisdiction_policy_registry',
                '20261211080000_create_webauthn_credentials',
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
                '20261212110000_extend_currency_lifecycle_metadata',
                '20261212100000_create_reference_locale_display_names',
                '20261212100000_add_private_globalisation_financial_primitives',
                '20261211150000_add_reference_data_permissions',
                '20261211140000_create_reference_dataset_imports',
                '20261211130000_add_jurisdiction_policy_permissions',
                '20261211120000_create_jurisdiction_policy_registry',
                '20261211080000_create_webauthn_credentials',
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
