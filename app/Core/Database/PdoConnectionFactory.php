<?php
declare(strict_types=1);
namespace Talyvane\Core\Database;
use PDO;
use PDOException;
final class PdoConnectionFactory {
 public static function connect(DatabaseConfig $config): PDO {
  if(!extension_loaded('pdo_mysql'))throw new DatabaseConnectionException();
  $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_PERSISTENT=>false,PDO::ATTR_TIMEOUT=>$config->connectTimeout];
  if(defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS'))$options[constant('PDO::MYSQL_ATTR_MULTI_STATEMENTS')]=false;
  try{return new PDO($config->dsn(),$config->username,$config->password,$options);}catch(PDOException){throw new DatabaseConnectionException();}
 }
}
