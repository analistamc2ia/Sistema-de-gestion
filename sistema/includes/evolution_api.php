<?php
declare(strict_types=1);
require_once __DIR__.'/green_api.php';
require_once dirname(__DIR__).'/api/whatsapp_lib.php';

const EV_WEBHOOK_URL='http://host.docker.internal/sistema/api/whatsapp_procesar.php';
function ev_config(): array {return ev_validate(wa_config());}
function ev_validate(array $cfg): array {
    $url=rtrim((string)($cfg['evolution_url']??''),'/');
    if(!preg_match('~^http://(?:localhost|127\.0\.0\.1):8080$~D',$url)||
        !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',(string)($cfg['instance']??''))||
        !is_string($cfg['evolution_key']??null)||$cfg['evolution_key']===''||strlen($cfg['evolution_key'])>512||preg_match('/[\x00-\x20\x7f]/',$cfg['evolution_key'])||
        !is_string($cfg['bridge_token']??null)||strlen($cfg['bridge_token'])<16)
        throw new InvalidArgumentException('Revisa la conexión privada de Evolution en el servidor.');
    $cfg['evolution_url']=$url;$cfg['instance_id']='evolution:'.$cfg['instance'];
    return $cfg;
}
function ev_error(string $kind): string {
    return match($kind){
        'unauthorized'=>'Evolution requiere volver a vincular WhatsApp.',
        'webhook'=>'Revisa la conexión de Evolution con el receptor del sistema.',
        'credentials'=>'Evolution rechazó la clave de conexión del servidor.',
        'settings'=>'Evolution tiene deshabilitada la recepción de grupos.',
        'network','timeout'=>'No se pudo confirmar la conexión con Evolution.',
        'chart'=>'No se pudo generar la gráfica.',
        'uncertain'=>'Hay un envío sin confirmar. Revisa WhatsApp antes de repetir la consulta.',
        default=>'No se completó la operación con Evolution. Revisa el servicio.'
    };
}
function ev_http_result(int $status,int $errno,string $raw,bool $sending): array {
    if($errno)throw new GreenApiException($errno===28?'timeout':'network',in_array($errno,[6,7],true));
    if($status===401||$status===403)throw new GreenApiException('credentials');
    if($status===429)throw new GreenApiException('limited',true);
    if($status<200||$status>=300)throw new GreenApiException($status>=400&&$status<500?'request':'protocol');
    $data=json_decode($raw,true);
    if(!is_array($data))throw new GreenApiException('protocol');
    if($sending){
        $id=$data['key']['id']??'';
        if(!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$id))throw new GreenApiException('protocol');
        return ['idMessage'=>$id];
    }
    return $data;
}
function ev_request(array $cfg,string $method,?array $body=null): array {
    $cfg=ev_validate($cfg);$name=rawurlencode($cfg['instance']);$sending=false;
    $route=match($method){
        'connectionState'=>'/instance/connectionState/'.$name,
        'getWebhook'=>'/webhook/find/'.$name,'setWebhook'=>'/webhook/set/'.$name,
        'getSettings'=>'/settings/find/'.$name,
        'getChats'=>'/group/fetchAllGroups/'.$name.'?getParticipants=false',
        'sendMessage'=>'/message/sendText/'.$name,'sendFileByUpload'=>'/message/sendMedia/'.$name,
        default=>throw new InvalidArgumentException('Método de Evolution no permitido.')
    };
    if(in_array($method,['sendMessage','sendFileByUpload'],true)){
        if(!is_string($body['chatId']??null)||!cp_group_id($body['chatId']))throw new InvalidArgumentException('El bot solo envía a grupos autorizados.');
        $sending=true;
        if($method==='sendMessage')$body=['number'=>$body['chatId'],'text'=>$body['message']];
        else{
            $file=$body['file']??null;
            if(!$file instanceof CURLStringFile||$file->mime!=='image/png'||!str_starts_with($file->data,"\x89PNG\r\n\x1a\n"))throw new InvalidArgumentException('Gráfica no válida.');
            $body=['number'=>$body['chatId'],'mediatype'=>'image','mimetype'=>'image/png','fileName'=>'grafica-precios.png','caption'=>$body['caption'],'media'=>base64_encode($file->data)];
        }
    }
    $ch=curl_init($cfg['evolution_url'].$route);
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>$sending?30:12,
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>['Content-Type: application/json','apikey: '.$cfg['evolution_key']]];
    if($body!==null){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    curl_setopt_array($ch,$options);$raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$errno=curl_errno($ch);curl_close($ch);
    return ev_http_result($status,$errno,is_string($raw)?$raw:'',$sending);
}
function ev_probe(array $cfg,?callable $call=null): array {
    $call=$call??'ev_request';$state=$call($cfg,'connectionState');
    if(($state['instance']['state']??$state['state']??'')!=='open')throw new GreenApiException('unauthorized');
    $webhook=$call($cfg,'getWebhook');$webhook=$webhook['webhook']??$webhook;$headers=[];
    foreach(($webhook['headers']??[]) as $k=>$v)$headers[strtolower((string)$k)]=$v;
    if(empty($webhook['enabled'])||($webhook['url']??'')!==EV_WEBHOOK_URL||!empty($webhook['webhookByEvents'])||
        !in_array('MESSAGES_UPSERT',$webhook['events']??[],true)||
        !is_string($headers['x-whatsapp-bridge']??null)||!hash_equals($cfg['bridge_token'],$headers['x-whatsapp-bridge']))throw new GreenApiException('webhook');
    $settings=$call($cfg,'getSettings');$settings=$settings['settings']??$settings;
    if(($settings['groupsIgnore']??true)!==false)throw new GreenApiException('settings');
    return ['ok'=>true,'state'=>'open','webhook'=>true];
}
function ev_event(PDO $db,array $payload,array $cfg,array $settings): ?array {
    if(!$settings['enabled']||$settings['provider']!=='evolution'||($payload['instance']??'')!==$cfg['instance'])return null;
    if(!is_string($payload['event']??null)||strtolower(str_replace('_','.', $payload['event']))!=='messages.upsert')return null;
    $data=$payload['data']??[];if(!is_array($data))return null;$key=$data['key']??[];
    if(!is_array($key)||!is_bool($key['fromMe']??null))return null;
    $chat=$key['remoteJid']??'';$id=$key['id']??'';$timestamp=$data['messageTimestamp']??0;
    if(is_array($timestamp))$timestamp=$timestamp['low']??0;
    if(!is_string($chat)||!cp_group_id($chat)||!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$id)||!is_numeric($timestamp))return null;
    $timestamp=(int)$timestamp;
    if($timestamp<max((int)$settings['since'],(int)($settings['evolution_since']??0))||$timestamp>time()+120)return null;
    $permissions=cp_group($db,$chat);
    if(!$permissions||!$permissions['autorizado']||(!$permissions['captura']&&!$permissions['respuestas']))return null;
    $author='';foreach([$key['participantAlt']??null,$key['participant']??null,$data['participant']??null,$key['fromMe']?($payload['sender']??null):null] as $value){
        if(is_string($value)&&preg_match('/^\d+@(?:s\.whatsapp\.net|c\.us|lid)$/D',$value)){$author=$value;break;}
    }
    if($author==='')return null;
    $message=$data['message']??[];if(!is_array($message))return null;
    for($depth=0;$depth<3;$depth++){
        $next=$message['ephemeralMessage']['message']??$message['viewOnceMessage']['message']??$message['viewOnceMessageV2']['message']??null;
        if(!is_array($next))break;$message=$next;
    }
    $text=$message['conversation']??$message['extendedTextMessage']['text']??'';
    if(!is_string($text)||trim($text)===''||mb_strlen($text)>16000)return null;
    if($key['fromMe']&&(str_starts_with(trim($text),'*Asistente de compras*')||cp_q($db,"SELECT 1 FROM ga_outbox WHERE id_message=? AND id_message<>'' LIMIT 1",[$id])->fetchColumn()))return null;
    return ['id'=>hash('sha256',$cfg['instance'].'|'.$chat.'|'.$id),'group_id'=>$chat,'author'=>$author,
        'name'=>is_string($data['pushName']??null)?mb_substr($data['pushName'],0,120):'',
        'text'=>trim($text),'timestamp'=>$timestamp,'remote'=>$chat,'group'=>true,'type'=>'texto','permissions'=>$permissions];
}
function ev_process(PDO $db,array $payload,array $cfg): array {
    $settings=cp_settings($db);$event=ev_event($db,$payload,$cfg,$settings);
    if(!$event)return ['ok'=>true,'status'=>'ignored'];
    $settings['green_since']=(int)($settings['evolution_since']??0);
    $result=cp_queue_event($db,$event,$cfg,$settings);
    ga_runtime($db,'evolution_last_event',['updated'=>time(),'result'=>$result['status']]);
    return ['ok'=>true]+$result;
}
function ev_send_one(PDO $db,array $cfg,?callable $call=null): string {return ga_send_one($db,$cfg,$call??'ev_request','evolution');}
function ev_discover_groups(PDO $db,array $cfg,?callable $call=null): int {
    $call=$call??'ev_request';$items=$call($cfg,'getChats');
    if(!array_is_list($items)||count($items)>10000)throw new GreenApiException('protocol');
    $groups=[];foreach($items as $item){
        if(!is_array($item)||!is_string($item['id']??null)||!cp_group_id($item['id']))continue;
        $groups[]=['id'=>$item['id'],'name'=>is_string($item['subject']??null)?$item['subject']:''];
    }
    cp_group_discover($db,$groups);ga_runtime($db,'groups_sync',['updated'=>time(),'count'=>count($groups),'provider'=>'evolution']);return count($groups);
}
function ev_fingerprint(array $cfg): string {return hash('sha256',$cfg['evolution_url'].'|'.$cfg['instance'].'|'.$cfg['evolution_key']);}
function ev_activate(PDO $db,array $cfg,string $actor,?callable $call=null): array {
    if(!ga_healthy($db))throw new InvalidArgumentException('El receptor del bot no está disponible en el servidor.');
    $probe=ev_probe($cfg,$call);$settings=cp_settings($db);
    if($settings['provider']!=='evolution'||!$settings['enabled'])$settings['evolution_since']=time();
    $settings['provider']='evolution';$settings['enabled']=true;cp_save_settings($db,$settings,$actor);
    ga_runtime($db,'evolution_verified',['updated'=>time(),'fingerprint'=>ev_fingerprint($cfg)]);return $probe;
}
