<?php
declare(strict_types=1);
namespace Talyvane\Core\Database;
use InvalidArgumentException;
use Talyvane\Core\Config\Config;
final readonly class DatabaseConfig {
 public function __construct(public string $host,public int $port,public string $database,public string $username,public string $password,public int $connectTimeout=5) {
  foreach(['host'=>$host,'database'=>$database,'username'=>$username] as $field=>$value) if(trim($value)===''||preg_match('/[\r\n\0;]/',$value)===1) throw new InvalidArgumentException('Invalid database '.$field.'.');
  if($password==='')throw new InvalidArgumentException('Database password must not be empty.');
  if($port<1||$port>65535||$connectTimeout<1||$connectTimeout>30)throw new InvalidArgumentException('Invalid database connection limits.');
 }
 public static function fromEnvironment(): self { return new self(Config::string('DB_HOST'),Config::int('DB_PORT',3306,1,65535),Config::string('DB_NAME'),Config::string('DB_USER'),Config::string('DB_PASSWORD'),Config::int('DB_CONNECT_TIMEOUT',5,1,30)); }
 public function dsn(): string { return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$this->host,$this->port,$this->database); }
}
