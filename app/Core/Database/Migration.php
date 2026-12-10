<?php
declare(strict_types=1);
namespace Talyvane\Core\Database;
use PDO;
interface Migration { public function up(PDO $pdo): void; public function down(PDO $pdo): void; /** True only for DML-only migrations; MySQL DDL implicitly commits. */ public function isTransactional(): bool; }
