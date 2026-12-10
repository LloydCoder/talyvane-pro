<?php
declare(strict_types=1);
namespace Talyvane\Core\Config;
use RuntimeException;
final class Environment {
 public static function load(string $path): void {
  if (!is_file($path) || !is_readable($path)) return;
  $lines=file($path, FILE_IGNORE_NEW_LINES);
  if ($lines===false) throw new RuntimeException('Unable to read environment file.');
  foreach($lines as $i=>$line) {
   $line=trim($line); if($line==='' || str_starts_with($line,'#')) continue;
   if(!str_contains($line,'=')) throw new RuntimeException('Malformed environment entry on line '.($i+1).'.');
   [$key,$value]=explode('=',$line,2); $key=trim($key);
   if(preg_match('/^[A-Z][A-Z0-9_]*$/D',$key)!==1) throw new RuntimeException('Invalid environment key on line '.($i+1).'.');
   if(getenv($key)!==false) continue;
   $value=trim($value);
   if(strlen($value)>=2 && (($value[0]==='"'&&str_ends_with($value,'"'))||($value[0]==="'"&&str_ends_with($value,"'")))) $value=substr($value,1,-1);
   putenv($key.'='.$value); $_ENV[$key]=$value;
  }
 }
}
