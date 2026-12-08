<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/compras.php';
require_once dirname(__DIR__).'/auth.php';
$user=sg_user();
if(!tieneAcceso(['admin','gerente']))sg_json(['ok'=>false,'error'=>'Tu cuenta no tiene acceso a compras.'],403);
try{
    $db=cp_db();$settings=cp_settings($db);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        sg_require_csrf();
        $raw=file_get_contents('php://input',false,null,0,20001);
        if(strlen($raw)>20000)sg_json(['ok'=>false,'error'=>'El mensaje es demasiado largo.'],413);
        $body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($body))throw new InvalidArgumentException('Solicitud no válida.');
        $action=$body['action']??'';
        if($action==='preview')sg_json(['ok'=>true,'rows'=>cp_parse(mb_substr((string)($body['text']??''),0,16000))]);
        if(!in_array($action,['review','discard','location'],true))throw new InvalidArgumentException('Acción no válida.');
        $scope=cp_scope($db,(string)($body['group']??$settings['group_id']));
        $row=cp_scoped_detail($db,(int)($body['id']??0),$scope);
        if(!$row)sg_json(['ok'=>false,'error'=>'Cotización no disponible en este grupo.'],404);
        cp_review($db,(int)$row['id'],$body,$user['id'],$row['grupo']);
        sg_json(['ok'=>true]);
    }
    if($_SERVER['REQUEST_METHOD']!=='GET')sg_json(['ok'=>false,'error'=>'Método no permitido.'],405);
    $action=$_GET['action']??'dashboard';
    if($action==='detail'){
        $row=cp_scoped_detail($db,(int)($_GET['id']??0),cp_scope($db,(string)($_GET['group']??$settings['group_id'])));
        if(!$row)sg_json(['ok'=>false,'error'=>'Cotización no disponible.'],404);
        $row['date']=cp_date((int)$row['publicado'])->format('d/m/Y H:i');
        sg_json(['ok'=>true,'row'=>$row]);
    }
    if($action!=='dashboard')throw new InvalidArgumentException('Consulta no válida.');
    sg_json(cp_dashboard($db,$settings,$_GET));
}catch(InvalidArgumentException|JsonException $e){sg_json(['ok'=>false,'error'=>$e instanceof JsonException?'Solicitud no válida.':$e->getMessage()],400);}
catch(Throwable $e){error_log('Compras: '.get_class($e));sg_json(['ok'=>false,'error'=>'No se pudo consultar o guardar la información. Inténtalo nuevamente.'],500);}
