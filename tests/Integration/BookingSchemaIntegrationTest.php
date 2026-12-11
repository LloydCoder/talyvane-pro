<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Booking\BookingRepository;
use Talyvane\Booking\BookingPrivacyRetentionService;
use Talyvane\Identity\Authorization\AuthorizationService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'private booking migration creates the canonical InnoDB booking domain' => static function (): void {
        $pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                getenv('DB_HOST'),
                (int) (getenv('DB_PORT') ?: 3306),
                getenv('DB_NAME')
            ),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $runner = new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations');
        $runner->migrate();

        // Simulate an interrupted deployment that changed an explicitly resumable
        // migration after it was recorded. The runner must replay its idempotent DDL
        // and refresh the checksum rather than refusing deployment.
        $pdo->prepare(
            "UPDATE app_migrations SET checksum = :checksum
             WHERE migration = '20261210160000_create_private_booking_domain'"
        )->execute(['checksum' => str_repeat('0', 64)]);
        $repaired = $runner->migrate();
        if (!in_array('20261210160000_create_private_booking_domain', $repaired, true)) {
            throw new RuntimeException('A changed resumable migration must be replayed and repaired.');
        }

        $expected = [
            'booking_requests',
            'booking_events',
            'booking_idempotency',
            'booking_availability_windows',
            'booking_availability_holds',
            'booking_policy_acknowledgements',
            'booking_safeguarding_reviews',
            'booking_notification_outbox',
            'booking_activity_consent_events',
            'booking_offers',
            'booking_completion_reviews',
            'booking_privacy_hold_events',
        ];
        $query = $pdo->prepare(
            'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(',', array_fill(0, count($expected), '?')) . ')'
        );
        $query->execute($expected);
        $tables = $query->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($expected as $table) {
            if (($tables[$table] ?? null) !== 'InnoDB') {
                throw new RuntimeException('Booking table missing or not transactional: ' . $table);
            }
        }

        $holdRequestIndex = $pdo->prepare(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'booking_availability_holds'
               AND INDEX_NAME = 'idx_booking_hold_request'
               AND COLUMN_NAME = 'booking_id'
               AND SEQ_IN_INDEX = 1"
        );
        $holdRequestIndex->execute();
        if ($holdRequestIndex->fetchColumn() === false) {
            throw new RuntimeException('The booking hold request foreign key must retain a supporting leading-column index.');
        }

        $columns = $pdo->query('SHOW COLUMNS FROM booking_requests')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['private_payload_ciphertext', 'private_payload_key_version', 'private_payload_purged_at', 'privacy_hold_at', 'client_user_id', 'status'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException('Booking request schema is missing column: ' . $column);
            }
        }

        $eventIndexes = $pdo->query('SHOW INDEX FROM booking_events')->fetchAll(PDO::FETCH_ASSOC);
        $hasSequenceGuard = false;
        foreach ($eventIndexes as $index) {
            if ($index['Key_name'] === 'uq_booking_event_sequence' && (int) $index['Non_unique'] === 0) {
                $hasSequenceGuard = true;
                break;
            }
        }
        if (!$hasSequenceGuard) {
            throw new RuntimeException('Booking event ledger must enforce unique sequence numbers per request.');
        }
        // Audit ledgers are append-only through application services. Database-level
        // UPDATE/DELETE privilege separation is a deployment hardening requirement;
        // trigger creation is not portable under the shared-host MySQL binary-log privilege model.
        $consentColumns = $pdo->query('SHOW COLUMNS FROM booking_activity_consent_events')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['consent_id', 'booking_id', 'actor_user_id', 'activity_code', 'event_type', 'policy_version', 'occurred_at'] as $column) {
            if (!in_array($column, $consentColumns, true)) {
                throw new RuntimeException('Activity consent event schema is missing column: ' . $column);
            }
        }

        $outboxColumns = $pdo->query('SHOW COLUMNS FROM booking_notification_outbox')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['claim_token', 'claimed_at', 'attempts', 'available_at', 'status', 'last_error_code', 'failed_at'] as $column) {
            if (!in_array($column, $outboxColumns, true)) {
                throw new RuntimeException('Booking outbox schema is missing lease/retry column: ' . $column);
            }
        }
        $privacyHoldColumns = $pdo->query('SHOW COLUMNS FROM booking_privacy_hold_events')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['id', 'booking_id', 'sequence_number', 'actor_user_id', 'event_type', 'reason_code', 'occurred_at'] as $column) {
            if (!in_array($column, $privacyHoldColumns, true)) {
                throw new RuntimeException('Privacy hold audit schema is missing column: ' . $column);
            }
        }
        $privacyHoldIndexes = $pdo->query('SHOW INDEX FROM booking_privacy_hold_events')->fetchAll(PDO::FETCH_ASSOC);
        $hasPrivacyHoldSequenceGuard = false;
        foreach ($privacyHoldIndexes as $index) {
            if ($index['Key_name'] === 'uq_booking_privacy_hold_sequence' && (int) $index['Non_unique'] === 0) {
                $hasPrivacyHoldSequenceGuard = true;
                break;
            }
        }
        if (!$hasPrivacyHoldSequenceGuard) {
            throw new RuntimeException('Privacy hold history must enforce unique per-booking event sequence numbers.');
        }

        $privacyPermission = $pdo->query(
            "SELECT p.requires_mfa
             FROM permissions p
             INNER JOIN role_permissions rp ON rp.permission_id = p.id
             INNER JOIN roles r ON r.id = rp.role_id
             WHERE p.permission_key = 'booking.privacy.manage'
               AND r.role_slug = 'security_administrator'"
        )->fetchColumn();
        if ((int) $privacyPermission !== 1) {
            throw new RuntimeException('Privacy hold management must be explicitly granted and MFA-gated.');
        }

        $offerColumns = $pdo->query('SHOW COLUMNS FROM booking_offers')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['id', 'booking_id', 'companion_profile_id', 'offered_by_user_id', 'status', 'expires_at', 'responded_at', 'reason_code'] as $column) {
            if (!in_array($column, $offerColumns, true)) {
                throw new RuntimeException('Booking offer schema is missing column: ' . $column);
            }
        }

        $permission = $pdo->query(
            "SELECT p.requires_mfa
             FROM permissions p
             INNER JOIN role_permissions rp ON rp.permission_id = p.id
             INNER JOIN roles r ON r.id = rp.role_id
             WHERE p.permission_key = 'booking.manage' AND r.role_slug = 'concierge_operator'"
        )->fetchColumn();
        if ((int) $permission !== 1) {
            throw new RuntimeException('Concierge booking management must be explicitly granted and MFA-gated.');
        }

        $repository = new BookingRepository($pdo, new AuthorizationService($pdo));
        $clientId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $clientEmail = 'booking-rate-' . bin2hex(random_bytes(5)) . '@example.test';
        $insertClient = $pdo->prepare(
            "INSERT INTO users (id, email, email_normalized, password_hash, status, email_verified_at, created_at, updated_at)
             VALUES (:id, :email, :normalized, :hash, 'ACTIVE', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        );
        $insertClient->execute([
            'id' => $clientId,
            'email' => $clientEmail,
            'normalized' => strtolower($clientEmail),
            'hash' => str_repeat('x', 60),
        ]);
        $fingerprint = hash('sha256', 'canonical-private-payload');
        $firstId = $repository->createDraft(
            $clientId, 'DINNER', 'NG', 'Africa/Lagos', 'IDEMPOTENCY_RETRY',
            'ciphertext-with-nonce-one', 'v1', null, $fingerprint
        );
        $retryId = $repository->createDraft(
            $clientId, 'DINNER', 'NG', 'Africa/Lagos', 'IDEMPOTENCY_RETRY',
            'ciphertext-with-nonce-two', 'v2', null, $fingerprint
        );
        if (!hash_equals($firstId, $retryId)) {
            throw new RuntimeException('A retry with the same canonical payload must return the original booking despite fresh ciphertext.');
        }
        $differentPayloadRejected = false;
        try {
            $repository->createDraft(
                $clientId, 'DINNER', 'NG', 'Africa/Lagos', 'IDEMPOTENCY_RETRY',
                'different-ciphertext', 'v2', null, hash('sha256', 'different-private-payload')
            );
        } catch (DomainException) {
            $differentPayloadRejected = true;
        }
        if (!$differentPayloadRejected) {
            throw new RuntimeException('An idempotency key must reject a different private payload.');
        }
        for ($index = 0; $index < 9; ++$index) {
            $repository->createDraft(
                $clientId,
                'DINNER',
                'NG',
                'Africa/Lagos',
                'RATE_LIMIT_' . $index
            );
        }
        $rateLimited = false;
        try {
            $repository->createDraft(
                $clientId,
                'DINNER',
                'NG',
                'Africa/Lagos',
                'RATE_LIMIT_BLOCKED'
            );
        } catch (DomainException) {
            $rateLimited = true;
        }
        if (!$rateLimited) {
            throw new RuntimeException('Private enquiry intake must enforce the per-client hourly rate limit.');
        }
        $secondBooking = $pdo->prepare(
            'SELECT id FROM booking_requests WHERE client_user_id = :user AND id <> :first ORDER BY id LIMIT 1'
        );
        $secondBooking->execute(['user' => $clientId, 'first' => $firstId]);
        $secondBookingId = (string) $secondBooking->fetchColumn();
        $thirdBooking = $pdo->prepare(
            'SELECT id FROM booking_requests WHERE client_user_id = :user AND id NOT IN (:first, :second) ORDER BY id LIMIT 1'
        );
        $thirdBooking->execute(['user' => $clientId, 'first' => $firstId, 'second' => $secondBookingId]);
        $thirdBookingId = (string) $thirdBooking->fetchColumn();
        $pdo->prepare(
            "UPDATE booking_requests SET status = 'CANCELLED',
             requested_end_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY),
             created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 DAY)
             WHERE id = :id"
        )->execute(['id' => $firstId]);
        $retention = new BookingPrivacyRetentionService($pdo, 1);
        $pdo->beginTransaction();
        if ($retention->purgeDue(10) !== 1) {
            throw new RuntimeException('Retention worker must purge only payloads beyond the configured retention period.');
        }
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Retention worker must preserve a caller-owned transaction.');
        }
        $pdo->commit();
        $purged = $pdo->prepare(
            'SELECT private_payload_ciphertext, private_payload_key_version, private_payload_purged_at
             FROM booking_requests WHERE id = :id'
        );
        $purged->execute(['id' => $firstId]);
        $purgedRow = $purged->fetch(PDO::FETCH_ASSOC);
        if (!is_array($purgedRow) || $purgedRow['private_payload_ciphertext'] !== null
            || $purgedRow['private_payload_key_version'] !== null || $purgedRow['private_payload_purged_at'] === null) {
            throw new RuntimeException('Retention must erase ciphertext and key metadata while preserving a purge audit timestamp.');
        }
        $pdo->prepare(
            "UPDATE booking_requests SET status = 'CANCELLED', private_payload_ciphertext = 'hold-ciphertext',
             private_payload_key_version = 'v1', privacy_hold_at = UTC_TIMESTAMP()
             WHERE id = :id"
        )->execute(['id' => $thirdBookingId]);
        $pdo->prepare(
            "UPDATE booking_requests SET status = 'CANCELLED', private_payload_ciphertext = 'erase-ciphertext',
             private_payload_key_version = 'v1' WHERE id = :id"
        )->execute(['id' => $secondBookingId]);
        $pdo->beginTransaction();
        if ($retention->purgeForUser($clientId) !== 1) {
            throw new RuntimeException('Erasure must purge eligible private payloads while preserving records under legal hold.');
        }
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Erasure purge must preserve a caller-owned transaction.');
        }
        $pdo->commit();
        $holdPayload = $pdo->prepare('SELECT private_payload_ciphertext FROM booking_requests WHERE id = :id');
        $holdPayload->execute(['id' => $thirdBookingId]);
        if ($holdPayload->fetchColumn() !== 'hold-ciphertext') {
            throw new RuntimeException('An active legal hold must prevent private-payload erasure.');
        }

        foreach (['CONFIRMED', 'COMPLETED'] as $protectedState) {
            try {
                $repository->transition(
                    '00000000-0000-4000-8000-000000000000',
                    '00000000-0000-4000-8000-000000000001',
                    'CONCIERGE',
                    $protectedState,
                    ['client_age_verified' => true, 'companion_age_verified' => true]
                );
            } catch (DomainException $exception) {
                if (!str_contains($exception->getMessage(), 'dedicated verified workflow coordinators')) {
                    throw $exception;
                }
                continue;
            }
            throw new RuntimeException('Direct repository transitions must not bypass verified confirmation/completion coordinators.');
        }
    },
];
