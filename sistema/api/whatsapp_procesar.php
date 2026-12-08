<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
require_once dirname(__DIR__).'/includes/evolution_api.php';
try {
    $cfg=ev_config();
    if($_SERVER['REQUEST_METHOD']!=='POST'||!is_string($_SERVER['HTTP_X_WHATSAPP_BRIDGE']??null)||
        !hash_equals($cfg['bridge_token'],$_SERVER['HTTP_X_WHATSAPP_BRIDGE'])){
        http_response_code(401);echo '{"ok":false,"error":"No autorizado"}';exit;
    }
    if(is_file(ga_root().'/ops/backup.lock')){http_response_code(503);echo '{"ok":false,"error":"Mantenimiento temporal"}';exit;}
    $raw=file_get_contents('php://input',false,null,0,1048577);
    if(strlen($raw)>1048576){http_response_code(413);echo '{"ok":false,"error":"Evento demasiado grande"}';exit;}
    $payload=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if(!is_array($payload))throw new InvalidArgumentException();
    set_time_limit(60);$db=cp_db();ga_schema($db);
    if(is_array($payload['data']??null)&&array_is_list($payload['data'])){
        if(count($payload['data'])>100)throw new InvalidArgumentException();$results=[];
        foreach($payload['data'] as $item){if(!is_array($item))throw new InvalidArgumentException();$one=$payload;$one['data']=$item;$results[]=ev_process($db,$one,$cfg)['status'];}
        $result=['ok'=>true,'status'=>'batch','results'=>$results];
    }else $result=ev_process($db,$payload,$cfg);
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}catch(JsonException|InvalidArgumentException $e){http_response_code(400);echo '{"ok":false,"error":"Evento no válido"}';}
catch(Throwable $e){http_response_code(500);echo '{"ok":false,"error":"No se pudo procesar el evento"}';}
