<?php
declare(strict_types=1);
namespace Talyvane\Core\Config;
use RuntimeException;
final class Config {
 public static function string(string $key, ?string $default=null): string {
  $value=getenv($key); if($value===false) { if($default!==null)return $default; throw new RuntimeException('Missing required configuration: '.$key); } return (string)$value;
 }
 public static function bool(string $key,bool $default=false): bool {
  $value=getenv($key); if($value===false)return $default; $parsed=filter_var($value,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
  if($parsed===null)throw new RuntimeException('Invalid boolean configuration: '.$key); return $parsed;
 }
 public static function int(string $key,int $default,int $min,int $max): int {
  $value=getenv($key); if($value===false)return $default; $parsed=filter_var($value,FILTER_VALIDATE_INT);
  if($parsed===false||$parsed<$min||$parsed>$max)throw new RuntimeException('Invalid integer configuration: '.$key); return $parsed;
 }
}
