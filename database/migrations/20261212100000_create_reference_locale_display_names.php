<?php

declare(strict_types=1);

use Talyvane\\Core\\Database\\Migration;

return new class implements Migration {
    public function up(PDO $pdo): void
    {
        $pdo->exec("ALTER TABLE reference_dataset_imports
            DROP CHECK chk_reference_dataset_key,
            ADD CONSTRAINT chk_reference_dataset_key
            CHECK (dataset_key IN ('COUNTRY','SUBDIVISION','CURRENCY','LOCALE','LOCALE_LABEL','TIMEZONE','PHONE'))");

        $pdo->exec("CREATE TABLE reference_locale_display_names (
            display_locale_tag VARCHAR(35) NOT NULL,
            target_type VARCHAR(16) NOT NULL,
            target_code VARCHAR(35) NOT NULL,
            display_name VARCHAR(160) NOT NULL,
            active_reference TINYINT(1) NOT NULL DEFAULT 1,
            dataset_version VARCHAR(80) NOT NULL,
            source_reference VARCHAR(500) NOT NULL,
            source_checksum CHAR(64) NOT NULL,
            licence_notice VARCHAR(1000) NOT NULL,
            imported_at DATETIME NOT NULL,
            PRIMARY KEY (display_locale_tag,target_type,target_code),
            KEY idx_reference_locale_label_target (target_type,target_code,active_reference),
            CONSTRAINT fk_reference_locale_label_locale FOREIGN KEY (display_locale_tag)
                REFERENCES reference_locales(locale_tag) ON DELETE RESTRICT,
            CONSTRAINT chk_reference_locale_label_type CHECK (target_type IN ('LANGUAGE','TERRITORY','CURRENCY'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS reference_locale_display_names');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
