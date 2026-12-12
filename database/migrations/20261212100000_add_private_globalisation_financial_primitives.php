<?php

declare(strict_types=1);

use Talyvane\Core\Database\ResumableMigration;

return new class implements ResumableMigration {
    public function up(PDO $pdo): void
    {
        $this->addColumn($pdo, 'reference_currencies', 'display_name', 'VARCHAR(120) NULL');
        $this->addColumn($pdo, 'reference_currencies', 'currency_symbol', 'VARCHAR(16) NULL');
        $this->addColumn($pdo, 'reference_currencies', 'cash_rounding_increment_minor', 'SMALLINT UNSIGNED NOT NULL DEFAULT 1');
        $this->addColumn($pdo, 'reference_currencies', 'cash_rounding_mode', "VARCHAR(12) NOT NULL DEFAULT 'HALF_UP'");
        $this->addColumn($pdo, 'reference_currencies', 'valid_from', 'DATE NULL');
        $this->addColumn($pdo, 'reference_currencies', 'valid_until', 'DATE NULL');
        $this->addColumn($pdo, 'reference_currencies', 'withdrawn_at', 'DATETIME NULL');
        $this->addColumn($pdo, 'reference_locales', 'display_name', 'VARCHAR(160) NULL');
        $this->addColumn($pdo, 'reference_locales', 'native_display_name', 'VARCHAR(160) NULL');
        $this->addColumn($pdo, 'reference_locales', 'localized_names_json', 'JSON NULL');
        if (!$this->hasConstraint($pdo, 'reference_currencies', 'chk_reference_currency_cash_rounding')) {
            $pdo->exec("ALTER TABLE reference_currencies
                ADD CONSTRAINT chk_reference_currency_cash_rounding
                CHECK (cash_rounding_increment_minor > 0 AND cash_rounding_mode IN ('HALF_UP','HALF_EVEN','DOWN','UP'))");
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS private_price_lists (
            id CHAR(36) NOT NULL PRIMARY KEY, jurisdiction_code VARCHAR(8) NOT NULL,
            service_code VARCHAR(32) NOT NULL, currency_code CHAR(3) NOT NULL,
            version INT UNSIGNED NOT NULL, status VARCHAR(16) NOT NULL,
            effective_from DATETIME NOT NULL, effective_until DATETIME NULL,
            terms_version VARCHAR(64) NOT NULL, created_by CHAR(36) NOT NULL,
            approved_by CHAR(36) NULL, approved_at DATETIME NULL, created_at DATETIME NOT NULL,
            UNIQUE KEY uq_private_price_list_version (jurisdiction_code,service_code,currency_code,version),
            KEY idx_private_price_list_active (jurisdiction_code,service_code,currency_code,status,effective_from,effective_until),
            CONSTRAINT chk_private_price_list_status CHECK (status IN ('DRAFT','PENDING','ACTIVE','RETIRED')),
            CONSTRAINT chk_private_price_list_scope CHECK (jurisdiction_code REGEXP '^[A-Z]{2}(-[A-Z0-9]{1,3})?$'),
            CONSTRAINT chk_private_price_list_service CHECK (service_code IN ('COMPANIONSHIP','PROFILE_PUBLICATION','MEDIA_PUBLICATION','BOOKING','PAYMENTS','MEMBERSHIPS','ADVERTISING','COMMUNICATIONS','AGE_ASSURANCE','DATA_RETENTION')),
            CONSTRAINT fk_private_price_list_currency FOREIGN KEY (currency_code) REFERENCES reference_currencies(currency_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS private_price_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, price_list_id CHAR(36) NOT NULL,
            item_code VARCHAR(64) NOT NULL, unit_amount_minor BIGINT UNSIGNED NOT NULL,
            quantity_scale TINYINT UNSIGNED NOT NULL DEFAULT 0, tax_code VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL, UNIQUE KEY uq_private_price_item (price_list_id,item_code),
            CONSTRAINT chk_private_price_quantity_scale CHECK (quantity_scale <= 4),
            CONSTRAINT fk_private_price_item_list FOREIGN KEY (price_list_id) REFERENCES private_price_lists(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS private_tax_rules (
            id CHAR(36) NOT NULL PRIMARY KEY, jurisdiction_code VARCHAR(8) NOT NULL,
            tax_code VARCHAR(32) NOT NULL, rate_numerator BIGINT UNSIGNED NOT NULL,
            rate_denominator BIGINT UNSIGNED NOT NULL, price_includes_tax TINYINT(1) NOT NULL DEFAULT 0,
            rounding_mode VARCHAR(12) NOT NULL DEFAULT 'HALF_UP', evidence_reference VARCHAR(500) NOT NULL,
            effective_from DATETIME NOT NULL, effective_until DATETIME NULL, status VARCHAR(16) NOT NULL,
            created_by CHAR(36) NOT NULL, approved_by CHAR(36) NULL, approved_at DATETIME NULL,
            created_at DATETIME NOT NULL, KEY idx_private_tax_scope (jurisdiction_code,tax_code,status,effective_from,effective_until),
            CONSTRAINT chk_private_tax_denominator CHECK (rate_denominator > 0),
            CONSTRAINT chk_private_tax_rounding CHECK (rounding_mode IN ('HALF_UP','HALF_EVEN','DOWN','UP')),
            CONSTRAINT chk_private_tax_status CHECK (status IN ('DRAFT','PENDING','ACTIVE','RETIRED'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS private_fx_rate_snapshots (
            id CHAR(36) NOT NULL PRIMARY KEY, base_currency CHAR(3) NOT NULL,
            quote_currency CHAR(3) NOT NULL, rate_numerator DECIMAL(30,0) UNSIGNED NOT NULL,
            rate_denominator DECIMAL(30,0) UNSIGNED NOT NULL, source_name VARCHAR(120) NOT NULL,
            source_reference VARCHAR(500) NOT NULL, source_sha256 CHAR(64) NOT NULL,
            fetched_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
            created_by CHAR(36) NOT NULL, created_at DATETIME NOT NULL,
            KEY idx_private_fx_pair (base_currency,quote_currency,fetched_at),
            CONSTRAINT chk_private_fx_pair CHECK (base_currency <> quote_currency),
            CONSTRAINT chk_private_fx_denominator CHECK (rate_denominator > 0),
            CONSTRAINT fk_private_fx_base_currency FOREIGN KEY (base_currency) REFERENCES reference_currencies(currency_code) ON DELETE RESTRICT,
            CONSTRAINT fk_private_fx_quote_currency FOREIGN KEY (quote_currency) REFERENCES reference_currencies(currency_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS private_quote_snapshots (
            id CHAR(36) NOT NULL PRIMARY KEY, booking_id CHAR(36) NOT NULL,
            price_list_id CHAR(36) NOT NULL, tax_rule_id CHAR(36) NULL,
            fx_snapshot_id CHAR(36) NULL, currency_code CHAR(3) NOT NULL,
            subtotal_minor BIGINT UNSIGNED NOT NULL, tax_minor BIGINT UNSIGNED NOT NULL,
            total_minor BIGINT UNSIGNED NOT NULL, rounding_mode VARCHAR(12) NOT NULL,
            terms_version VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL,
            snapshot_json JSON NOT NULL, snapshot_sha256 CHAR(64) NOT NULL,
            created_by CHAR(36) NOT NULL, created_at DATETIME NOT NULL,
            KEY idx_private_quote_booking (booking_id,created_at),
            CONSTRAINT chk_private_quote_rounding CHECK (rounding_mode IN ('HALF_UP','HALF_EVEN','DOWN','UP')),
            CONSTRAINT fk_private_quote_booking FOREIGN KEY (booking_id) REFERENCES booking_requests(id) ON DELETE RESTRICT,
            CONSTRAINT fk_private_quote_list FOREIGN KEY (price_list_id) REFERENCES private_price_lists(id) ON DELETE RESTRICT,
            CONSTRAINT fk_private_quote_tax FOREIGN KEY (tax_rule_id) REFERENCES private_tax_rules(id) ON DELETE RESTRICT,
            CONSTRAINT fk_private_quote_fx FOREIGN KEY (fx_snapshot_id) REFERENCES private_fx_rate_snapshots(id) ON DELETE RESTRICT,
            CONSTRAINT fk_private_quote_currency FOREIGN KEY (currency_code) REFERENCES reference_currencies(currency_code) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        foreach (['private_quote_snapshots','private_fx_rate_snapshots','private_tax_rules','private_price_items','private_price_lists'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
        if ($this->hasConstraint($pdo, 'reference_currencies', 'chk_reference_currency_cash_rounding')) {
            $pdo->exec('ALTER TABLE reference_currencies DROP CHECK chk_reference_currency_cash_rounding');
        }
        foreach ([
            'reference_locales' => ['localized_names_json','native_display_name','display_name'],
            'reference_currencies' => ['withdrawn_at','cash_rounding_mode','cash_rounding_increment_minor','currency_symbol','display_name'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if ($this->hasColumn($pdo, $table, $column)) {
                    $pdo->exec('ALTER TABLE ' . $table . ' DROP COLUMN ' . $column);
                }
            }
        }
    }

    public function isTransactional(): bool { return false; }

    private function addColumn(PDO $pdo, string $table, string $column, string $definition): void
    {
        if (!$this->hasColumn($pdo, $table, $column)) {
            $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
        }
    }

    private function hasConstraint(PDO $pdo, string $table, string $constraint): bool
    {
        $query = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=:table
               AND CONSTRAINT_NAME=:constraint LIMIT 1'
        );
        $query->execute(['table' => $table, 'constraint' => $constraint]);
        return $query->fetchColumn() !== false;
    }

    private function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        $query = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=:table AND column_name=:column LIMIT 1');
        $query->execute(['table' => $table, 'column' => $column]);
        return $query->fetchColumn() !== false;
    }
};
