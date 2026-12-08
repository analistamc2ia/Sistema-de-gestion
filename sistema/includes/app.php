<?php
declare(strict_types=1);
function sg_config(): array {
    static $config;
    if ($config!==null) return $config;
    $root=getenv('SISTEMA_PRIVATE_DIR') ?: dirname(__DIR__,3).'/sistema-private';
    $config=json_decode((string)file_get_contents($root.'/config.json'),true,32,JSON_THROW_ON_ERROR);
    return $config;
}
// Optional config keys keep the previous XAMPP locations as defaults.
function sg_whatsapp_config(): array {
    $path=sg_config()['whatsapp_config'] ?? dirname(__DIR__,3).'/whatsapp-agente-data/private.json';
    return json_decode((string)file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
}
function sg_db(): mysqli {
    $c=sg_config();$db=new mysqli($c['mysql_host'],$c['mysql_user'],$c['mysql_password'],$c['mysql_database'],(int)($c['mysql_port'] ?? ini_get('mysqli.default_port')));$db->set_charset('utf8mb4');return $db;
}
function sg_json(array $data,int $status=200): never {
    http_response_code($status);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
    echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}
function sg_account(array $session): ?array {
    if (!is_string($session['usuario'] ?? null) || trim($session['usuario'])==='' || !in_array($session['rol'] ?? '',['admin','gerente','usuario'],true)) return null;
    return ['id'=>'cuenta:'.hash('sha256',mb_strtolower(trim($session['usuario']))),'uid'=>(string)($session['sg_user_id']??''),'username'=>$session['usuario'],'name'=>(string)($session['nombre'] ?? $session['usuario']),'role'=>$session['rol']];
}
function sg_user(bool $json=true): array {
    if (PHP_SAPI==='cli' && isset($GLOBALS['SG_CLI_USER'])) return $GLOBALS['SG_CLI_USER'];
    require_once dirname(__DIR__).'/auth.php';
    $user=sg_account($_SESSION);
    if (!$user) { if ($json) sg_json(['ok'=>false,'error'=>'Tu sesión terminó. Inicia sesión de nuevo.'],401); header('Location: /sistema/');exit; }
    return $user;
}
function sg_csrf(): string {
    if (empty($_SESSION['sistema_csrf'])) $_SESSION['sistema_csrf']=bin2hex(random_bytes(32));
    return $_SESSION['sistema_csrf'];
}
function sg_require_csrf(): void {
    $actual=$_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '';
    if (!is_string($actual) || empty($_SESSION['sistema_csrf']) || !hash_equals($_SESSION['sistema_csrf'],$actual)) sg_json(['ok'=>false,'error'=>'Actualiza la página antes de continuar.'],403);
}
function sg_admin(array $user): void { if ($user['role']!=='admin') sg_json(['ok'=>false,'error'=>'Esta función requiere una cuenta administradora.'],403); }
function sg_is_service(): bool { $token=$_SERVER['HTTP_X_SISTEMA_TOKEN'] ?? '';return is_string($token) && $token!=='' && hash_equals(sg_config()['service_token'],$token); }
function sg_internal_or_user(): void { if (sg_is_service()) return; sg_user(); if (($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST') sg_require_csrf(); }
function sg_service(): void { if (!sg_is_service()) sg_json(['ok'=>false,'error'=>'Solicitud interna no autorizada.'],401); }
function sg_http(string $url,array $body,int $timeout=30,bool $multipart=false): array {
    $ch=curl_init($url);$headers=['X-Sistema-Token: '.sg_config()['service_token']];
    if (!$multipart) $headers[]='Content-Type: application/json';
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$multipart?$body:json_encode($body,JSON_UNESCAPED_UNICODE),CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$timeout]);
    $raw=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $data=is_string($raw)?json_decode($raw,true):null;
    if ($code<200 || $code>=300 || !is_array($data)) throw new RuntimeException('El servicio no confirmó la operación. Puedes reintentar desde Documentos.');return $data;
}
require_once __DIR__.'/platform_storage.php';
function sg_catalog_db(): PDO {
    static $db;if($db)return $db;
    $config=sg_platform_config();
    if(($config['platform_driver']??'sqlite')==='mysql') {
        $db=sg_platform_connect($config);sg_platform_ready($db);return $db;
    }
    if(($config['platform_driver']??'sqlite')!=='sqlite')throw new RuntimeException('Motor documental no válido.');
    $db=new PDO('sqlite:'.$config['private_root'].'/catalogo.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL; PRAGMA busy_timeout=10000;');return $db;
}
// Kept for integrations loaded before the catalog function was renamed.
function sg_sqlite(): PDO {return sg_catalog_db();}
function sg_one(string $sql,array $params=[]): ?array { $q=sg_catalog_db()->prepare(sg_catalog_sql($sql));$q->execute($params);$row=$q->fetch();$q->closeCursor();return $row?:null; }
function sg_all(string $sql,array $params=[]): array { $q=sg_catalog_db()->prepare(sg_catalog_sql($sql));$q->execute($params);$rows=$q->fetchAll();$q->closeCursor();return $rows; }
function sg_exec(string $sql,array $params=[]): void { $q=sg_catalog_db()->prepare(sg_catalog_sql($sql));$q->execute($params);$q->closeCursor(); }
function sg_id(): string { return bin2hex(random_bytes(16)); }
function sg_now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function sg_name(string $name): string {
    if ($name==='' || mb_strlen($name)>190 || preg_match('/[\\\\\/\x00-\x1f]/u',$name) || in_array($name,['.','..'],true)) throw new InvalidArgumentException('Nombre de archivo no válido.');return $name;
}
