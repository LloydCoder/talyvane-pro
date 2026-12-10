<?php
declare(strict_types=1);
use Talyvane\Core\Database\DatabaseConfig;
return [
 'builds utf8mb4 DSN without credentials' => static function():void{$c=new DatabaseConfig('127.0.0.1',3307,'app_db','app_user','secret');if($c->dsn()!=='mysql:host=127.0.0.1;port=3307;dbname=app_db;charset=utf8mb4'||str_contains($c->dsn(),'secret'))throw new RuntimeException('DSN invalid.');},
 'rejects unsafe host values' => static function():void{try{new DatabaseConfig('localhost;evil=1',3306,'db','user','pass');}catch(InvalidArgumentException){return;}throw new RuntimeException('Unsafe host accepted.');},
 'rejects an empty database password' => static function():void{try{new DatabaseConfig('localhost',3306,'db','user','');}catch(InvalidArgumentException){return;}throw new RuntimeException('Empty database password accepted.');}
];
