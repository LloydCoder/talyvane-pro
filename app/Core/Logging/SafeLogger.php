<?php
declare(strict_types=1);
namespace Talyvane\Core\Logging;
use RuntimeException;
final class SafeLogger {
 private const SENSITIVE='/password|secret|token|authorization|cookie|session|email|phone|address|identity|document|body|query|credential|private.?key|ip|user|name|location|birth|dob|contact|identifier|reference/i';
 public function __construct(private readonly string $directory){}
 public function log(string $level,string $message,array $context=[]): void {
  if(preg_match('/^(debug|info|notice|warning|error|critical)$/D',$level)!==1)throw new RuntimeException('Invalid log level.');
  if(preg_match('/^[a-z0-9_.-]{1,80}$/D',$message)!==1)throw new RuntimeException('Log message must be a non-sensitive event code.');
  if(!is_dir($this->directory)&&!mkdir($this->directory,0700,true)&&!is_dir($this->directory))throw new RuntimeException('Unable to create private log directory.');
  $record=['timestamp'=>gmdate('c'),'level'=>$level,'message'=>$message,'context'=>$this->redact($context)];
  $line=json_encode($record,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
  if(!is_string($line)||file_put_contents($this->directory.'/application.log',$line.PHP_EOL,FILE_APPEND|LOCK_EX)===false)throw new RuntimeException('Unable to write application log.');
  @chmod($this->directory.'/application.log',0600);
 }
 private function redact(array $context): array {
  $safe=[];foreach($context as $key=>$value){$key=(string)$key;
   if(preg_match(self::SENSITIVE,$key)===1)$safe[$key]='[REDACTED]';
   elseif(is_array($value))$safe[$key]=$this->redact($value);
   elseif(is_scalar($value)||$value===null)$safe[$key]=is_string($value)?substr($value,0,500):$value;
   else $safe[$key]='[UNSUPPORTED]';
  }return $safe;
 }
}
