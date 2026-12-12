<?php

declare(strict_types=1);

use Talyvane\Core\Database\ResumableMigration;

return new class implements ResumableMigration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS reference_dataset_imports (
            id CHAR(36) NOT NULL PRIMARY KEY,
            dataset_key VARCHAR(24) NOT NULL,
            dataset_mode VARCHAR(12) NOT NULL,
            schema_version VARCHAR(32) NOT NULL,
            source_url VARCHAR(500) NOT NULL,
            source_publisher VARCHAR(160) NOT NULL,
            upstream_release VARCHAR(80) NOT NULL,
            retrieved_at DATETIME NOT NULL,
            source_sha256 CHAR(64) NOT NULL,
            normalized_records_sha256 CHAR(64) NOT NULL,
            license_id VARCHAR(80) NOT NULL,
            license_url VARCHAR(500) NOT NULL,
            attribution_text VARCHAR(1000) NOT NULL,
            importer_version VARCHAR(80) NOT NULL,
            source_revision VARCHAR(80) NOT NULL,
            status VARCHAR(24) NOT NULL,
            records_read INT UNSIGNED NOT NULL,
            records_accepted INT UNSIGNED NOT NULL,
            records_rejected INT UNSIGNED NOT NULL DEFAULT 0,
            error_summary VARCHAR(1000) NULL,
            created_by CHAR(36) NOT NULL,
            reviewed_by CHAR(36) NULL,
            reviewed_at DATETIME NULL,
            promoted_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_import_release (dataset_key, upstream_release, source_sha256),
            KEY idx_reference_import_status (status, created_at),
            CONSTRAINT chk_reference_dataset_key CHECK (dataset_key IN ('COUNTRY','SUBDIVISION','CURRENCY','LOCALE','TIMEZONE','PHONE')),
            CONSTRAINT chk_reference_dataset_mode CHECK (dataset_mode IN ('SNAPSHOT','DELTA')),
            CONSTRAINT chk_reference_dataset_status CHECK (status IN ('STAGED','APPROVED','PROMOTED','REJECTED'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS reference_dataset_records (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            import_id CHAR(36) NOT NULL,
            record_key VARCHAR(80) NOT NULL,
            payload_json JSON NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_import_record (import_id, record_key),
            CONSTRAINT fk_reference_record_import FOREIGN KEY (import_id)
                REFERENCES reference_dataset_imports(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS reference_dataset_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            import_id CHAR(36) NOT NULL,
            event_sequence INT UNSIGNED NOT NULL,
            event_code VARCHAR(32) NOT NULL,
            actor_user_id CHAR(36) NOT NULL,
            reason VARCHAR(500) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_dataset_event_sequence (import_id, event_sequence),
            CONSTRAINT fk_reference_dataset_event_import FOREIGN KEY (import_id)
                REFERENCES reference_dataset_imports(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS reference_currencies (
            currency_code CHAR(3) NOT NULL PRIMARY KEY,
            numeric_code CHAR(3) NOT NULL,
            minor_unit TINYINT UNSIGNED NOT NULL,
            active_reference TINYINT(1) NOT NULL DEFAULT 1,
            dataset_version VARCHAR(80) NOT NULL,
            source_reference VARCHAR(500) NOT NULL,
            source_checksum CHAR(64) NOT NULL,
            licence_notice VARCHAR(1000) NOT NULL,
            imported_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_currency_numeric (numeric_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS reference_locales (
            locale_tag VARCHAR(35) NOT NULL PRIMARY KEY,
            language_tag VARCHAR(35) NOT NULL,
            territory_code CHAR(2) NULL,
            active_reference TINYINT(1) NOT NULL DEFAULT 1,
            dataset_version VARCHAR(80) NOT NULL,
            source_reference VARCHAR(500) NOT NULL,
            source_checksum CHAR(64) NOT NULL,
            licence_notice VARCHAR(1000) NOT NULL,
            imported_at DATETIME NOT NULL,
            CONSTRAINT fk_reference_locale_territory FOREIGN KEY (territory_code)
                REFERENCES reference_countries(country_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS reference_timezones (
            time_zone_id VARCHAR(64) NOT NULL PRIMARY KEY,
            tzdb_release VARCHAR(80) NOT NULL,
            active_reference TINYINT(1) NOT NULL DEFAULT 1,
            source_reference VARCHAR(500) NOT NULL,
            source_checksum CHAR(64) NOT NULL,
            licence_notice VARCHAR(1000) NOT NULL,
            imported_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS reference_phone_metadata (
            country_code CHAR(2) NOT NULL PRIMARY KEY,
            calling_code VARCHAR(3) NOT NULL,
            active_reference TINYINT(1) NOT NULL DEFAULT 1,
            dataset_version VARCHAR(80) NOT NULL,
            source_reference VARCHAR(500) NOT NULL,
            source_checksum CHAR(64) NOT NULL,
            licence_notice VARCHAR(1000) NOT NULL,
            imported_at DATETIME NOT NULL,
            CONSTRAINT fk_reference_phone_country FOREIGN KEY (country_code)
                REFERENCES reference_countries(country_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        foreach ([
            'reference_phone_metadata',
            'reference_timezones',
            'reference_locales',
            'reference_currencies',
            'reference_dataset_events',
            'reference_dataset_records',
            'reference_dataset_imports',
        ] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
