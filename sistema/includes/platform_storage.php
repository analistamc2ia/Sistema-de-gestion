<?php
declare(strict_types=1);

function sg_platform_config(): array {
    static $config=null,$gate=null;
    if($config!==null)return $config;
    $root=getenv('SISTEMA_PRIVATE_DIR')?:dirname(__DIR__,3).'/sistema-private';
    $gate=fopen($root.'/platform-storage.lock','c');
    if(!$gate||!flock($gate,LOCK_SH|LOCK_NB))throw new RuntimeException('El sistema está actualizando su base de datos. Inténtalo en unos momentos.');
    // Read AFTER acquiring the lock: sg_config may have cached the old driver.
    $config=json_decode((string)file_get_contents($root.'/config.json'),true,32,JSON_THROW_ON_ERROR);
    return $config;
}
function sg_platform_is_mysql(PDO $db): bool {return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';}
function sg_platform_connect(array $c): PDO {
    $name=(string)$c['mysql_database'];$host=(string)$c['mysql_host'];
    if(!preg_match('/^[A-Za-z0-9_]+$/D',$name)||strpbrk($host,";\r\n")!==false)throw new RuntimeException('Configuración MySQL no válida.');
    $db=new PDO('mysql:host='.$host.';port='.(int)($c['mysql_port']??3306).';dbname='.$name.';charset=utf8mb4',$c['mysql_user'],$c['mysql_password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::ATTR_STRINGIFY_FETCHES=>false,PDO::ATTR_TIMEOUT=>10,
        (defined('Pdo\\Mysql::ATTR_MULTI_STATEMENTS')?constant('Pdo\\Mysql::ATTR_MULTI_STATEMENTS'):PDO::MYSQL_ATTR_MULTI_STATEMENTS)=>false]);
    $db->exec('SET SESSION innodb_lock_wait_timeout=10');
    $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");return $db;
}
function sg_platform_ready(PDO $db): void {
    if((int)$db->query('SELECT version FROM sg_storage WHERE id=1')->fetchColumn()!==1)throw new RuntimeException('La migración de la plataforma no está completa.');
}
function sg_platform_uses_mysql(string $root): bool {
    // Standalone quota fixtures without an application config retain the JSON adapter.
    if(!is_file($root.'/config.json'))return false;
    $c=sg_platform_config();
    if(realpath($root)!==realpath($c['private_root']))throw new RuntimeException('Carpeta de datos no válida.');
    if(!in_array($c['platform_driver']??'sqlite',['sqlite','mysql'],true))throw new RuntimeException('Motor de datos no válido.');
    return ($c['platform_driver']??'sqlite')==='mysql';
}
function sg_catalog_tables(): array {return ['documents'=>'doc_documentos','versions'=>'doc_versiones','jobs'=>'doc_trabajos','audit'=>'doc_auditoria'];}
function sg_wa_tables(): array {return ['eventos'=>'wa_eventos','sesiones'=>'wa_sesiones','salidas'=>'wa_salidas','conversaciones_bot'=>'wa_conversaciones','identidades_bot'=>'wa_identidades','cuotas_ia'=>'wa_cuotas'];}
function sg_platform_table_sql(string $sql,array $map): string {
    // Only internal table identifiers following SQL keywords; never bound values.
    return preg_replace_callback('/\b(FROM|JOIN|INTO|UPDATE)\s+([a-z_]+)\b/i',fn($m)=>$m[1].' '.($map[$m[2]]??$m[2]),$sql);
}
function sg_catalog_sql(string $sql): string {return sg_platform_is_mysql(sg_catalog_db())?sg_platform_table_sql($sql,sg_catalog_tables()):$sql;}
function sg_catalog_name_column(string $column): string {
    if(!preg_match('/^(?:[a-z]+\.)?name$/D',$column))throw new LogicException('Columna no válida.');
    return sg_platform_is_mysql(sg_catalog_db())?$column.'_nocase':$column.' COLLATE NOCASE';
}
function sg_wa_prepare(PDO $db,string $sql): PDOStatement {
    if(sg_platform_is_mysql($db)) {
        $sql=sg_platform_table_sql($sql,sg_wa_tables());
        $sql=preg_replace('/ ON CONFLICT\([a-z_,]+\) DO UPDATE SET /',' ON DUPLICATE KEY UPDATE ',$sql);
        $sql=preg_replace('/excluded\.([a-z_]+)/','VALUES($1)',$sql);
        $sql=str_replace('MAX(hasta,VALUES(hasta))','GREATEST(hasta,VALUES(hasta))',$sql);
    }
    return $db->prepare($sql);
}
function sg_platform_begin(PDO $db): void {
    if(!sg_platform_is_mysql($db)){$db->exec('BEGIN IMMEDIATE');return;}
    $db->beginTransaction();
    try {if($db->query('SELECT id FROM sg_storage WHERE id=2 FOR UPDATE')->fetchColumn()===false)throw new RuntimeException('Control del agente no disponible.');}
    catch(Throwable $e){$db->rollBack();throw $e;}
}
function sg_platform_commit(PDO $db): void {if(sg_platform_is_mysql($db))$db->commit();else $db->exec('COMMIT');}
function sg_platform_rollback(PDO $db): void {if(sg_platform_is_mysql($db)){if($db->inTransaction())$db->rollBack();}else $db->exec('ROLLBACK');}
