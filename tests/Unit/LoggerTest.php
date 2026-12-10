<?php
declare(strict_types=1);
use Talyvane\Core\Logging\SafeLogger;
return [
 'redacts personal and secret context'=>static function():void{$d=sys_get_temp_dir().'/talyvane-log-'.bin2hex(random_bytes(4));(new SafeLogger($d))->log('info','test',['email'=>'person@example.test','user_id'=>'user-123','ip_address'=>'203.0.113.5','role'=>'admin','nested'=>['token'=>'secret']]);$s=file_get_contents($d.'/application.log');if(!is_string($s)||str_contains($s,'person@example.test')||str_contains($s,'user-123')||str_contains($s,'203.0.113.5')||str_contains($s,'secret')||!str_contains($s,'[REDACTED]'))throw new RuntimeException('Sensitive log values leaked.');unlink($d.'/application.log');rmdir($d);},
 'rejects free-form log messages'=>static function():void{$d=sys_get_temp_dir().'/talyvane-log-'.bin2hex(random_bytes(4));try{(new SafeLogger($d))->log('info','person@example.test');}catch(RuntimeException){if(is_dir($d))rmdir($d);return;}throw new RuntimeException('Free-form log message accepted.');}
];
