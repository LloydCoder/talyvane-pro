<?php
declare(strict_types=1);
use Talyvane\Core\Config\Environment;
return [
 'loads simple env values' => static function():void{$p=tempnam(sys_get_temp_dir(),'env');file_put_contents($p,"# c\nAPP_ENV='test'\nAPP_DEBUG=false\n");Environment::load($p);unlink($p);if(getenv('APP_ENV')!=='test'||getenv('APP_DEBUG')!=='false')throw new RuntimeException('Environment load failed.');},
 'rejects malformed env lines' => static function():void{$p=tempnam(sys_get_temp_dir(),'env');file_put_contents($p,"INVALID LINE\n");try{Environment::load($p);}catch(RuntimeException){unlink($p);return;}unlink($p);throw new RuntimeException('Malformed environment accepted.');}
];
