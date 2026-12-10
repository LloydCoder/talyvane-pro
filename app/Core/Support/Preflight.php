<?php
declare(strict_types=1);
namespace Talyvane\Core\Support;
final class Preflight {
 public static function inspect(string $storagePath): array {
  $storage=realpath($storagePath)?:$storagePath;$public=realpath(dirname(__DIR__,3).'/public');
  $private=$public===false||!str_starts_with($storage.DIRECTORY_SEPARATOR,rtrim($public,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
  return [
   'php_version'=>['ok'=>PHP_VERSION_ID>=80500,'detail'=>PHP_VERSION],
   'pdo'=>['ok'=>extension_loaded('pdo'),'detail'=>extension_loaded('pdo')?'loaded':'missing'],
   'pdo_mysql'=>['ok'=>extension_loaded('pdo_mysql'),'detail'=>extension_loaded('pdo_mysql')?'loaded':'missing'],
   'openssl'=>['ok'=>extension_loaded('openssl'),'detail'=>extension_loaded('openssl')?'loaded':'missing'],
   'fileinfo'=>['ok'=>extension_loaded('fileinfo'),'detail'=>extension_loaded('fileinfo')?'loaded':'missing'],
   'storage_private'=>['ok'=>$private,'detail'=>$private?'outside public directory':'storage must be outside public directory'],
   'storage_writable'=>['ok'=>is_dir($storagePath)?is_writable($storagePath):is_writable(dirname($storagePath)),'detail'=>'private storage write access']
  ];
 }
}
