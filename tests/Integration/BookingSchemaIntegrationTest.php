<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;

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

        $consentColumns = $pdo->query('SHOW COLUMNS FROM booking_activity_consent_events')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['consent_id', 'booking_id', 'actor_user_id', 'activity_code', 'event_type', 'policy_version', 'occurred_at'] as $column) {
            if (!in_array($column, $consentColumns, true)) {
                throw new RuntimeException('Activity consent event schema is missing column: ' . $column);
            }
        }

        $triggerNames = $pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN ('trg_booking_events_no_update', 'trg_booking_events_no_delete', 'trg_booking_consent_no_update', 'trg_booking_consent_no_delete')")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['trg_booking_events_no_update', 'trg_booking_events_no_delete', 'trg_booking_consent_no_update', 'trg_booking_consent_no_delete'] as $trigger) {
            if (!in_array($trigger, $triggerNames, true)) {
                throw new RuntimeException('Append-only booking ledger trigger is missing: ' . $trigger);
            }
        }

        $outboxColumns = $pdo->query('SHOW COLUMNS FROM booking_notification_outbox')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['claim_token', 'claimed_at', 'attempts', 'available_at', 'status'] as $column) {
            if (!in_array($column, $outboxColumns, true)) {
                throw new RuntimeException('Booking outbox schema is missing lease/retry column: ' . $column);
            }
        }
    },
];
