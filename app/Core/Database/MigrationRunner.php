<?php
declare(strict_types=1);
namespace Talyvane\Core\Database;
use PDO;
use RuntimeException;
use Throwable;
final class MigrationRunner {
 private const LEDGER='app_migrations'; private const LOCK_NAME='talyvane_schema_migrations';
 public function __construct(private readonly PDO $pdo,private readonly string $directory){}
 public function status(): array { $this->ensureLedger(); return $this->pdo->query('SELECT migration AS name, checksum, applied_at FROM '.self::LEDGER.' ORDER BY migration')->fetchAll(); }
 public function migrate(): array {
  $this->ensureLedger(); $lock=$this->pdo->prepare('SELECT GET_LOCK(:name, 10)'); $lock->execute(['name'=>self::LOCK_NAME]);
  if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Could not acquire the schema migration lock.');
  try{return $this->applyPending();}finally{$release=$this->pdo->prepare('SELECT RELEASE_LOCK(:name)');$release->execute(['name'=>self::LOCK_NAME]);}
 }
 private function applyPending(): array {
  $files=glob(rtrim($this->directory,'/').'/*.php')?:[]; sort($files,SORT_STRING); $done=[];
  $batch=(int)$this->pdo->query('SELECT COALESCE(MAX(batch),0)+1 FROM '.self::LEDGER)->fetchColumn();
  foreach($files as $file){
   $name=basename($file,'.php'); if(preg_match('/^\d{14}_[a-z0-9_]+$/D',$name)!==1)throw new RuntimeException('Invalid migration filename: '.$name);
   $checksum=hash_file('sha256',$file); if(!is_string($checksum))throw new RuntimeException('Unable to checksum migration: '.$name);
   $q=$this->pdo->prepare('SELECT checksum FROM '.self::LEDGER.' WHERE migration=:name');$q->execute(['name'=>$name]);$stored=$q->fetchColumn();
   if(is_string($stored)){
    if(hash_equals($stored,$checksum))continue;
    $migration=require $file;
    if(!$migration instanceof ResumableMigration)throw new RuntimeException('Applied migration checksum changed: '.$name);
    try{
     $migration->up($this->pdo);
     $update=$this->pdo->prepare('UPDATE '.self::LEDGER.' SET checksum=:checksum WHERE migration=:name');
     $update->execute(['checksum'=>$checksum,'name'=>$name]);
     $done[]=$name;
     continue;
    }catch(Throwable $e){throw new RuntimeException('Resumable migration repair failed: '.$name.'. Cause: '.$e->getMessage(),0,$e);}
   }
   $migration=require $file;if(!$migration instanceof Migration)throw new RuntimeException('Migration must return Migration: '.$name);
   $start=hrtime(true);$transactional=$migration->isTransactional();if($transactional)$this->pdo->beginTransaction();
   try{$migration->up($this->pdo);$insert=$this->pdo->prepare('INSERT INTO '.self::LEDGER.' (migration,checksum,batch,execution_ms) VALUES (:name,:checksum,:batch,:duration)');
    $insert->execute(['name'=>$name,'checksum'=>$checksum,'batch'=>$batch,'duration'=>(int)((hrtime(true)-$start)/1000000)]);
    if($transactional)$this->pdo->commit();$done[]=$name;
   }catch(Throwable $e){if($transactional&&$this->pdo->inTransaction())$this->pdo->rollBack();throw new RuntimeException('Migration failed: '.$name.'. Review database state before retrying. Cause: '.$e->getMessage(),0,$e);}
  }
  return $done;
 }
 private function ensureLedger(): void { $this->pdo->exec('CREATE TABLE IF NOT EXISTS '.self::LEDGER.' (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,migration VARCHAR(190) NOT NULL UNIQUE,checksum CHAR(64) NOT NULL,batch INT UNSIGNED NOT NULL,execution_ms INT UNSIGNED NOT NULL DEFAULT 0,applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'); }
}
