<?php
require_once dirname(__DIR__).'/includes/accounts.php';
$user=sg_user();sg_admin($user);$method=$_SERVER['REQUEST_METHOD'];if($method==='POST')sg_require_csrf();session_write_close();
try{
 if($method==='GET')sg_json(['ok'=>true,'usuarios'=>sg_users_public(),'eliminados'=>sg_users_public(true),'actual'=>$user['uid'],'roles'=>sg_roles(),'retencion_dias'=>sg_users_trash_days(),'hora_servidor'=>gmdate('c')]);
 if($method!=='POST')sg_json(['ok'=>false,'error'=>'Método no permitido.'],405);
 $body=json_decode(file_get_contents('php://input'),true);if(!is_array($body))throw new InvalidArgumentException('Solicitud no válida.');
 $action=$body['accion']??'';
 if($action==='crear'){$id=sg_users_create($body,$user);sg_json(['ok'=>true,'id'=>$id,'message'=>'Cuenta creada. Ya puede iniciar sesión con el permiso seleccionado.'],201);}
 if($action==='editar'){sg_users_update($body,$user);sg_json(['ok'=>true,'message'=>'Cuenta actualizada. Los cambios de permiso o estado cierran las sesiones anteriores.']);}
 if($action==='password'){$self=sg_users_password($body,$user);sg_json(['ok'=>true,'volver_login'=>$self,'message'=>$self?'Contraseña actualizada. Inicia sesión nuevamente.':'Contraseña actualizada. Las sesiones anteriores de esa cuenta quedaron cerradas.']);}
 if($action==='eliminar'){sg_users_delete($body,$user);sg_json(['ok'=>true,'message'=>'Usuario enviado a la papelera. Puedes restaurar la cuenta y su historial durante 30 días; después se eliminan automáticamente.']);}
 if($action==='restaurar'){sg_users_restore($body,$user);sg_json(['ok'=>true,'message'=>'Usuario restaurado como inactivo. Puedes habilitar su acceso desde Editar acceso.']);}
 throw new InvalidArgumentException('Acción no válida.');
}catch(InvalidArgumentException $e){sg_json(['ok'=>false,'error'=>$e->getMessage()],422);}catch(Throwable){sg_json(['ok'=>false,'error'=>'No se pudo completar la operación. Revisa la conexión e inténtalo de nuevo.'],500);}
