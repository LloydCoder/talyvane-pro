<?php

declare(strict_types=1);

use Talyvane\\Core\\Database\\Migration;

return new class implements Migration {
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
        $pdo->exec('ALTER TABLE reference_currencies DROP CHECK chk_reference_currency_status');
        $pdo->exec('ALTER TABLE reference_currencies DROP COLUMN valid_until, DROP COLUMN valid_from, DROP COLUMN currency_status');
    }

    public function isTransactional(): bool
    {
        return false;
    }
};
