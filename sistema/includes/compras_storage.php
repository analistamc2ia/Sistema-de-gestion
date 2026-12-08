<?php
declare(strict_types=1);
require_once __DIR__.'/app.php';

function cp_is_mysql(PDO $db): bool {return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';}
function cp_storage_config(): array {
    $root=getenv('SISTEMA_PRIVATE_DIR')?:dirname(__DIR__,3).'/sistema-private';
    return json_decode((string)file_get_contents($root.'/config.json'),true,32,JSON_THROW_ON_ERROR);
}

// Held until the request/worker exits. Migration takes the exclusive side
// before copying and changing the driver, so an old request cannot write later.
function cp_storage_access(): void {
    static $lock=null;if(is_resource($lock))return;
    $lock=fopen(sg_config()['private_root'].'/compras-storage.lock','c');
    if(!$lock||!flock($lock,LOCK_SH|LOCK_NB))throw new RuntimeException('Compras está en mantenimiento. Inténtalo nuevamente.');
}
function cp_mysql_connect(?array $config=null): PDO {
    $c=$config??sg_config();$name=(string)$c['mysql_database'];$host=(string)$c['mysql_host'];
    if(!preg_match('/^[A-Za-z0-9_]+$/D',$name)||strpbrk($host,";\r\n")!==false)throw new RuntimeException('Configuración MySQL no válida.');
    $db=new PDO('mysql:host='.$host.';port='.(int)($c['mysql_port']??3306).';dbname='.$name.';charset=utf8mb4',
        $c['mysql_user'],$c['mysql_password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>false,PDO::ATTR_TIMEOUT=>10,
        (defined('Pdo\\Mysql::ATTR_MULTI_STATEMENTS')?constant('Pdo\\Mysql::ATTR_MULTI_STATEMENTS'):PDO::MYSQL_ATTR_MULTI_STATEMENTS)=>false]);
    $db->exec('SET SESSION innodb_lock_wait_timeout=10');
    return $db;
}
function cp_mysql_ready(PDO $db): void {
    if((int)$db->query('SELECT version FROM cp_storage WHERE id=1')->fetchColumn()!==1)
        throw new RuntimeException('La base de compras necesita migrarse antes de activarla.');
}
function cp_mysql_install(PDO $db): void {
    if(!cp_is_mysql($db)||$db->inTransaction())throw new LogicException('El esquema se instala fuera de una transacción de datos.');
    $sql=file_get_contents(dirname(__DIR__).'/despliegue/compras-mysql.sql');
    foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);
    cp_mysql_ready($db);
}
function cp_begin(PDO $db): void {
    if(!cp_is_mysql($db)){$db->exec('BEGIN IMMEDIATE');return;}
    $db->beginTransaction();
    try {
        // Serialize the short purchase writes, retaining SQLite's deduplication,
        // audit consistency and rate-limit behavior under concurrent requests.
        if($db->query('SELECT id FROM cp_storage WHERE id=1 FOR UPDATE')->fetchColumn()===false)
            throw new RuntimeException('No está disponible el control de compras.');
    }catch(Throwable $e){$db->rollBack();throw $e;}
}
function cp_commit(PDO $db): void {if(cp_is_mysql($db))$db->commit();else $db->exec('COMMIT');}
function cp_rollback(PDO $db): void {if(cp_is_mysql($db)){if($db->inTransaction())$db->rollBack();}else $db->exec('ROLLBACK');}

function cp_upsert(PDO $db,string $table,array $values,array $keys,array $updates): void {
    // Identifiers only come from code; values always use parameters.
    foreach(array_merge([$table],array_keys($values),$keys,$updates) as $id)
        if(!preg_match('/^[a-z_]+$/D',$id))throw new LogicException('Identificador SQL no válido.');
    $sql='INSERT INTO `'.$table.'` (`'.implode('`,`',array_keys($values)).'`) VALUES ('.implode(',',array_fill(0,count($values),'?')).')';
    if(cp_is_mysql($db)){
        $assign=$updates?array_map(fn($col)=>'`'.$col.'`=VALUES(`'.$col.'`)',$updates):['`'.$keys[0].'`=`'.$keys[0].'`'];
        $sql.=' ON DUPLICATE KEY UPDATE '.implode(',',$assign);
    }else{
        $sql.=' ON CONFLICT('.implode(',',$keys).') DO '.($updates?'UPDATE SET '.implode(',',array_map(fn($col)=>$col.'=excluded.'.$col,$updates)):'NOTHING');
    }
    cp_q($db,$sql,array_values($values));
}
