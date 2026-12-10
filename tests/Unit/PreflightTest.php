<?php
declare(strict_types=1);
use Talyvane\Core\Support\Preflight;
return ['reports runtime and private storage checks'=>static function():void{$c=Preflight::inspect(dirname(__DIR__,2).'/storage');foreach(['php_version','pdo','pdo_mysql','openssl','fileinfo','storage_private','storage_writable'] as $k)if(!isset($c[$k]['ok'],$c[$k]['detail']))throw new RuntimeException('Missing check '.$k);}];
