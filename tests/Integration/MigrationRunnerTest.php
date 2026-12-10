<?php

declare(strict_types=1);

use Talyvane\Core\Database\MigrationRunner;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'applies migrations once and rejects checksum changes' => static function (): void {
        $host = (string) getenv('DB_HOST');
        $port = (int) (getenv('DB_PORT') ?: 3306);
        $database = (string) getenv('DB_NAME');
        $username = (string) getenv('DB_USER');
        $password = (string) getenv('DB_PASSWORD');
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );
        $directory = sys_get_temp_dir() . '/talyvane-migrations-' . bin2hex(random_bytes(5));
        if (!mkdir($directory, 0700, true)) {
            throw new RuntimeException('Unable to create migration test directory.');
        }
        $name = '20261210000000_migration_probe';
        $file = $directory . '/' . $name . '.php';
        $source = <<<'MIGRATION'
<?php
declare(strict_types=1);
return new class implements \Talyvane\Core\Database\Migration {
    public function up(PDO $pdo): void { $pdo->exec('CREATE TABLE migration_probe (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB'); }
    public function down(PDO $pdo): void { $pdo->exec('DROP TABLE IF EXISTS migration_probe'); }
    public function isTransactional(): bool { return false; }
};
MIGRATION;
        file_put_contents($file, $source);
        $ledgerExisted = false;
        try {
            $ledgerExisted = (bool) $pdo->query("SHOW TABLES LIKE 'app_migrations'")->fetchColumn();
            $baseline = $ledgerExisted ? count($pdo->query('SELECT migration FROM app_migrations')->fetchAll()) : 0;
            $runner = new MigrationRunner($pdo, $directory);
            $applied = $runner->migrate();
            if ($applied !== [$name]) {
                throw new RuntimeException('Expected the migration to be applied once.');
            }
            if ($runner->migrate() !== []) {
                throw new RuntimeException('Expected a second migration run to be idempotent.');
            }
            $status = $runner->status();
            if (count($status) !== $baseline + 1
                || !in_array($name, array_column($status, 'name'), true)) {
                throw new RuntimeException('Expected exactly one new migration ledger entry without disturbing prior migrations.');
            }
            file_put_contents($file, $source . "\n// checksum mutation\n");
            try {
                $runner->migrate();
            } catch (RuntimeException $exception) {
                if (str_contains($exception->getMessage(), 'checksum changed')) {
                    return;
                }
                throw $exception;
            }
            throw new RuntimeException('Expected an applied migration checksum mutation to be rejected.');
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS migration_probe');
            if ($ledgerExisted) {
                $remove = $pdo->prepare('DELETE FROM app_migrations WHERE migration = :migration');
                $remove->execute(['migration' => $name]);
            } else {
                $pdo->exec('DROP TABLE IF EXISTS app_migrations');
            }
            @unlink($file);
            @rmdir($directory);
        }
    },
];
