<?php

declare(strict_types=1);

use Talyvane\Core\Database\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE reference_data_sources (
            id CHAR(36) NOT NULL PRIMARY KEY,
            dataset_key VARCHAR(48) NOT NULL,
            source_name VARCHAR(128) NOT NULL,
            source_url VARCHAR(512) NOT NULL,
            source_version VARCHAR(64) NOT NULL,
            license_identifier VARCHAR(128) NOT NULL,
            checksum_sha256 CHAR(64) NOT NULL,
            importer_version VARCHAR(32) NOT NULL,
            row_count INT UNSIGNED NOT NULL DEFAULT 0,
            metadata_json JSON NULL,
            imported_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_source_version (dataset_key, source_version, checksum_sha256),
            KEY idx_reference_sources_dataset (dataset_key, imported_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE reference_countries (
            country_code CHAR(2) NOT NULL PRIMARY KEY,
            alpha3_code CHAR(3) NOT NULL,
            numeric_code CHAR(3) NOT NULL,
            display_name VARCHAR(128) NOT NULL,
            calling_code SMALLINT UNSIGNED NULL,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            source_id CHAR(36) NOT NULL,
            imported_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_country_alpha3 (alpha3_code),
            UNIQUE KEY uq_reference_country_numeric (numeric_code),
            KEY idx_reference_countries_source (source_id),
            CONSTRAINT fk_reference_countries_source FOREIGN KEY (source_id) REFERENCES reference_data_sources(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE reference_subdivisions (
            subdivision_code VARCHAR(16) NOT NULL PRIMARY KEY,
            country_code CHAR(2) NOT NULL,
            parent_subdivision_code VARCHAR(16) NULL,
            display_name VARCHAR(128) NOT NULL,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            source_id CHAR(36) NOT NULL,
            imported_at DATETIME NOT NULL,
            KEY idx_reference_subdivisions_country (country_code, is_current),
            KEY idx_reference_subdivisions_parent (parent_subdivision_code),
            CONSTRAINT fk_reference_subdivisions_country FOREIGN KEY (country_code) REFERENCES reference_countries(country_code) ON DELETE RESTRICT,
            CONSTRAINT fk_reference_subdivisions_parent FOREIGN KEY (parent_subdivision_code) REFERENCES reference_subdivisions(subdivision_code) ON DELETE RESTRICT,
            CONSTRAINT fk_reference_subdivisions_source FOREIGN KEY (source_id) REFERENCES reference_data_sources(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE reference_currencies (
            currency_code CHAR(3) NOT NULL PRIMARY KEY,
            numeric_code CHAR(3) NOT NULL,
            display_name VARCHAR(128) NOT NULL,
            fraction_digits TINYINT NULL,
            rounding_increment INT UNSIGNED NOT NULL DEFAULT 0,
            cash_fraction_digits TINYINT NULL,
            cash_rounding_increment INT UNSIGNED NOT NULL DEFAULT 0,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            source_id CHAR(36) NOT NULL,
            imported_at DATETIME NOT NULL,
            UNIQUE KEY uq_reference_currency_numeric (numeric_code),
            KEY idx_reference_currencies_current (is_current),
            CONSTRAINT fk_reference_currencies_source FOREIGN KEY (source_id) REFERENCES reference_data_sources(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE reference_locales (
            locale_tag VARCHAR(64) NOT NULL PRIMARY KEY,
            language_code VARCHAR(8) NOT NULL,
            script_code VARCHAR(8) NULL,
            region_code VARCHAR(3) NULL,
            display_name VARCHAR(128) NOT NULL,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            source_id CHAR(36) NOT NULL,
            imported_at DATETIME NOT NULL,
            KEY idx_reference_locales_language (language_code, is_current),
            KEY idx_reference_locales_region (region_code),
            CONSTRAINT fk_reference_locales_source FOREIGN KEY (source_id) REFERENCES reference_data_sources(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE reference_time_zones (
            timezone_id VARCHAR(64) NOT NULL PRIMARY KEY,
            canonical_timezone_id VARCHAR(64) NOT NULL,
            display_name VARCHAR(128) NOT NULL,
            country_code CHAR(2) NULL,
            is_alias TINYINT(1) NOT NULL DEFAULT 0,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            tzdb_version VARCHAR(32) NOT NULL,
            source_id CHAR(36) NOT NULL,
            imported_at DATETIME NOT NULL,
            KEY idx_reference_timezones_country (country_code),
            CONSTRAINT fk_reference_timezones_country FOREIGN KEY (country_code) REFERENCES reference_countries(country_code) ON DELETE RESTRICT,
            CONSTRAINT fk_reference_timezones_source FOREIGN KEY (source_id) REFERENCES reference_data_sources(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE reference_phone_regions (
            region_code CHAR(2) NOT NULL PRIMARY KEY,
            calling_code SMALLINT UNSIGNED NOT NULL,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            source_id CHAR(36) NOT NULL,
            imported_at DATETIME NOT NULL,
            KEY idx_reference_phone_calling_code (calling_code),
            CONSTRAINT fk_reference_phone_regions_country FOREIGN KEY (region_code) REFERENCES reference_countries(country_code) ON DELETE RESTRICT,
            CONSTRAINT fk_reference_phone_regions_source FOREIGN KEY (source_id) REFERENCES reference_data_sources(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE jurisdictions (
            id CHAR(36) NOT NULL PRIMARY KEY,
            jurisdiction_code VARCHAR(32) NOT NULL,
            jurisdiction_type ENUM('COUNTRY','SUBDIVISION','LOCAL') NOT NULL,
            country_code CHAR(2) NOT NULL,
            parent_id CHAR(36) NULL,
            source_key VARCHAR(32) NOT NULL,
            source_code VARCHAR(32) NOT NULL,
            status ENUM('ACTIVE','DEPRECATED') NOT NULL DEFAULT 'ACTIVE',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uq_jurisdictions_code (jurisdiction_code),
            KEY idx_jurisdictions_country (country_code, status),
            KEY idx_jurisdictions_parent (parent_id),
            CONSTRAINT fk_jurisdictions_country FOREIGN KEY (country_code) REFERENCES reference_countries(country_code) ON DELETE RESTRICT,
            CONSTRAINT fk_jurisdictions_parent FOREIGN KEY (parent_id) REFERENCES jurisdictions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE market_service_catalog (
            service_code VARCHAR(48) NOT NULL PRIMARY KEY,
            display_name VARCHAR(128) NOT NULL,
            policy_schema_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $serviceInsert = $pdo->prepare(
            'INSERT INTO market_service_catalog (service_code, display_name, policy_schema_version, is_active, created_at)
             VALUES (:code, :name, 1, 1, :created)'
        );
        $serviceNames = [
            'COMPANIONSHIP' => 'Companionship services',
            'PROFILE_PUBLICATION' => 'Profile publication and discovery',
            'MEDIA_PUBLICATION' => 'Public media publication',
            'BOOKING' => 'Booking and reservation',
            'PAYMENTS' => 'Payment coordination',
            'MEMBERSHIPS' => 'Memberships',
            'ADVERTISING' => 'Advertising and promotion',
            'COMMUNICATIONS' => 'Commercial communications',
            'AGE_ASSURANCE' => 'Age assurance',
            'DATA_RETENTION' => 'Personal data retention',
            'SAFEGUARDING' => 'Safeguarding controls',
        ];
        $createdAt = gmdate('Y-m-d H:i:s');
        foreach ($serviceNames as $code => $name) {
            $serviceInsert->execute(['code' => $code, 'name' => $name, 'created' => $createdAt]);
        }

        $pdo->exec("CREATE TABLE market_service_policy_sequences (
            jurisdiction_id CHAR(36) NOT NULL,
            service_code VARCHAR(48) NOT NULL,
            last_version INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (jurisdiction_id, service_code),
            CONSTRAINT fk_market_policy_sequence_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES jurisdictions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_market_policy_sequence_service FOREIGN KEY (service_code) REFERENCES market_service_catalog(service_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE market_service_policy_versions (
            id CHAR(36) NOT NULL PRIMARY KEY,
            jurisdiction_id CHAR(36) NOT NULL,
            service_code VARCHAR(48) NOT NULL,
            version_number INT UNSIGNED NOT NULL,
            schema_version SMALLINT UNSIGNED NOT NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            policy_payload_json JSON NOT NULL,
            legal_evidence_reference VARCHAR(255) NULL,
            legal_reviewed_by CHAR(36) NULL,
            legal_reviewed_at DATETIME NULL,
            legal_evidence_expires_at DATETIME NULL,
            snapshot_hash CHAR(64) NOT NULL,
            snapshot_hmac CHAR(64) NOT NULL,
            effective_from DATETIME NOT NULL,
            effective_until DATETIME NULL,
            created_by CHAR(36) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_market_policy_version (jurisdiction_id, service_code, version_number),
            UNIQUE KEY uq_market_policy_version_scope (id, jurisdiction_id, service_code),
            KEY idx_market_policy_version_service (jurisdiction_id, service_code, created_at),
            CONSTRAINT fk_market_policy_version_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES jurisdictions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_market_policy_version_service FOREIGN KEY (service_code) REFERENCES market_service_catalog(service_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE market_service_policy_workflow (
            policy_version_id CHAR(36) NOT NULL PRIMARY KEY,
            state ENUM('DRAFT','REVIEW_PENDING','APPROVED','REJECTED','SUSPENDED','EXPIRED','SUPERSEDED') NOT NULL DEFAULT 'DRAFT',
            submitted_by CHAR(36) NULL,
            submitted_at DATETIME NULL,
            approved_by CHAR(36) NULL,
            approved_at DATETIME NULL,
            suspended_by CHAR(36) NULL,
            suspended_at DATETIME NULL,
            last_reason VARCHAR(512) NULL,
            updated_at DATETIME NOT NULL,
            KEY idx_market_policy_workflow_state (state, updated_at),
            CONSTRAINT fk_market_policy_workflow_version FOREIGN KEY (policy_version_id) REFERENCES market_service_policy_versions(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE market_service_policy_current (
            jurisdiction_id CHAR(36) NOT NULL,
            service_code VARCHAR(48) NOT NULL,
            policy_version_id CHAR(36) NOT NULL,
            state ENUM('APPROVED','SUSPENDED','EXPIRED') NOT NULL,
            changed_by CHAR(36) NOT NULL,
            changed_at DATETIME NOT NULL,
            reason VARCHAR(512) NULL,
            PRIMARY KEY (jurisdiction_id, service_code),
            KEY idx_market_policy_current_version (policy_version_id),
            CONSTRAINT fk_market_policy_current_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES jurisdictions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_market_policy_current_service FOREIGN KEY (service_code) REFERENCES market_service_catalog(service_code) ON DELETE RESTRICT,
            CONSTRAINT fk_market_policy_current_version_scope FOREIGN KEY (policy_version_id, jurisdiction_id, service_code) REFERENCES market_service_policy_versions(id, jurisdiction_id, service_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE market_service_policy_events (
            id CHAR(36) NOT NULL PRIMARY KEY,
            jurisdiction_id CHAR(36) NOT NULL,
            service_code VARCHAR(48) NOT NULL,
            policy_version_id CHAR(36) NOT NULL,
            event_code VARCHAR(48) NOT NULL,
            sequence_number INT UNSIGNED NOT NULL,
            from_state VARCHAR(24) NULL,
            to_state VARCHAR(24) NOT NULL,
            actor_user_id CHAR(36) NOT NULL,
            reason VARCHAR(512) NULL,
            metadata_json JSON NULL,
            previous_event_hash CHAR(64) NULL,
            event_hash CHAR(64) NOT NULL,
            event_hmac CHAR(64) NOT NULL,
            occurred_at DATETIME NOT NULL,
            UNIQUE KEY uq_market_policy_event_sequence (jurisdiction_id, service_code, sequence_number),
            UNIQUE KEY uq_market_policy_event_hash (event_hash),
            KEY idx_market_policy_events_scope (jurisdiction_id, service_code, sequence_number),
            KEY idx_market_policy_events_version (policy_version_id, occurred_at),
            CONSTRAINT fk_market_policy_events_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES jurisdictions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_market_policy_events_service FOREIGN KEY (service_code) REFERENCES market_service_catalog(service_code) ON DELETE RESTRICT,
            CONSTRAINT fk_market_policy_events_version_scope FOREIGN KEY (policy_version_id, jurisdiction_id, service_code) REFERENCES market_service_policy_versions(id, jurisdiction_id, service_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE market_service_policy_event_heads (
            jurisdiction_id CHAR(36) NOT NULL,
            service_code VARCHAR(48) NOT NULL,
            last_sequence INT UNSIGNED NOT NULL DEFAULT 0,
            last_event_hash CHAR(64) NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (jurisdiction_id, service_code),
            CONSTRAINT fk_market_policy_event_head_jurisdiction FOREIGN KEY (jurisdiction_id) REFERENCES jurisdictions(id) ON DELETE RESTRICT,
            CONSTRAINT fk_market_policy_event_head_service FOREIGN KEY (service_code) REFERENCES market_service_catalog(service_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $permissionRows = [
            ['market.reference.import', 'Import and review global reference datasets'],
            ['market.policy.manage', 'Create and submit jurisdiction service policy drafts'],
            ['market.policy.approve', 'Approve jurisdiction service policies'],
            ['market.policy.suspend', 'Suspend jurisdiction service policies'],
            ['market.policy.audit', 'Read jurisdiction policy history and audit events'],
            ['market.price.manage', 'Manage private jurisdiction price lists and tax rules'],
            ['market.quote.issue', 'Issue private customer quotes'],
        ];
        $permissionInsert = $pdo->prepare(
            'INSERT INTO permissions (permission_key, description, requires_mfa)
             VALUES (:key, :description, 1)
             ON DUPLICATE KEY UPDATE description = VALUES(description), requires_mfa = 1'
        );
        $permissionIds = [];
        foreach ($permissionRows as [$key, $description]) {
            $permissionInsert->execute([
                'key' => $key,
                'description' => $description,
            ]);
            $query = $pdo->prepare('SELECT id FROM permissions WHERE permission_key = :key LIMIT 1');
            $query->execute(['key' => $key]);
            $permissionIds[$key] = $query->fetchColumn();
        }

        $roleRows = [
            ['market_policy_manager', 'Market Policy Manager'],
            ['market_policy_approver', 'Market Policy Approver'],
            ['market_policy_auditor', 'Market Policy Auditor'],
            ['market_price_manager', 'Market Pricing Manager'],
        ];
        $roleInsert = $pdo->prepare(
            'INSERT INTO roles (role_slug, role_name, mfa_required, is_active)
             VALUES (:slug, :name, 1, 1)
             ON DUPLICATE KEY UPDATE role_name = VALUES(role_name), mfa_required = 1, is_active = 1'
        );
        $roleIds = [];
        foreach ($roleRows as [$slug, $name]) {
            $roleInsert->execute(['slug' => $slug, 'name' => $name]);
            $query = $pdo->prepare('SELECT id FROM roles WHERE role_slug = :slug LIMIT 1');
            $query->execute(['slug' => $slug]);
            $roleIds[$slug] = $query->fetchColumn();
        }

        $rolePermissions = [
            'market_policy_manager' => ['market.reference.import', 'market.policy.manage', 'market.policy.audit'],
            'market_policy_approver' => ['market.policy.approve', 'market.policy.suspend', 'market.policy.audit'],
            'market_policy_auditor' => ['market.policy.audit'],
            'market_price_manager' => ['market.price.manage', 'market.quote.issue', 'market.policy.audit'],
            'super_admin' => array_column($permissionRows, 0),
        ];
        $map = $pdo->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (:role, :permission)');
        foreach ($rolePermissions as $roleSlug => $keys) {
            $roleId = $roleIds[$roleSlug] ?? null;
            if ($roleId === null) {
                $query = $pdo->prepare('SELECT id FROM roles WHERE role_slug = :slug LIMIT 1');
                $query->execute(['slug' => $roleSlug]);
                $roleId = $query->fetchColumn();
            }
            if (!is_string($roleId) && !is_int($roleId)) {
                continue;
            }
            foreach ($keys as $key) {
                $permissionId = $permissionIds[$key] ?? null;
                if (!is_string($permissionId) && !is_int($permissionId)) {
                    continue;
                }
                $map->execute(['role' => $roleId, 'permission' => $permissionId]);
            }
        }
    }

    public function down(PDO $pdo): void
    {
        foreach ([
            'trg_market_policy_events_no_delete',
            'trg_market_policy_events_no_update',
            'trg_market_policy_versions_no_delete',
            'trg_market_policy_versions_no_update',
        ] as $trigger) {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        }

        foreach ([
            'market_service_policy_event_heads',
            'market_service_policy_events',
            'market_service_policy_current',
            'market_service_policy_sequences',
            'market_service_policy_workflow',
            'market_service_policy_versions',
            'market_service_catalog',
            'jurisdictions',
            'reference_phone_regions',
            'reference_time_zones',
            'reference_locales',
            'reference_currencies',
            'reference_subdivisions',
            'reference_countries',
            'reference_data_sources',
        ] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }

        $permissionKeys = [
            'market.reference.import',
            'market.policy.manage',
            'market.policy.approve',
            'market.policy.suspend',
            'market.policy.audit',
            'market.price.manage',
            'market.quote.issue',
        ];
        $placeholders = implode(',', array_fill(0, count($permissionKeys), '?'));
        $query = $pdo->prepare('SELECT id FROM permissions WHERE permission_key IN (' . $placeholders . ')');
        $query->execute($permissionKeys);
        $ids = $query->fetchAll(PDO::FETCH_COLUMN);
        if ($ids !== []) {
            $deleteMap = $pdo->prepare('DELETE FROM role_permissions WHERE permission_id = ?');
            foreach ($ids as $id) {
                $deleteMap->execute([$id]);
            }
        }
        $deleteRoles = $pdo->prepare(
            "DELETE FROM roles WHERE role_slug IN ('market_policy_manager','market_policy_approver','market_policy_auditor','market_price_manager')"
        );
        $deleteRoles->execute();
        $deletePermissions = $pdo->prepare('DELETE FROM permissions WHERE permission_key IN (' . $placeholders . ')');
        $deletePermissions->execute($permissionKeys);
    }

    public function isTransactional(): bool
    {
        return false;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
};
