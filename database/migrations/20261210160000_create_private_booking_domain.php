<?php

declare(strict_types=1);

use Talyvane\Core\Database\ResumableMigration;

return new class implements ResumableMigration {
    public function up(PDO $pdo): void
    {
        $statements = [
            "CREATE TABLE IF NOT EXISTS booking_requests (
                id CHAR(36) NOT NULL PRIMARY KEY,
                client_user_id CHAR(36) NOT NULL,
                companion_profile_id CHAR(36) NULL,
                assigned_concierge_user_id CHAR(36) NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'DRAFT',
                service_code VARCHAR(64) NOT NULL,
                jurisdiction_code CHAR(2) NOT NULL,
                requested_start_at DATETIME NULL,
                requested_end_at DATETIME NULL,
                timezone_name VARCHAR(64) NOT NULL,
                private_payload_ciphertext LONGTEXT NULL,
                private_payload_key_version VARCHAR(32) NULL,
                submitted_at DATETIME NULL,
                offer_expires_at DATETIME NULL,
                confirmed_at DATETIME NULL,
                cancelled_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_booking_client_status (client_user_id, status, updated_at),
                KEY idx_booking_concierge_queue (assigned_concierge_user_id, status, created_at),
                KEY idx_booking_profile_status (companion_profile_id, status),
                KEY idx_booking_expiry (status, offer_expires_at),
                CONSTRAINT fk_booking_client FOREIGN KEY (client_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_profile FOREIGN KEY (companion_profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_concierge FOREIGN KEY (assigned_concierge_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS booking_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                sequence_number INT UNSIGNED NOT NULL,
                from_state VARCHAR(24) NULL,
                to_state VARCHAR(24) NOT NULL,
                actor_user_id CHAR(36) NULL,
                actor_role VARCHAR(16) NOT NULL,
                reason_code VARCHAR(64) NULL,
                context_json JSON NOT NULL,
                occurred_at DATETIME NOT NULL,
                UNIQUE KEY uq_booking_event_sequence (booking_id, sequence_number),
                KEY idx_booking_event_timeline (booking_id, occurred_at),
                CONSTRAINT fk_booking_event_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_event_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS booking_idempotency (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                actor_user_id CHAR(36) NOT NULL,
                operation_key CHAR(64) NOT NULL,
                request_hash CHAR(64) NOT NULL,
                resource_id CHAR(36) NOT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_booking_idempotency_actor_key (actor_user_id, operation_key),
                KEY idx_booking_idempotency_resource (resource_id),
                CONSTRAINT fk_booking_idempotency_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_idempotency_resource FOREIGN KEY (resource_id) REFERENCES booking_requests(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS booking_availability_windows (
                id CHAR(36) NOT NULL PRIMARY KEY,
                companion_profile_id CHAR(36) NOT NULL,
                starts_at_utc DATETIME NOT NULL,
                ends_at_utc DATETIME NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'OPEN',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                KEY idx_booking_availability_lookup (companion_profile_id, status, starts_at_utc, ends_at_utc),
                CONSTRAINT fk_booking_availability_profile FOREIGN KEY (companion_profile_id) REFERENCES companion_profiles(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS booking_availability_holds (
                id CHAR(36) NOT NULL PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                availability_window_id CHAR(36) NOT NULL,
                starts_at_utc DATETIME NOT NULL,
                ends_at_utc DATETIME NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'HELD',
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_booking_hold_overlap (availability_window_id, status, starts_at_utc, ends_at_utc),
                KEY idx_booking_hold_expiry (status, expires_at),
                UNIQUE KEY uq_booking_active_hold (booking_id, availability_window_id),
                CONSTRAINT fk_booking_hold_request FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_hold_window FOREIGN KEY (availability_window_id) REFERENCES booking_availability_windows(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS booking_policy_acknowledgements (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                user_id CHAR(36) NOT NULL,
                policy_key VARCHAR(64) NOT NULL,
                policy_version VARCHAR(32) NOT NULL,
                acknowledged_at DATETIME NOT NULL,
                revoked_at DATETIME NULL,
                UNIQUE KEY uq_booking_policy_ack (booking_id, user_id, policy_key, policy_version),
                KEY idx_booking_policy_current (booking_id, user_id, revoked_at),
                CONSTRAINT fk_booking_policy_request FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_policy_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS booking_safeguarding_reviews (
                id CHAR(36) NOT NULL PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                reviewer_user_id CHAR(36) NOT NULL,
                outcome VARCHAR(24) NOT NULL,
                reason_code VARCHAR(64) NOT NULL,
                reviewed_at DATETIME NOT NULL,
                superseded_at DATETIME NULL,
                KEY idx_booking_safeguarding_current (booking_id, superseded_at, reviewed_at),
                CONSTRAINT fk_booking_safeguarding_request FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_safeguarding_reviewer FOREIGN KEY (reviewer_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS booking_notification_outbox (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                event_sequence INT UNSIGNED NOT NULL,
                recipient_user_id CHAR(36) NOT NULL,
                channel VARCHAR(16) NOT NULL,
                template_key VARCHAR(64) NOT NULL,
                payload_json JSON NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                available_at DATETIME NOT NULL,
                sent_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_booking_outbox_event_recipient (booking_id, event_sequence, recipient_user_id, channel),
                KEY idx_booking_outbox_delivery (status, available_at),
                CONSTRAINT fk_booking_outbox_request FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
                CONSTRAINT fk_booking_outbox_recipient FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
    }

    public function down(PDO $pdo): void
    {
        foreach ([
            'booking_notification_outbox',
            'booking_safeguarding_reviews',
            'booking_policy_acknowledgements',
            'booking_availability_holds',
            'booking_availability_windows',
            'booking_idempotency',
            'booking_events',
            'booking_requests',
        ] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
