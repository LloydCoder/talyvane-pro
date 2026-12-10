<?php
declare(strict_types=1);
use Talyvane\Core\Config\Environment;
return [
 'loads simple env values without relying on application env' => static function():void{
  $key='TALYVANE_TEST_ENV';putenv($key);unset($_ENV[$key]);
  $p=tempnam(sys_get_temp_dir(),'env');file_put_contents($p,"# comment\n".$key."='test-value'\n");
  Environment::load($p);$value=getenv($key);unlink($p);putenv($key);unset($_ENV[$key]);
  if($value!=='test-value')throw new RuntimeException('Environment load failed.');
 },
 'does not override process environment variables' => static function():void{
  $key='TALYVANE_EXISTING_ENV';putenv($key.'=process-value');
  $p=tempnam(sys_get_temp_dir(),'env');file_put_contents($p,$key."=file-value\n");
  Environment::load($p);$value=getenv($key);unlink($p);putenv($key);unset($_ENV[$key]);
  if($value!=='process-value')throw new RuntimeException('Process environment was overridden.');
 },
 'rejects malformed environment lines' => static function():void{
  $p=tempnam(sys_get_temp_dir(),'env');file_put_contents($p,"INVALID LINE\n");
  try{Environment::load($p);}catch(RuntimeException){unlink($p);return;}
  unlink($p);throw new RuntimeException('Malformed environment accepted.');
 }
];
