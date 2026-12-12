<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE reference_countries (
            country_code CHAR(2) NOT NULL PRIMARY KEY,
            alpha3_code CHAR(3) NOT NULL,
            numeric_code CHAR(3) NOT NULL,
            default_currency CHAR(3) NULL,
            default_language_tag VARCHAR(35) NULL,
            active_reference TINYINT(1) NOT NULL DEFAULT 1,
            dataset_version VARCHAR(80) NOT NULL,
            source_reference VARCHAR(500) NOT NULL,
            source_checksum CHAR(64) NOT NULL,
            licence_notice VARCHAR(500) NOT NULL,
            imported_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_countries_alpha3 (alpha3_code),
            UNIQUE KEY uq_reference_countries_numeric (numeric_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE reference_subdivisions (
            subdivision_code VARCHAR(12) NOT NULL PRIMARY KEY,
            country_code CHAR(2) NOT NULL,
            parent_code VARCHAR(12) NULL,
            subdivision_name VARCHAR(160) NOT NULL,
            subdivision_type VARCHAR(48) NULL,
            active_reference TINYINT(1) NOT NULL DEFAULT 1,
            dataset_version VARCHAR(80) NOT NULL,
            source_reference VARCHAR(500) NOT NULL,
            source_checksum CHAR(64) NOT NULL,
            licence_notice VARCHAR(500) NOT NULL,
            imported_at DATETIME NOT NULL,
            KEY idx_reference_subdivisions_country (country_code, active_reference),
            KEY idx_reference_subdivisions_parent (parent_code),
            CONSTRAINT fk_reference_subdivisions_country FOREIGN KEY (country_code)
                REFERENCES reference_countries(country_code) ON DELETE RESTRICT,
            CONSTRAINT fk_reference_subdivisions_parent FOREIGN KEY (parent_code)
                REFERENCES reference_subdivisions(subdivision_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE jurisdiction_service_policies (
            id CHAR(36) NOT NULL PRIMARY KEY,
            jurisdiction_code VARCHAR(12) NOT NULL,
            jurisdiction_level VARCHAR(16) NOT NULL,
            service_code VARCHAR(48) NOT NULL,
            policy_version INT UNSIGNED NOT NULL,
            status VARCHAR(24) NOT NULL,
            effective_from DATETIME NULL,
            effective_until DATETIME NULL,
            legal_evidence_reference VARCHAR(500) NULL,
            evidence_expires_at DATETIME NULL,
            created_by CHAR(36) NOT NULL,
            approved_by CHAR(36) NULL,
            approval_reason VARCHAR(500) NULL,
            created_at DATETIME NOT NULL,
            submitted_at DATETIME NULL,
            approved_at DATETIME NULL,
            suspended_at DATETIME NULL,
            superseded_at DATETIME NULL,
            UNIQUE KEY uq_jurisdiction_service_policy_version
                (jurisdiction_code, service_code, policy_version),
            KEY idx_jurisdiction_service_policy_lookup
                (jurisdiction_code, service_code, status, effective_from, effective_until),
            KEY idx_jurisdiction_service_policy_evidence
                (evidence_expires_at, status),
            CONSTRAINT fk_jurisdiction_policy_creator FOREIGN KEY (created_by)
                REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT fk_jurisdiction_policy_approver FOREIGN KEY (approved_by)
                REFERENCES users(id) ON DELETE RESTRICT,
            CONSTRAINT chk_jurisdiction_policy_level CHECK (jurisdiction_level IN ('COUNTRY','SUBDIVISION')),
            CONSTRAINT chk_jurisdiction_policy_status CHECK (status IN ('DRAFT','PENDING_REVIEW','APPROVED','SUSPENDED','EXPIRED','SUPERSEDED','REJECTED'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE jurisdiction_policy_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            policy_id CHAR(36) NOT NULL,
            event_sequence INT UNSIGNED NOT NULL,
            event_code VARCHAR(32) NOT NULL,
            actor_user_id CHAR(36) NOT NULL,
            reason VARCHAR(500) NOT NULL,
            policy_version INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_jurisdiction_policy_event_sequence (policy_id, event_sequence),
            KEY idx_jurisdiction_policy_events_actor (actor_user_id, created_at),
            CONSTRAINT fk_jurisdiction_policy_event_policy FOREIGN KEY (policy_id)
                REFERENCES jurisdiction_service_policies(id) ON DELETE RESTRICT,
            CONSTRAINT fk_jurisdiction_policy_event_actor FOREIGN KEY (actor_user_id)
                REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS jurisdiction_policy_events');
        $pdo->exec('DROP TABLE IF EXISTS jurisdiction_service_policies');
        $pdo->exec('DROP TABLE IF EXISTS reference_subdivisions');
        $pdo->exec('DROP TABLE IF EXISTS reference_countries');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
