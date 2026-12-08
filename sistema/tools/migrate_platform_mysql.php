<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/app.php';

function spm_tables(): array {return array_merge(array_values(sg_catalog_tables()),array_values(sg_wa_tables()),['ia_cuotas','sg_storage']);}
function spm_install(PDO $db): void {
    foreach(spm_tables() as $table){$q=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);if($q->fetchColumn())throw new RuntimeException('Ya existe una tabla destino; revisar antes de migrar.');}
    foreach(explode(';',(string)file_get_contents(dirname(__DIR__).'/despliegue/plataforma-mysql.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
}
function spm_rows(PDO $db,string $table,array $cols): array {
    $rows=$db->query('SELECT `'.implode('`,`',$cols).'` FROM `'.$table.'` ORDER BY `'.$cols[0].'`')->fetchAll(PDO::FETCH_ASSOC);
    // SQLite INTEGER and native MySQL INTEGER are compared by value; NULL stays NULL.
    foreach($rows as &$row)foreach($row as &$value)if($value!==null)$value=(string)$value;
    unset($row,$value);return $rows;
}
function spm_copy(PDO $source,PDO $target,array $map): array {
    $result=[];
    foreach($map as $from=>$to){
        $fields=$source->query('PRAGMA table_info(`'.$from.'`)')->fetchAll(PDO::FETCH_ASSOC);$cols=array_column($fields,'name');
        if(!$cols)throw new RuntimeException('Falta una tabla de origen.');
        foreach($cols as $col)if(!preg_match('/^[a-z_]+$/D',$col))throw new RuntimeException('Columna no válida.');
        $rows=spm_rows($source,$from,$cols);
        $q=$target->prepare('INSERT INTO `'.$to.'` (`'.implode('`,`',$cols).'`) VALUES('.implode(',',array_fill(0,count($cols),'?')).')');
        foreach($rows as $row)$q->execute(array_values($row));
        $actual=spm_rows($target,$to,$cols);
        if($rows!==$actual)throw new RuntimeException('La comprobación de registros no coincide: '.$to);
        $result[$to]=['rows'=>count($rows),'sha256'=>hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))];
    }return $result;
}
function spm_copy_all(PDO $catalog,PDO $legacy,PDO $target,array $quotas): array {
    $target->beginTransaction();
    try{
        $out=spm_copy($catalog,$target,sg_catalog_tables())+spm_copy($legacy,$target,sg_wa_tables());
        $q=$target->prepare('INSERT INTO ia_cuotas(modelo,datos) VALUES(?,?)');
        foreach($quotas as $id=>$entry)$q->execute([$id,json_encode($entry,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $saved=[];foreach($target->query('SELECT modelo,datos FROM ia_cuotas') as $row)$saved[$row['modelo']]=json_decode($row['datos'],true,32,JSON_THROW_ON_ERROR);
        ksort($saved);ksort($quotas);if($saved!==$quotas)throw new RuntimeException('Las lecturas de cuotas no coinciden.');
        $out['ia_cuotas']=['rows'=>count($saved),'sha256'=>hash('sha256',json_encode($saved,JSON_THROW_ON_ERROR))];
        $target->exec('INSERT INTO sg_storage(id,version) VALUES(1,1),(2,1)');
        $target->commit();return $out;
    }catch(Throwable $e){if($target->inTransaction())$target->rollBack();throw $e;}
}
function spm_sqlite_backup(string $from,string $to): PDO {
    if(!is_file($from)||is_file($to))throw new RuntimeException('Ruta de respaldo SQLite no válida.');
    $src=new PDO('sqlite:'.$from,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $src->exec('VACUUM INTO '.$src->quote($to));$src=null;
    $db=new PDO('sqlite:'.$to,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    if($db->query('PRAGMA integrity_check')->fetchColumn()!=='ok')throw new RuntimeException('El origen no pasó la comprobación SQLite.');
    $db->exec('PRAGMA query_only=ON');return $db;
}
function spm_apply(): array {
    $root=getenv('SISTEMA_PRIVATE_DIR')?:dirname(__DIR__,3).'/sistema-private';
    $gate=fopen($root.'/platform-storage.lock','c');
    if(!$gate||!flock($gate,LOCK_EX|LOCK_NB))throw new RuntimeException('Hay solicitudes activas; espera antes de migrar.');
    $configPath=$root.'/config.json';$c=json_decode((string)file_get_contents($configPath),true,32,JSON_THROW_ON_ERROR);
    if(($c['platform_driver']??'sqlite')!=='sqlite')throw new RuntimeException('La plataforma ya cambió de motor.');
    if(($c['compras_driver']??'sqlite')!=='mysql')throw new RuntimeException('Migra primero Compras a MySQL.');
    $wa=json_decode((string)file_get_contents($c['whatsapp_config']??dirname(__DIR__,3).'/whatsapp-agente-data/private.json'),true,32,JSON_THROW_ON_ERROR);
    $backup=$root.'/ops/plataforma-mysql-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
    if(!mkdir($backup,0700,true))throw new RuntimeException('No se pudo preparar el respaldo.');
    copy($configPath,$backup.'/config-before.json');chmod($backup.'/config-before.json',0600);
    $catalog=spm_sqlite_backup($root.'/catalogo.sqlite',$backup.'/catalogo.sqlite');
    $legacy=spm_sqlite_backup($wa['storage'].'/estado.sqlite',$backup.'/estado.sqlite');
    if((int)$catalog->query("SELECT COUNT(*) FROM jobs WHERE status NOT IN ('listo','error','revision_pendiente')")->fetchColumn()>0)throw new RuntimeException('Todavía hay documentos en procesamiento.');
    $quotaLock=fopen($root.'/cuotas-ia.lock','c');
    if(!$quotaLock||!flock($quotaLock,LOCK_EX|LOCK_NB))throw new RuntimeException('Hay lecturas de cuotas en curso.');
    $quotas=[];
    if(is_file($root.'/cuotas-ia.json')){
        copy($root.'/cuotas-ia.json',$backup.'/cuotas-ia.json');
        $data=json_decode((string)file_get_contents($root.'/cuotas-ia.json'),true,32,JSON_THROW_ON_ERROR);
        if(($data['version']??null)!==1||!is_array($data['modelos']??null))throw new RuntimeException('Registro de cuotas no válido.');
        $quotas=$data['modelos'];
    }
    $target=sg_platform_connect($c);
    // Reject existing targets before DDL. On failure only tables created by this run are removed.
    foreach(spm_tables() as $t){$q=$target->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$t]);if($q->fetchColumn())throw new RuntimeException('Existe una tabla destino; no se sobrescribirá.');}
    $switched=false;
    try{
        spm_install($target);$verified=spm_copy_all($catalog,$legacy,$target,$quotas);
        $c['platform_driver']='mysql';$stat=stat($configPath);$temp=tempnam($root,'.platform-config-');
        if($temp===false)throw new RuntimeException('No se pudo preparar la configuración.');
        try{
            if(file_put_contents($temp,json_encode($c,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))===false)throw new RuntimeException('No se pudo escribir la configuración.');
            chmod($temp,$stat['mode']&0777);
            if(PHP_OS_FAMILY!=='Windows'){
                if(fileowner($temp)!==$stat['uid']&&!chown($temp,$stat['uid']))throw new RuntimeException('No se pudo conservar el propietario.');
                if(filegroup($temp)!==$stat['gid']&&!chgrp($temp,$stat['gid']))throw new RuntimeException('No se pudo conservar el grupo.');
            }
            if(!rename($temp,$configPath))throw new RuntimeException('No se pudo activar MySQL.');$switched=true;
        }finally{if(is_file($temp))unlink($temp);}
        $report=['ok'=>true,'database'=>$c['mysql_database'],'backup'=>$backup,'tables'=>$verified];
        file_put_contents($backup.'/verification.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        return $report;
    }catch(Throwable $e){
        if(!$switched)foreach(array_reverse(spm_tables()) as $table)$target->exec('DROP TABLE IF EXISTS `'.$table.'`');
        throw $e;
    }finally{flock($quotaLock,LOCK_UN);fclose($quotaLock);flock($gate,LOCK_UN);fclose($gate);}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    if(($argv[1]??'')!=='--apply'){fwrite(STDERR,"Uso: php migrate_platform_mysql.php --apply\n");exit(2);}
    try{echo json_encode(spm_apply(),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";}
    catch(Throwable $e){fwrite(STDERR,"La migración no se completó: ".$e->getMessage()."\n");exit(1);}
}
