<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Booking\BookingRepository;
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

        $columns = $pdo->query('SHOW COLUMNS FROM booking_requests')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['private_payload_ciphertext', 'private_payload_key_version', 'client_user_id', 'status'] as $column) {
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
        $triggerRows = $pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);
        $triggerNames = array_column($triggerRows, 'Trigger');
        foreach ([
            'booking_events_reject_update',
            'booking_events_reject_delete',
            'booking_activity_consent_reject_update',
            'booking_activity_consent_reject_delete',
            'booking_completion_reviews_reject_update',
            'booking_completion_reviews_reject_delete',
        ] as $triggerName) {
            if (!in_array($triggerName, $triggerNames, true)) {
                throw new RuntimeException('Missing append-only audit trigger: ' . $triggerName);
            }
        }

        $eventIdQuery = $pdo->prepare('SELECT id FROM booking_events WHERE booking_id = :booking ORDER BY id LIMIT 1');
        $eventIdQuery->execute(['booking' => $firstId]);
        $eventId = (int) $eventIdQuery->fetchColumn();
        foreach ([
            'UPDATE booking_events SET reason_code = \'TAMPERED\' WHERE id = ' . $eventId,
            'DELETE FROM booking_events WHERE id = ' . $eventId,
        ] as $statement) {
            $rejected = false;
            try {
                $pdo->exec($statement);
            } catch (PDOException) {
                $rejected = true;
            }
            if (!$rejected) {
                throw new RuntimeException('Booking event ledger must reject UPDATE and DELETE.');
            }
        }

        $consentId = '00000000-0000-4000-8000-000000000111';
        $pdo->prepare(
            "INSERT INTO booking_activity_consent_events
             (consent_id, booking_id, actor_user_id, activity_code, event_type, policy_version, occurred_at)
             VALUES (:consent, :booking, :actor, 'COMPANIONSHIP', 'GRANTED', 'schema-test', UTC_TIMESTAMP())"
        )->execute(['consent' => $consentId, 'booking' => $firstId, 'actor' => $clientId]);
        foreach ([
            "UPDATE booking_activity_consent_events SET event_type = 'WITHDRAWN' WHERE consent_id = '{$consentId}'",
            "DELETE FROM booking_activity_consent_events WHERE consent_id = '{$consentId}'",
        ] as $statement) {
            $rejected = false;
            try {
                $pdo->exec($statement);
            } catch (PDOException) {
                $rejected = true;
            }
            if (!$rejected) {
                throw new RuntimeException('Activity consent ledger must reject UPDATE and DELETE.');
            }
        }

        $completionReviewId = '00000000-0000-4000-8000-000000000112';
        $pdo->prepare(
            "INSERT INTO booking_completion_reviews
             (id, booking_id, reviewer_user_id, outcome, reason_code, reviewed_at)
             VALUES (:id, :booking, :reviewer, 'COMPLETED', 'SCHEMA_TEST', UTC_TIMESTAMP())"
        )->execute(['id' => $completionReviewId, 'booking' => $firstId, 'reviewer' => $clientId]);
        foreach ([
            "UPDATE booking_completion_reviews SET reason_code = 'TAMPERED' WHERE id = '{$completionReviewId}'",
            "DELETE FROM booking_completion_reviews WHERE id = '{$completionReviewId}'",
        ] as $statement) {
            $rejected = false;
            try {
                $pdo->exec($statement);
            } catch (PDOException) {
                $rejected = true;
            }
            if (!$rejected) {
                throw new RuntimeException('Completion review ledger must reject UPDATE and DELETE.');
            }
        }
        $consentColumns = $pdo->query('SHOW COLUMNS FROM booking_activity_consent_events')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['consent_id', 'booking_id', 'actor_user_id', 'activity_code', 'event_type', 'policy_version', 'occurred_at'] as $column) {
            if (!in_array($column, $consentColumns, true)) {
                throw new RuntimeException('Activity consent event schema is missing column: ' . $column);
            }
        }

        $outboxColumns = $pdo->query('SHOW COLUMNS FROM booking_notification_outbox')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['claim_token', 'claimed_at', 'attempts', 'available_at', 'status'] as $column) {
            if (!in_array($column, $outboxColumns, true)) {
                throw new RuntimeException('Booking outbox schema is missing lease/retry column: ' . $column);
            }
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
