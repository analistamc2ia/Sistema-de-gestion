<?php
declare(strict_types=1);
require_once __DIR__.'/accounts.php';

function sg_session_forget(): void {$_SESSION=[];if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);}
function sg_session_bind(array $record): void {
 $_SESSION['usuario']=$record['username'];$_SESSION['nombre']=$record['nombre'];$_SESSION['rol']=$record['rol'];$_SESSION['sg_user_id']=$record['id'];$_SESSION['sg_auth_version']=(int)$record['auth_version'];$_SESSION['sg_last_activity']=time();sg_csrf();
}
function sg_auth_bootstrap(): void {
 if(session_status()!==PHP_SESSION_ACTIVE){
  ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','28800');
  session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Lax']);session_start();
 }
 if(empty($_SESSION['usuario']))return;
 $record=sg_account_record(sg_auth_username($_SESSION['usuario']));
 if(!$record||!$record['activo']||!array_key_exists($record['rol'],sg_roles())){sg_session_forget();return;}
 if(!isset($_SESSION['sg_user_id'],$_SESSION['sg_auth_version'])){
  $migration=sg_config()['private_root'].'/auth-migration.json';$data=is_file($migration)?json_decode(file_get_contents($migration),true):[];
  if((int)$record['auth_version']!==1||time()>(int)($data['legacy_until']??0)){sg_session_forget();return;}
 }elseif($_SESSION['sg_user_id']!==$record['id']||(int)$_SESSION['sg_auth_version']!==(int)$record['auth_version']||(int)($_SESSION['sg_last_activity']??0)<time()-28800){sg_session_forget();return;}
 sg_session_bind($record);
}
function sg_route_roles(): ?array {
 $script=realpath($_SERVER['SCRIPT_FILENAME']??'');$root=realpath(dirname(__DIR__));if(!$script||!$root||!str_starts_with(strtolower($script),strtolower($root).DIRECTORY_SEPARATOR))return null;
 $relative=strtolower(str_replace('\\','/',substr($script,strlen($root)+1)));
 $routes=['modules/usuarios.php'=>['admin'],'api/usuarios.php'=>['admin'],'modules/operacion.php'=>['admin'],'api/operacion.php'=>['admin'],'modules/whatsapp.php'=>['admin'],
 'modules/documentos.php'=>['admin','gerente'],'documentos/subir_archivos.php'=>['admin','gerente'],'api/documentos.php'=>['admin','gerente'],'documentos/extraer_contenido.php'=>['admin','gerente'],'documentos/extraer_docx.php'=>['admin','gerente'],'documentos/extraer_imagenes.php'=>['admin','gerente'],
 'modules/reportes.php'=>['admin','gerente'],'api/generar_reporte.php'=>['admin','gerente'],'modules/kpis.php'=>['admin','gerente'],
 'modules/compras.php'=>['admin','gerente'],'api/compras.php'=>['admin','gerente']];
 return $routes[$relative]??null;
}
function sg_access_denied(): never {
 $path=str_replace('\\','/',$_SERVER['SCRIPT_NAME']??'');$json=str_contains($path,'/api/')||($_SERVER['REQUEST_METHOD']??'GET')==='POST';
 if($json)sg_json(['ok'=>false,'error'=>'Tu cuenta no tiene permiso para acceder a esta función.'],403);
 http_response_code(403);header('Cache-Control: no-store');header('Content-Type: text/html; charset=utf-8');
 echo '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Acceso restringido</title><link rel="stylesheet" href="/sistema/theme.css"><style>body{margin:0;background:var(--bg);color:var(--text);font:15px/1.8 var(--font);display:grid;place-items:center;min-height:100dvh}main{max-width:480px;margin:25px;padding:32px;background:var(--surface);border:1px solid var(--border);border-radius:12px}a{color:var(--accent)}</style><main><h1>Acceso restringido</h1><p>Tu cuenta no tiene permiso para abrir esta función.</p><a href="/sistema/home.php">Volver al inicio</a></main></html>';exit;
}
function sg_login_keys(string $username): array {$ip=$_SERVER['REMOTE_ADDR']??'local';return [hash('sha256','cuenta|'.$ip.'|'.$username)=>6,hash('sha256','origen|'.$ip)=>30];}
function sg_login_blocked(array $keys): bool {
 $db=sg_db();$q=$db->prepare('SELECT bloqueado_hasta FROM auth_intentos WHERE clave=?');foreach($keys as $key=>$limit){$q->execute([$key]);$row=$q->get_result()->fetch_assoc();if(($row['bloqueado_hasta']??0)>time()){$q->close();$db->close();return true;}}$q->close();$db->close();return false;
}
function sg_login_failure(array $keys): void {
 $db=sg_db();try{$db->begin_transaction();$now=time();foreach($keys as $key=>$limit){$q=$db->prepare('INSERT IGNORE INTO auth_intentos(clave,fallos,ventana,bloqueado_hasta) VALUES(?,0,?,0)');$q->execute([$key,$now]);$q->close();$q=$db->prepare('SELECT fallos,ventana FROM auth_intentos WHERE clave=? FOR UPDATE');$q->execute([$key]);$row=$q->get_result()->fetch_assoc();$q->close();$expired=$row['ventana']<$now-900;$window=$expired?$now:(int)$row['ventana'];$count=$expired?1:(int)$row['fallos']+1;$q=$db->prepare('UPDATE auth_intentos SET fallos=?,ventana=?,bloqueado_hasta=? WHERE clave=?');$q->execute([$count,$window,$count>=$limit?$now+900:0,$key]);$q->close();}$db->commit();}catch(Throwable $e){$db->rollback();throw $e;}finally{$db->close();}
}
function sg_login(string $username,string $password): string {
 $username=sg_auth_username($username);$keys=sg_login_keys($username);if(sg_login_blocked($keys))return 'limite';
 $db=sg_db();$q=$db->prepare('SELECT id,username,nombre,rol,activo,auth_version,password_hash FROM usuarios WHERE username=? AND eliminado_en IS NULL');$q->execute([$username]);$record=$q->get_result()->fetch_assoc();$q->close();
 $dummy='$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi';$valid=password_verify($password,$record['password_hash']??$dummy);
 if(!$record||!$record['activo']||!$valid||!array_key_exists($record['rol'],sg_roles())){$db->close();sg_login_failure($keys);return 'credenciales';}
 if(password_needs_rehash($record['password_hash'],PASSWORD_DEFAULT)){$hash=password_hash($password,PASSWORD_DEFAULT);$q=$db->prepare('UPDATE usuarios SET password_hash=? WHERE id=?');$q->execute([$hash,$record['id']]);$q->close();}
 unset($record['password_hash']);$q=$db->prepare('UPDATE usuarios SET ultimo_acceso=? WHERE id=?');$q->execute([sg_sql_time(),$record['id']]);$q->close();$key=array_key_first($keys);$q=$db->prepare('DELETE FROM auth_intentos WHERE clave=?');$q->execute([$key]);$q->close();$db->close();
 session_regenerate_id(true);$_SESSION=[];sg_session_bind($record);return '';
}
