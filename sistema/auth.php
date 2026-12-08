<?php
declare(strict_types=1);
require_once __DIR__.'/includes/identity.php';
try{sg_auth_bootstrap();}catch(Throwable){http_response_code(503);exit('No se pudo verificar la sesión. Revisa la conexión de la base de datos.');}
function verificarSesion(): void {if(!sg_account($_SESSION)){header('Location: /sistema/index.php?error=sesion');exit;}}
function tieneAcceso(array $roles): bool {$role=$_SESSION['rol']??'';return $role==='admin'||in_array($role,$roles,true);}
function verificarRol(array $roles): void {verificarSesion();if(!tieneAcceso($roles))sg_access_denied();}
$sgRouteRoles=sg_route_roles();if($sgRouteRoles&&sg_account($_SESSION)&&!tieneAcceso($sgRouteRoles))sg_access_denied();
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){header('Location: /sistema/index.php');exit;}
 $action=$_POST['accion']??'';$token=$_POST['csrf']??'';
 if(!is_string($token)||empty($_SESSION['sistema_csrf'])||!hash_equals($_SESSION['sistema_csrf'],$token)){header('Location: /sistema/index.php?error=sesion');exit;}
 if($action==='logout'){sg_session_forget();setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off']);header('Location: /sistema/index.php');exit;}
 if($action==='login'){
  $username=is_string($_POST['username']??null)?mb_substr($_POST['username'],0,80):'';$password=is_string($_POST['password']??null)?$_POST['password']:'';
  try{$error=sg_login($username,$password);}catch(Throwable){$error='servicio';}
  header('Location: '.($error?'/sistema/index.php?error='.$error:'/sistema/home.php'));exit;
 }
 http_response_code(400);exit('Solicitud no válida.');
}
