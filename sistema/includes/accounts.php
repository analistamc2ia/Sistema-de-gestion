<?php
declare(strict_types=1);
require_once __DIR__.'/app.php';
require_once __DIR__.'/accounts_retention.php';

function sg_roles(): array {return ['admin'=>'Admin','gerente'=>'Gerente','usuario'=>'Usuario normal'];}
function sg_role_description(string $role): string {
 return ['admin'=>'Acceso completo, incluida administración y bot de compras.','gerente'=>'Inicio, Documentos, Asistente IA, Reportes, Indicadores y Compras y precios.','usuario'=>'Inicio y Asistente IA, con consulta de la biblioteca compartida.'][$role]??'';
}
function sg_accounts_schema(): void {
 $db=sg_db();
 $db->query("CREATE TABLE IF NOT EXISTS usuarios(id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,username VARCHAR(40) NOT NULL UNIQUE,nombre VARCHAR(120) NOT NULL,rol VARCHAR(16) NOT NULL,activo TINYINT(1) NOT NULL DEFAULT 1,password_hash VARCHAR(255) NOT NULL,auth_version INT UNSIGNED NOT NULL DEFAULT 1,creado DATETIME NOT NULL,actualizado DATETIME NOT NULL,ultimo_acceso DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $db->query("CREATE TABLE IF NOT EXISTS usuarios_auditoria(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,actor_id CHAR(32) CHARACTER SET ascii NOT NULL,usuario_id CHAR(32) CHARACTER SET ascii NOT NULL,accion VARCHAR(32) NOT NULL,creado DATETIME NOT NULL,INDEX(usuario_id,creado)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
 $db->query("CREATE TABLE IF NOT EXISTS auth_intentos(clave CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,fallos INT UNSIGNED NOT NULL,ventana INT UNSIGNED NOT NULL,bloqueado_hasta INT UNSIGNED NOT NULL) ENGINE=InnoDB");
 $fields=array_column($db->query('SHOW COLUMNS FROM usuarios')->fetch_all(MYSQLI_ASSOC),'Field');
 if(!in_array('eliminado_en',$fields,true))$db->query('ALTER TABLE usuarios ADD COLUMN eliminado_en DATETIME NULL');
 if(!in_array('eliminado_por',$fields,true))$db->query('ALTER TABLE usuarios ADD COLUMN eliminado_por CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL');
 $db->query("CREATE TABLE IF NOT EXISTS usuarios_nombres_reservados(username_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,usuario_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,creado DATETIME NOT NULL) ENGINE=InnoDB");
 $db->query("INSERT IGNORE INTO usuarios_nombres_reservados(username_hash,usuario_id,creado) SELECT SHA2(username,256),id,creado FROM usuarios");
 $db->close();
}
function sg_sql_time(): string {return gmdate('Y-m-d H:i:s');}
function sg_auth_username(mixed $name): string {return is_string($name)?strtolower(trim($name)):'';}
function sg_account_record(string $username): ?array {
 $db=sg_db();$q=$db->prepare('SELECT id,username,nombre,rol,activo,auth_version FROM usuarios WHERE username=? AND eliminado_en IS NULL');$q->execute([$username]);$record=$q->get_result()->fetch_assoc();$q->close();$db->close();return $record?:null;
}
function sg_users_public(bool $deleted=false): array {
 $db=sg_db();$rows=$db->query('SELECT id,username,nombre,rol,activo,creado,actualizado,ultimo_acceso,eliminado_en FROM usuarios WHERE eliminado_en IS '.($deleted?'NOT NULL':'NULL').' ORDER BY nombre,username')->fetch_all(MYSQLI_ASSOC);$db->close();
 foreach($rows as &$row){
  $deadline=$row['eliminado_en']?sg_users_trash_deadline($row['eliminado_en']):null;
  $row['vence_en']=$deadline?$deadline->format('Y-m-d\TH:i:s\Z'):null;
  $row['restaurable']=$deadline && $deadline->getTimestamp()>time();
  $row['dias_restantes']=$deadline?max(0,(int)ceil(($deadline->getTimestamp()-time())/86400)):0;
  $row['activo']=(bool)$row['activo'];foreach(['creado','actualizado','ultimo_acceso','eliminado_en']as $key)$row[$key]=$row[$key]?str_replace(' ','T',$row[$key]).'Z':null;}unset($row);return $rows;
}
function sg_password_validate(mixed $password,mixed $confirmation): string {
 if(!is_string($password)||!is_string($confirmation)||!hash_equals($password,$confirmation))throw new InvalidArgumentException('Las contraseñas no coinciden.');
 if(mb_strlen($password)<12||strlen($password)>72||str_contains($password,"\0"))throw new InvalidArgumentException('Usa una contraseña de al menos 12 caracteres y como máximo 72 bytes.');
 return $password;
}
function sg_user_fields(array $body,bool $new=false): array {
 $name=is_string($body['nombre']??null)?trim($body['nombre']):'';$role=$body['rol']??'';
 if(mb_strlen($name)<2||mb_strlen($name)>120||preg_match('/[\x00-\x1f\x7f]/u',$name))throw new InvalidArgumentException('Escribe un nombre de 2 a 120 caracteres.');
 if(!is_string($role)||!array_key_exists($role,sg_roles()))throw new InvalidArgumentException('Selecciona uno de los tres permisos disponibles.');
 if(isset($body['activo'])&&!is_bool($body['activo']))throw new InvalidArgumentException('El estado de la cuenta no es válido.');
 $out=['nombre'=>$name,'rol'=>$role,'activo'=>$body['activo']??true];
 if($new){$username=sg_auth_username($body['username']??null);if(!preg_match('/^[a-z][a-z0-9._-]{2,39}$/D',$username))throw new InvalidArgumentException('El usuario debe comenzar con una letra y tener entre 3 y 40 letras, números, puntos, guiones o guiones bajos.');$out['username']=$username;}
 return $out;
}
function sg_users_audit(mysqli $db,string $actor,string $id,string $action): void {$q=$db->prepare('INSERT INTO usuarios_auditoria(actor_id,usuario_id,accion,creado) VALUES(?,?,?,?)');$q->execute([$actor,$id,$action,sg_sql_time()]);$q->close();}
function sg_users_create(array $body,array $actor): string {
 $fields=sg_user_fields($body,true);$password=sg_password_validate($body['password']??null,$body['confirmacion']??null);$hash=password_hash($password,PASSWORD_DEFAULT);unset($password);$id=bin2hex(random_bytes(16));$now=sg_sql_time();$db=sg_db();
 try{$db->begin_transaction();
 $q=$db->prepare('INSERT INTO usuarios_nombres_reservados(username_hash,usuario_id,creado) VALUES(?,?,?)');$q->execute([hash('sha256',$fields['username']),$id,$now]);$q->close();
 $q=$db->prepare('INSERT INTO usuarios(id,username,nombre,rol,activo,password_hash,creado,actualizado) VALUES(?,?,?,?,?,?,?,?)');$q->execute([$id,$fields['username'],$fields['nombre'],$fields['rol'],$fields['activo']?1:0,$hash,$now,$now]);$q->close();sg_users_audit($db,$actor['uid'],$id,'crear');$db->commit();return $id;}
 catch(mysqli_sql_exception $e){$db->rollback();if($e->getCode()===1062)throw new InvalidArgumentException('Ese nombre de usuario ya existe. Elige otro.');throw new RuntimeException('No se pudo crear la cuenta.');}finally{$db->close();}
}
function sg_users_update(array $body,array $actor): void {
 $fields=sg_user_fields($body);$id=(string)($body['id']??'');if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Cuenta no válida.');
 if($id===$actor['uid']&&(!$fields['activo']||$fields['rol']!=='admin'))throw new InvalidArgumentException('Conserva tu cuenta administradora activa. Usa otra cuenta administradora para cambiar ese acceso.');
 $db=sg_db();try{$db->begin_transaction();
  // Lock administrators in a stable order so concurrent changes cannot remove the last one.
  $admins=$db->query("SELECT id FROM usuarios WHERE rol='admin' AND activo=1 AND eliminado_en IS NULL ORDER BY id FOR UPDATE")->fetch_all(MYSQLI_ASSOC);
  $q=$db->prepare('SELECT rol,activo FROM usuarios WHERE id=? AND eliminado_en IS NULL FOR UPDATE');$q->execute([$id]);$old=$q->get_result()->fetch_assoc();$q->close();if(!$old)throw new InvalidArgumentException('Cuenta no disponible.');
  if($old['rol']==='admin'&&$old['activo']&&(!$fields['activo']||$fields['rol']!=='admin')&&count($admins)<2)throw new InvalidArgumentException('Debe quedar al menos una cuenta administradora activa.');
  $revoke=$old['rol']!==$fields['rol']||(bool)$old['activo']!==$fields['activo'];$q=$db->prepare('UPDATE usuarios SET nombre=?,rol=?,activo=?,auth_version=auth_version+?,actualizado=? WHERE id=?');$q->execute([$fields['nombre'],$fields['rol'],$fields['activo']?1:0,$revoke?1:0,sg_sql_time(),$id]);$q->close();sg_users_audit($db,$actor['uid'],$id,'editar_acceso');$db->commit();
 }catch(Throwable $e){$db->rollback();if($e instanceof InvalidArgumentException)throw $e;throw new RuntimeException('No se pudo actualizar la cuenta.');}finally{$db->close();}
}
function sg_users_password(array $body,array $actor): bool {
 $id=(string)($body['id']??'');if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Cuenta no válida.');$password=sg_password_validate($body['password']??null,$body['confirmacion']??null);$hash=password_hash($password,PASSWORD_DEFAULT);unset($password);$db=sg_db();
 try{$db->begin_transaction();$q=$db->prepare('UPDATE usuarios SET password_hash=?,auth_version=auth_version+1,actualizado=? WHERE id=? AND eliminado_en IS NULL');$q->execute([$hash,sg_sql_time(),$id]);$changed=$q->affected_rows;$q->close();if(!$changed)throw new InvalidArgumentException('Cuenta no disponible.');sg_users_audit($db,$actor['uid'],$id,'restablecer_password');$db->commit();return $id===$actor['uid'];}
 catch(Throwable $e){$db->rollback();if($e instanceof InvalidArgumentException)throw $e;throw new RuntimeException('No se pudo cambiar la contraseña.');}finally{$db->close();}
}


function sg_users_delete(array $body,array $actor): void {
 $id=is_string($body['id']??null)?$body['id']:'';
 if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Cuenta no válida.');
 if($id===$actor['uid'])throw new InvalidArgumentException('No puedes eliminar tu propia cuenta administradora.');
 $confirmation=$body['confirmacion']??null;
 if(!is_string($confirmation)||$confirmation==='')throw new InvalidArgumentException('Confirma la cuenta que quieres eliminar.');
 $db=sg_db();try{$db->begin_transaction();
  $admins=$db->query("SELECT id FROM usuarios WHERE rol='admin' AND activo=1 AND eliminado_en IS NULL ORDER BY id FOR UPDATE")->fetch_all(MYSQLI_ASSOC);
  if(!in_array($actor['uid'],array_column($admins,'id'),true))throw new InvalidArgumentException('Tu sesión administradora ya no está activa.');
  $q=$db->prepare('SELECT username,rol,activo,eliminado_en FROM usuarios WHERE id=? FOR UPDATE');$q->execute([$id]);$old=$q->get_result()->fetch_assoc();$q->close();
  if(!$old||$old['eliminado_en']!==null)throw new InvalidArgumentException('La cuenta ya no está disponible en el listado.');
  if(!hash_equals($old['username'],$confirmation))throw new InvalidArgumentException('La confirmación no coincide con la cuenta seleccionada. Actualiza el listado.');
  if($old['rol']==='admin'&&$old['activo']&&count($admins)<2)throw new InvalidArgumentException('Debe quedar al menos una cuenta administradora activa.');
  $now=sg_sql_time();$q=$db->prepare('UPDATE usuarios SET activo=0,eliminado_en=?,eliminado_por=?,auth_version=auth_version+1,actualizado=? WHERE id=?');$q->execute([$now,$actor['uid'],$now,$id]);$q->close();
  sg_users_audit($db,$actor['uid'],$id,'eliminar');$db->commit();
 }catch(Throwable $e){$db->rollback();if($e instanceof InvalidArgumentException)throw $e;throw new RuntimeException('No se pudo eliminar la cuenta.');}finally{$db->close();}
}
function sg_users_restore(array $body,array $actor): void {
 $id=is_string($body['id']??null)?$body['id']:'';
 if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException('Cuenta no válida.');
 $db=sg_db();try{$db->begin_transaction();
  $admins=$db->query("SELECT id FROM usuarios WHERE rol='admin' AND activo=1 AND eliminado_en IS NULL ORDER BY id FOR UPDATE")->fetch_all(MYSQLI_ASSOC);
  if(!in_array($actor['uid'],array_column($admins,'id'),true))throw new InvalidArgumentException('Tu sesión administradora ya no está activa.');
  $q=$db->prepare('SELECT eliminado_en FROM usuarios WHERE id=? FOR UPDATE');$q->execute([$id]);$old=$q->get_result()->fetch_assoc();$q->close();
  if(!$old||$old['eliminado_en']===null)throw new InvalidArgumentException('La cuenta ya no está disponible en la papelera.');
  if(sg_users_trash_expired($old['eliminado_en']))throw new InvalidArgumentException('El plazo de 30 días terminó. La cuenta y su historial privado ya no pueden restaurarse.');
  $q=$db->prepare('UPDATE usuarios SET eliminado_en=NULL,eliminado_por=NULL,activo=0,auth_version=auth_version+1,actualizado=? WHERE id=?');$q->execute([sg_sql_time(),$id]);$q->close();
  sg_users_audit($db,$actor['uid'],$id,'restaurar');$db->commit();
 }catch(Throwable $e){$db->rollback();if($e instanceof InvalidArgumentException)throw $e;throw new RuntimeException('No se pudo restaurar la cuenta.');}finally{$db->close();}
}
