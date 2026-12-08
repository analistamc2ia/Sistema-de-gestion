<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/includes/compras.php';

function cp_migration_tables(): array {
    return ['cp_config','cp_mensajes','cp_ofertas','cp_auditoria','cp_consultas','cp_control','cp_grupos','ga_runtime','ga_outbox'];
}
function cp_migration_fingerprint(PDO $db,string $table): array {
    if(!in_array($table,cp_migration_tables(),true))throw new LogicException('Tabla no válida.');
    $key=$table==='ga_runtime'?'clave':'id';$q=$db->query('SELECT * FROM `'.$table.'` ORDER BY `'.$key.'`');
    $hash=hash_init('sha256');$count=0;
    while($row=$q->fetch(PDO::FETCH_ASSOC)){
        ksort($row);
        foreach($row as $field=>&$value){
            if($value!==null)$value=$field==='precio'?sprintf('%.4F',(float)$value):(string)$value;
        }unset($value);
        hash_update($hash,json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");$count++;
    }
    return ['rows'=>$count,'sha256'=>hash_final($hash)];
}
function cp_migration_copy(PDO $source,PDO $target): array {
    if($source->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'||!cp_is_mysql($target))throw new LogicException('Motores no válidos.');
    if($source->query('PRAGMA integrity_check')->fetchColumn()!=='ok'||$source->query('PRAGMA foreign_key_check')->fetch())
        throw new RuntimeException('La base de origen no pasó la revisión de integridad.');
    $tables=cp_migration_tables();$present=$source->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    sort($present);$expected=$tables;sort($expected);
    if($present!==$expected)throw new RuntimeException('La base tiene tablas distintas; revisar antes de migrar.');
    cp_mysql_ready($target);$report=[];
    cp_begin($target);
    try{
        foreach($tables as $table){
            if((int)$target->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn()!==0)
                throw new RuntimeException('El destino ya contiene datos de compras; no se sobrescribirá.');
            $columns=array_column($source->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC),'name');
            $actual=array_column($target->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC),'Field');
            $a=$columns;$b=$actual;sort($a);sort($b);
            if($a!==$b)throw new RuntimeException('Las columnas no coinciden en '.$table.'.');
            foreach($columns as $col)if(!preg_match('/^[a-z_]+$/D',$col))throw new LogicException('Columna no válida.');
            $insert=$target->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',$columns).'`) VALUES('.implode(',',array_fill(0,count($columns),'?')).')');
            foreach($source->query('SELECT `'.implode('`,`',$columns).'` FROM `'.$table.'`') as $row)
                $insert->execute(array_map(fn($col)=>$row[$col],$columns));
            $before=cp_migration_fingerprint($source,$table);$after=cp_migration_fingerprint($target,$table);
            if($before!==$after)throw new RuntimeException('La verificación de datos falló en '.$table.'.');
            $report[$table]=$after;
        }
        cp_commit($target);
    }catch(Throwable $e){cp_rollback($target);throw $e;}
    // Retain AUTOINCREMENT high-water marks, including previously deleted IDs.
    foreach(['cp_ofertas','cp_auditoria'] as $table){
        $q=$source->prepare('SELECT seq FROM sqlite_sequence WHERE name=?');$q->execute([$table]);
        $next=max(1,(int)$q->fetchColumn()+1);$target->exec('ALTER TABLE `'.$table.'` AUTO_INCREMENT='.$next);
    }
    return $report;
}
function cp_migration_apply(): array {
    $c=sg_config();$root=$c['private_root'];$configFile=(getenv('SISTEMA_PRIVATE_DIR')?:dirname(__DIR__,3).'/sistema-private').'/config.json';
    if(($c['compras_driver']??'sqlite')!=='sqlite')throw new RuntimeException('Compras ya no está configurado para SQLite.');
    if(is_file($root.'/ops/backup.lock'))throw new RuntimeException('Hay un respaldo en curso.');
    $worker=fopen($root.'/green-api-worker.lock','c');$gate=fopen($root.'/compras-storage.lock','c');
    if(!$worker||!$gate)throw new RuntimeException('No se pudo proteger la migración.');
    try{
        if(!flock($worker,LOCK_EX|LOCK_NB)||!flock($gate,LOCK_EX|LOCK_NB))
            throw new RuntimeException('Detén el receptor y espera a que terminen las consultas de compras.');
        $configBytes=file_get_contents($configFile);$target=cp_mysql_connect();
        $existing=$target->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if(array_intersect(array_merge(cp_migration_tables(),['cp_storage']),$existing))
            throw new RuntimeException('Ya hay tablas de compras en el destino; no se sobrescribirán.');
        $backup=$root.'/ops/compras-mysql-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
        if(!mkdir($backup,0700,true))throw new RuntimeException('No se pudo crear el respaldo.');
        if(file_put_contents($backup.'/config-original.json',$configBytes)===false)throw new RuntimeException('No se pudo respaldar la configuración.');
        if(!is_file($root.'/compras.sqlite'))throw new RuntimeException('No existe la base SQLite de origen.');
        $src=new PDO('sqlite:'.$root.'/compras.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $src->exec('VACUUM INTO '.$src->quote($backup.'/compras.sqlite'));$src=null;
        $source=new PDO('sqlite:'.$backup.'/compras.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        cp_mysql_install($target);$rows=cp_migration_copy($source,$target);
        $report=['ok'=>true,'database'=>$c['mysql_database'],'tables'=>$rows,'backup'=>$backup,'created'=>gmdate('c')];
        if(file_put_contents($backup.'/verification.json',json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR))===false)throw new RuntimeException('No se pudo guardar la verificación.');
        if(file_get_contents($configFile)!==$configBytes)throw new RuntimeException('La configuración cambió durante la migración.');
        $next=json_decode($configBytes,true,32,JSON_THROW_ON_ERROR);$next['compras_driver']='mysql';
        $temp=$configFile.'.compras-'.bin2hex(random_bytes(4)).'.tmp';
        if(file_put_contents($temp,json_encode($next,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===false)
            throw new RuntimeException('No se pudo preparar la configuración.');
        if(PHP_OS_FAMILY!=='Windows'){
            $mode=fileperms($configFile)&0777;
            if(!chmod($temp,$mode)||!chown($temp,fileowner($configFile))||!chgrp($temp,filegroup($configFile))){
                unlink($temp);throw new RuntimeException('No se pudieron conservar los permisos de la configuración.');
            }
        }
        if(!rename($temp,$configFile)){unlink($temp);throw new RuntimeException('No se pudo activar MySQL.');}
        return $report;
    }finally{flock($gate,LOCK_UN);fclose($gate);flock($worker,LOCK_UN);fclose($worker);}
}
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    ini_set('display_errors','0');ini_set('log_errors','0');
    if(!in_array('--apply',$argv,true)){fwrite(STDOUT,"Migración de compras: detener receptor y ejecutar con --apply. Conserva SQLite y verifica todas las filas antes de activar MySQL.\n");exit(0);}
    try{echo json_encode(cp_migration_apply(),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;}
    catch(Throwable $e){fwrite(STDERR,'No se completó la migración: '.($e instanceof PDOException?'revisar conexión, esquema y permisos de MySQL.':$e->getMessage()).PHP_EOL);exit(1);}
}
