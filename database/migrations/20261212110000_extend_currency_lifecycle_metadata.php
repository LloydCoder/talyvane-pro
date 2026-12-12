<?php

declare(strict_types=1);

use Talyvane\Core\Database\ResumableMigration;

return new class implements ResumableMigration {
    public function up(PDO $pdo): void
    {
        $columns = [
            'currency_status' => "ALTER TABLE reference_currencies ADD COLUMN currency_status VARCHAR(16) NOT NULL DEFAULT 'CURRENT'",
            'valid_from' => 'ALTER TABLE reference_currencies ADD COLUMN valid_from DATE NULL',
            'valid_until' => 'ALTER TABLE reference_currencies ADD COLUMN valid_until DATE NULL',
        ];
        foreach ($columns as $column => $sql) {
            $check = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'reference_currencies\' AND COLUMN_NAME=:column'
            );
            $check->execute(['column' => $column]);
            if ((int) $check->fetchColumn() === 0) {
                $pdo->exec($sql);
            }
        }
        $constraint = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=\'reference_currencies\'
               AND CONSTRAINT_NAME=\'chk_reference_currency_status\''
        );
        $constraint->execute();
        if ((int) $constraint->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE reference_currencies
                ADD CONSTRAINT chk_reference_currency_status
                CHECK (currency_status IN ('CURRENT','HISTORIC','FUND'))");
        }
    }

    public function down(PDO $pdo): void
    {
        $constraint = $pdo->prepare(
            "SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='reference_currencies'
               AND CONSTRAINT_NAME='chk_reference_currency_status' LIMIT 1"
        );
        $constraint->execute();
        if ($constraint->fetchColumn() !== false) {
            $pdo->exec('ALTER TABLE reference_currencies DROP CHECK chk_reference_currency_status');
        }
        foreach (['valid_until', 'valid_from', 'currency_status'] as $column) {
            $check = $pdo->prepare(
                'SELECT 1 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'reference_currencies\' AND COLUMN_NAME=:column LIMIT 1'
            );
            $check->execute(['column' => $column]);
            if ($check->fetchColumn() !== false) {
                $pdo->exec('ALTER TABLE reference_currencies DROP COLUMN ' . $column);
            }
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
