<?php
declare(strict_types=1);
namespace Talyvane\Core\Database;
use PDO;
use Throwable;
final class DatabaseHealthCheck { public static function isAvailable(PDO $pdo): bool { try{return (int)$pdo->query('SELECT 1')->fetchColumn()===1;}catch(Throwable){return false;} } }
