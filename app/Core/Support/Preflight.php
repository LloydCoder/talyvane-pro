<?php
declare(strict_types=1);
namespace Talyvane\Core\Support;
use Throwable;
use Talyvane\Core\Database\DatabaseConfig;
final class Preflight {
 public static function inspect(string $storagePath): array {
  $storage=realpath($storagePath)?:$storagePath;$public=realpath(dirname(__DIR__,3).'/public');
  $private=$public===false||!str_starts_with($storage.DIRECTORY_SEPARATOR,rtrim($public,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
  $environment=(string)(getenv('APP_ENV')?:'production');
  $debug=filter_var(getenv('APP_DEBUG')?:'false',FILTER_VALIDATE_BOOLEAN);
  $url=(string)(getenv('APP_URL')?:'');
  $urlParts=parse_url($url);
  $appKey=(string)(getenv('APP_KEY')?:'');
  $databaseValid=true;
  try{DatabaseConfig::fromEnvironment();}catch(Throwable){$databaseValid=false;}
  $appEnvironmentValid=in_array($environment,['production','staging','local','testing'],true)&&($environment!=='production'||!$debug);
  $secureUrl=is_array($urlParts)&&isset($urlParts['scheme'],$urlParts['host'])&&($environment!=='production'||strtolower($urlParts['scheme'])==='https');
  return [
   'php_version'=>['ok'=>PHP_VERSION_ID>=80500,'detail'=>PHP_VERSION],
   'pdo'=>['ok'=>extension_loaded('pdo'),'detail'=>extension_loaded('pdo')?'loaded':'missing'],
   'pdo_mysql'=>['ok'=>extension_loaded('pdo_mysql'),'detail'=>extension_loaded('pdo_mysql')?'loaded':'missing'],
   'openssl'=>['ok'=>extension_loaded('openssl'),'detail'=>extension_loaded('openssl')?'loaded':'missing'],
   'fileinfo'=>['ok'=>extension_loaded('fileinfo'),'detail'=>extension_loaded('fileinfo')?'loaded':'missing'],
   'app_environment'=>['ok'=>$appEnvironmentValid,'detail'=>$appEnvironmentValid?'valid environment and debug mode':'invalid environment or debug enabled in production'],
   'app_key'=>['ok'=>strlen($appKey)>=32&&!str_starts_with($appKey,'replace-with-'),'detail'=>strlen($appKey)>=32?'configured':'missing or too short'],
   'app_url'=>['ok'=>$secureUrl,'detail'=>$secureUrl?'valid application URL':'missing or production URL is not HTTPS'],
   'database_config'=>['ok'=>$databaseValid,'detail'=>$databaseValid?'required connection settings present':'database settings missing or invalid'],
   'storage_private'=>['ok'=>$private,'detail'=>$private?'outside public directory':'storage must be outside public directory'],
   'storage_writable'=>['ok'=>is_dir($storagePath)?is_writable($storagePath):is_writable(dirname($storagePath)),'detail'=>'private storage write access']
  ];
 }
}
