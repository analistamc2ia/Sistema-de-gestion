<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/app.php';
require_once dirname(__DIR__).'/includes/ia_quota.php';
sg_service();
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')sg_json(['ok'=>false,'error'=>'Método no permitido.'],405);
$raw=file_get_contents('php://input',false,null,0,4097);
if(!is_string($raw)||strlen($raw)>4096)sg_json(['ok'=>false,'error'=>'Lectura demasiado grande.'],413);
try {
    $input=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($input))throw new InvalidArgumentException();
    $updated=sg_ia_record(sg_config()['private_root'],$input);
    sg_json(['ok'=>true,'actualizada'=>$updated]);
}catch(JsonException|InvalidArgumentException){sg_json(['ok'=>false,'error'=>'Lectura de cuota no válida.'],400);}
catch(Throwable){sg_json(['ok'=>false,'error'=>'No se pudo guardar la lectura de cuota.'],503);}
