<?php
declare(strict_types=1);
use Talyvane\Core\Support\Preflight;
$restore = static function(string $key, string|false $value): void { if($value===false){putenv($key);unset($_ENV[$key]);}else{putenv($key.'='.$value);$_ENV[$key]=$value;} };
return [
 'reports runtime, configuration and private storage checks'=>static function():void{$c=Preflight::inspect(dirname(__DIR__,2).'/storage');foreach(['php_version','pdo','pdo_mysql','openssl','fileinfo','app_environment','app_key','app_url','database_config','storage_private','storage_writable'] as $k)if(!isset($c[$k]['ok'],$c[$k]['detail']))throw new RuntimeException('Missing check '.$k);},
 'rejects invalid APP_DEBUG values'=>static function()use($restore):void{$old=getenv('APP_DEBUG');putenv('APP_DEBUG=not-a-boolean');$c=Preflight::inspect(dirname(__DIR__,2).'/storage');$restore('APP_DEBUG',$old);if($c['app_environment']['ok'])throw new RuntimeException('Invalid APP_DEBUG value accepted.');},
 'rejects non-web application URL schemes'=>static function()use($restore):void{$old=getenv('APP_URL');putenv('APP_URL=javascript://example.test');$c=Preflight::inspect(dirname(__DIR__,2).'/storage');$restore('APP_URL',$old);if($c['app_url']['ok'])throw new RuntimeException('Unsafe application URL scheme accepted.');}
];
