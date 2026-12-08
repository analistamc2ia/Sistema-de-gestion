<?php
declare(strict_types=1);
require_once __DIR__.'/compras_bot.php';
require_once __DIR__.'/compras_chart.php';

require_once __DIR__.'/green_api_quota.php';

const GA_VERSION='20261203.3';

class GreenApiException extends RuntimeException {
    public function __construct(public string $kind,public bool $retrySafe=false){parent::__construct(ga_error($kind));}
}
function ga_error(string $kind): string {
    return match($kind){
        'credentials'=>'Revisa el ID y el token de la instancia de Green API.',
        'network'=>'No se pudo conectar con Green API. Se volverá a intentar.',
        'timeout'=>'Green API no confirmó la respuesta a tiempo.',
        'limited'=>'Green API limitó temporalmente las solicitudes. Se volverá a intentar.',
        'quota'=>'Green API rechazó el envío por un límite del plan. Revisa los chats permitidos en su consola.',
        'unauthorized'=>'Vuelve a vincular el teléfono en Green API.',
        'webhook'=>'Deja vacío Webhook URL en Green API para recibir desde este sistema.',
        'incoming'=>'Activa las notificaciones de mensajes entrantes en Green API.',
        'settings'=>'No se pudo comprobar la configuración de la instancia.',
        'uncertain'=>'Hay un envío por confirmar. Revisa WhatsApp antes de volver a consultar.',
        'request'=>'Green API rechazó la solicitud. Revisa la instancia y los chats permitidos por tu plan.',
        'protocol'=>'Green API devolvió una respuesta inesperada.',
        'chart'=>'No se pudo generar la gráfica. Revisa la librería GD y las fuentes del servidor.',
        default=>'No se completó el procesamiento. El sistema lo volverá a intentar.'
    };
}
function ga_root(): string {return rtrim(sg_config()['private_root'],'/\\');}
function ga_owner(): string {return hash('sha256',strtolower(php_uname('n')).'|'.strtolower((string)realpath(dirname(__DIR__))));}
function ga_defaults(): array {return ['api_url'=>'https://api.green-api.com','instance_id'=>'','token'=>'','message_namespace'=>'','allowed_numbers'=>[],'owner'=>''];}
function ga_config(?string $root=null): array {
    $path=($root??ga_root()).'/green-api.json';
    if(!is_file($path))return ga_defaults();
    $raw=json_decode((string)file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($raw))throw new RuntimeException('Configuración privada no válida.');
    return array_replace(ga_defaults(),$raw);
}
function ga_validate(array $cfg,bool $requireToken=true): array {
    $url=rtrim(trim((string)($cfg['api_url']??'')),'/');
    // Never send the private token to arbitrary hosts, redirect targets or proxy paths.
    if(!preg_match('~^https://(?:[0-9]+\.api\.greenapi\.com|api\.green-api\.com)$~D',$url))
        throw new InvalidArgumentException('Usa la apiUrl HTTPS que muestra tu instancia de Green API.');
    $id=trim((string)($cfg['instance_id']??''));$token=trim((string)($cfg['token']??''));
    if(!preg_match('/^\d{6,20}$/D',$id))throw new InvalidArgumentException('El ID de instancia debe contener solo números.');
    if(($requireToken||$token!=='')&&!preg_match('/^[a-zA-Z0-9_-]{16,256}$/D',$token))throw new InvalidArgumentException('Pega el apiTokenInstance completo de Green API.');
    $cfg['api_url']=$url;$cfg['instance_id']=$id;$cfg['token']=$token;
    if(!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',(string)($cfg['message_namespace']??'')))$cfg['message_namespace']='green-'.$id;
    return $cfg;
}
function ga_save_config(array $cfg,?string $root=null): void {
    $cfg=ga_validate($cfg);$root=$root??ga_root();$path=$root.'/green-api.json';
    $lock=fopen($path.'.lock','c');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('No se pudo guardar la conexión.');
    $tmp=$path.'.'.bin2hex(random_bytes(8)).'.tmp';
    try{
        $json=json_encode($cfg,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        $stream=fopen($tmp,'xb');if(!$stream)throw new RuntimeException('No se pudo guardar la conexión.');
        try{chmod($tmp,0600);if(fwrite($stream,$json)!==strlen($json)||!fflush($stream))throw new RuntimeException('Escritura incompleta.');if(function_exists('fsync'))fsync($stream);}finally{fclose($stream);}
        if(!rename($tmp,$path))throw new RuntimeException('No se pudo reemplazar la conexión.');
    }finally{if(is_file($tmp))unlink($tmp);flock($lock,LOCK_UN);fclose($lock);}
}
function ga_fingerprint(array $cfg): string {return hash('sha256',$cfg['api_url'].'|'.$cfg['instance_id'].'|'.$cfg['token']);}
function ga_phone(string $jid): string {
    if(!preg_match('/^(\d{10,15})(?:@(?:c\.us|s\.whatsapp\.net))?$/D',$jid,$m))return '';
    $number=$m[1];return strlen($number)===13&&str_starts_with($number,'521')?'52'.substr($number,3):$number;
}
function ga_allowed(string $jid,array $cfg): bool {
    $phone=ga_phone($jid);return $phone!==''&&in_array($phone,array_map('ga_phone',$cfg['allowed_numbers']??[]),true);
}
function ga_request(array $cfg,string $method,?array $body=null,?string $receipt=null): mixed {
    $cfg=ga_validate($cfg);
    if(!in_array($method,['getStateInstance','getSettings','getChats','receiveNotification','deleteNotification','sendMessage','sendFileByUpload'],true))throw new InvalidArgumentException('Método no permitido.');
    if(in_array($method,['sendMessage','sendFileByUpload'],true)&&
        (!is_string($body['chatId']??null)||!cp_group_id($body['chatId'])))
        throw new InvalidArgumentException('El bot de compras solo envía mensajes a grupos.');
    $base=$method==='sendFileByUpload'&&$cfg['api_url']==='https://api.green-api.com'?'https://media.green-api.com':$cfg['api_url'];
    $url=$base.'/waInstance'.$cfg['instance_id'].'/'.$method.'/'.$cfg['token'];
    if($method==='deleteNotification'){
        if(!preg_match('/^\d{1,20}$/D',$receipt??''))throw new InvalidArgumentException('Recibo no válido.');
        $url.='/'.$receipt;
    }
    if($method==='receiveNotification')$url.='?receiveTimeout=20';
    $upload=$method==='sendFileByUpload';
    if($upload&&(!isset($body['file'])||!($body['file'] instanceof CURLStringFile)||$body['file']->mime!=='image/png'||strlen($body['file']->data)>2000000))throw new InvalidArgumentException('Imagen no válida.');
    $ch=curl_init($url);$raw='';
    curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>$method==='receiveNotification'?30:($upload?60:20),
        CURLOPT_HTTPHEADER=>$upload?['Accept: application/json']:['Content-Type: application/json','Accept: application/json'],
        CURLOPT_CUSTOMREQUEST=>in_array($method,['sendMessage','sendFileByUpload'],true)?'POST':($method==='deleteNotification'?'DELETE':'GET'),
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$raw): int {
            if(strlen($raw)+strlen($chunk)>1048576)return 0;$raw.=$chunk;return strlen($chunk);
        }]);
    if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$upload?$body:json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    $ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$errno=curl_errno($ch);curl_close($ch);
    // Vendor errors may echo a URL containing the token. Do not include bodies or curl_error in logs/errors.
    if($ok===false)throw new GreenApiException($errno===CURLE_OPERATION_TIMEDOUT?'timeout':'network',in_array($errno,[CURLE_COULDNT_RESOLVE_HOST,CURLE_COULDNT_CONNECT],true));
    if(in_array($code,[401,403],true))throw new GreenApiException('credentials');
    if($code===429)throw new GreenApiException('limited',true);
    if($code===466)throw new GreenApiException('quota');
    if($code<200||$code>=300)throw new GreenApiException($code>=500?'uncertain':'request');
    try{return json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(JsonException $e){throw new GreenApiException('protocol');}
}
function ga_probe(array $cfg,?callable $call=null): array {
    $call=$call??'ga_request';ga_validate($cfg);
    $state=$call($cfg,'getStateInstance');
    if(!is_array($state)||($state['stateInstance']??'')!=='authorized')throw new GreenApiException('unauthorized');
    $settings=$call($cfg,'getSettings');
    if(!is_array($settings)||!array_key_exists('webhookUrl',$settings))throw new GreenApiException('settings');
    if(trim((string)$settings['webhookUrl'])!=='')throw new GreenApiException('webhook');
    if(($settings['incomingWebhook']??'')!=='yes')throw new GreenApiException('incoming');
    return ['ok'=>true,'phone_messages'=>($settings['outgoingMessageWebhook']??'')==='yes'];
}
function ga_schema(PDO $db): void {
    if(cp_is_mysql($db)){cp_mysql_ready($db);return;}
    $db->exec("CREATE TABLE IF NOT EXISTS ga_runtime (clave TEXT PRIMARY KEY, valor TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS ga_outbox (id TEXT PRIMARY KEY REFERENCES cp_consultas(id),chat TEXT NOT NULL,texto TEXT NOT NULL,
        instancia TEXT NOT NULL,creado INTEGER NOT NULL,estado TEXT NOT NULL,intentos INTEGER NOT NULL DEFAULT 0,
        intentar_despues INTEGER NOT NULL DEFAULT 0,error TEXT NOT NULL DEFAULT '',id_message TEXT NOT NULL DEFAULT '');
        CREATE INDEX IF NOT EXISTS ga_outbox_estado ON ga_outbox(estado,intentar_despues);");
    $columns=array_column($db->query('PRAGMA table_info(ga_outbox)')->fetchAll(),'name');
    if(!in_array('source_group',$columns,true)||!in_array('group_version',$columns,true)||!in_array('grafica',$columns,true)){
        cp_begin($db);
        try{
            $columns=array_column($db->query('PRAGMA table_info(ga_outbox)')->fetchAll(),'name');
            if(!in_array('source_group',$columns,true))$db->exec("ALTER TABLE ga_outbox ADD COLUMN source_group TEXT NOT NULL DEFAULT ''");
            if(!in_array('group_version',$columns,true))$db->exec('ALTER TABLE ga_outbox ADD COLUMN group_version INTEGER NOT NULL DEFAULT 0');
            if(!in_array('grafica',$columns,true))$db->exec('ALTER TABLE ga_outbox ADD COLUMN grafica TEXT NULL');
            cp_commit($db);
        }catch(Throwable $e){cp_rollback($db);throw $e;}
    }
}
function ga_discover_groups(PDO $db,array $cfg,?callable $call=null): int {
    $call=$call??'ga_request';$chats=$call($cfg,'getChats');
    if(!is_array($chats)||!array_is_list($chats)||count($chats)>10000)throw new GreenApiException('protocol');
    $groups=[];
    foreach($chats as $chat){
        if(!is_array($chat)||!is_string($chat['id']??null))throw new GreenApiException('protocol');
        if(($chat['type']??'')!=='group'||!cp_group_id($chat['id']))continue;
        $name=is_string($chat['name']??null)?$chat['name']:'';
        $groups[$chat['id']]=['id'=>$chat['id'],'name'=>$name];
    }
    cp_group_discover($db,array_values($groups));
    ga_runtime($db,'groups_sync',['updated'=>time(),'count'=>count($groups),'instance'=>$cfg['instance_id']]);
    return count($groups);
}
function ga_runtime(PDO $db,string $key,?array $value=null): array {
    if($value!==null)cp_upsert($db,'ga_runtime',['clave'=>$key,'valor'=>json_encode($value,JSON_THROW_ON_ERROR)],['clave'],['valor']);
    $raw=cp_q($db,'SELECT valor FROM ga_runtime WHERE clave=?',[$key])->fetchColumn();return $raw?json_decode($raw,true,16,JSON_THROW_ON_ERROR):[];
}
function ga_heartbeat(PDO $db,string $state,string $error=''): void {
    ga_runtime($db,'worker',['updated'=>time(),'state'=>$state,'error'=>$error,'pid'=>getmypid(),'owner'=>ga_owner(),'version'=>GA_VERSION]);
}
function ga_healthy(PDO $db): bool {
    $worker=ga_runtime($db,'worker');return ($worker['updated']??0)>time()-90&&($worker['owner']??'')===ga_owner()&&($worker['version']??'')===GA_VERSION;
}
function ga_event(PDO $db,array $body,array $cfg,array $settings): ?array {
    if(!$settings['enabled']||$settings['provider']!=='green')return null;
    if((string)($body['instanceData']['idInstance']??'')!==$cfg['instance_id'])return null;
    $type=$body['typeWebhook']??'';
    if(!in_array($type,['incomingMessageReceived','outgoingMessageReceived'],true))return null;
    $sender=$body['senderData']??[];$message=$body['messageData']??[];
    if(!is_array($sender)||!is_array($message))return null;
    $chat=$sender['chatId']??'';$id=$body['idMessage']??'';$timestamp=$body['timestamp']??0;
    if(!is_string($chat)||!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$id)||!is_numeric($timestamp))return null;
    $timestamp=(int)$timestamp;if($timestamp<$settings['since']||$timestamp>time()+120)return null;
    // Purchases operate exclusively in explicitly authorized WhatsApp groups.
    if(!cp_group_id($chat))return null;
    $group=true;$source=$chat;$permissions=cp_group($db,$source);
    if(!$permissions||!$permissions['autorizado']||(!$permissions['captura']&&!$permissions['respuestas']))return null;
    $author=$sender['sender']??($type==='outgoingMessageReceived'?($body['instanceData']['wid']??''):$chat);
    if(!is_string($author)||!preg_match('/^\d+@(?:c\.us|s\.whatsapp\.net|lid)$/D',$author))return null;
    $text=match($message['typeMessage']??''){
        'textMessage'=>$message['textMessageData']['textMessage']??'',
        'extendedTextMessage','quotedMessage'=>$message['extendedTextMessageData']['text']??'',
        default=>''
    };
    if(!is_string($text)||trim($text)===''||mb_strlen($text)>16000)return null;
    if($type==='outgoingMessageReceived'&&(str_starts_with(trim($text),'*Asistente de compras*')||
        cp_q($db,'SELECT 1 FROM ga_outbox WHERE id_message=? AND id_message<>\'\' LIMIT 1',[$id])->fetchColumn()))return null;
    $name=$sender['senderName']??'';
    return ['id'=>hash('sha256',$cfg['message_namespace'].'|'.$chat.'|'.$id),'group_id'=>$source,
        'author'=>$author,'name'=>is_string($name)?mb_substr($name,0,120):'','text'=>trim($text),'timestamp'=>$timestamp,
        'remote'=>$chat,'group'=>$group,'type'=>'texto','permissions'=>$permissions];
}
function ga_process(PDO $db,array $body,array $cfg,array $settings): array {
    if($settings['enabled']&&$settings['provider']==='green'&&ga_quota_record($db,$body,$cfg))return ['status'=>'quota'];
    $event=ga_event($db,$body,$cfg,$settings);if(!$event)return ['status'=>'ignored'];
    ga_quota_received($db,$cfg,$event['remote']);
    return cp_queue_event($db,$event,$cfg,$settings);
}
// Shared purchasing logic: both transports keep the same group scope and chart snapshots.
function cp_queue_event(PDO $db,array $event,array $cfg,array $settings): array {
    cp_upsert($db,'cp_control',['id'=>1,'ultimo_evento'=>time()],['id'],['ultimo_evento']);
    if($event['group'])cp_q($db,'UPDATE cp_grupos SET ultimo_evento=? WHERE id=?',[time(),$event['group_id']]);
    $permissions=$event['permissions'];
    $question=cp_query_text($event['text'],$event['group']);
    if($question===null){
        if(!$permissions['captura']||$event['timestamp']<$permissions['captura_desde'])return ['status'=>'capture_skipped'];
        return cp_store($db,$event);
    }
    if(!$settings['replies']||!$permissions['respuestas']||$event['timestamp']<max((int)($settings['green_since']??0),(int)$permissions['respuestas_desde'])||$event['timestamp']<time()-900)return ['status'=>'query_skipped'];
    $settings['group_id']=$event['group_id'];$settings['group_name']=$permissions['nombre'];
    cp_begin($db);
    try{
        if(cp_q($db,'SELECT 1 FROM cp_consultas WHERE id=?',[$event['id']])->fetchColumn()){cp_commit($db);return ['status'=>'duplicate'];}
        $status=(int)cp_q($db,'SELECT COUNT(*) FROM cp_consultas WHERE creado>?',[time()-60])->fetchColumn()>=8?'rate_limited':'pending';
        cp_q($db,'INSERT INTO cp_consultas VALUES(?,?,?)',[$event['id'],time(),$status]);
        if($status==='pending'){
            $reply=cpg_requested($question)?cpg_reply($db,$question,$settings):['text'=>cp_answer($db,$question,$settings),'chart'=>null];
            cp_q($db,'INSERT INTO ga_outbox(id,chat,texto,instancia,creado,estado,source_group,group_version,grafica) VALUES(?,?,?,?,?,?,?,?,?)',[
                $event['id'],$event['remote'],"*Asistente de compras*\n\n".$reply['text'],$cfg['instance_id'],time(),'pending',$event['group_id'],$permissions['revision'],
                $reply['chart']===null?null:json_encode($reply['chart'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        }
        cp_commit($db);return ['status'=>$status];
    }catch(Throwable $e){cp_rollback($db);throw $e;}
}
function ga_poll_once(PDO $db,array $cfg,?callable $call=null): array {
    $call=$call??'ga_request';$settings=cp_settings($db);
    if($settings['provider']!=='green'||!$settings['enabled'])return ['status'=>'paused'];
    $notification=$call($cfg,'receiveNotification');if($notification===null)return ['status'=>'empty'];
    if(!is_array($notification)||!is_array($notification['body']??null)||!preg_match('/^\d{1,20}$/D',(string)($notification['receiptId']??'')))throw new GreenApiException('protocol');
    // The operator may pause or switch connection while the long poll is waiting.
    $settings=cp_settings($db);if($settings['provider']!=='green'||!$settings['enabled'])return ['status'=>'paused'];
    $result=ga_process($db,$notification['body'],$cfg,$settings);
    // Storage and outbox commit precede acknowledgment. A lost ack is safe to replay.
    $ack=$call($cfg,'deleteNotification',null,(string)$notification['receiptId']);
    if(!is_array($ack)||!is_bool($ack['result']??null))throw new GreenApiException('protocol');
    ga_runtime($db,'last_event',['updated'=>time(),'result'=>$result['status']]);return $result;
}
function ga_outbox_status(PDO $db,string $id,string $state,string $error='',string $messageId='',int $retryAt=0): void {
    cp_begin($db);
    try{
        cp_q($db,'UPDATE ga_outbox SET estado=?,error=?,id_message=?,intentar_despues=? WHERE id=?',[$state,$error,$messageId,$retryAt,$id]);
        cp_q($db,'UPDATE cp_consultas SET estado=? WHERE id=?',[$state,$id]);cp_commit($db);
    }catch(Throwable $e){cp_rollback($db);throw $e;}
}
function ga_recover(PDO $db): void {
    foreach(cp_q($db,"SELECT id FROM ga_outbox WHERE estado='sending'")->fetchAll() as $row)ga_outbox_status($db,$row['id'],'uncertain','uncertain');
}
function ga_send_one(PDO $db,array $cfg,?callable $call=null,string $provider='green'): string {
    $call=$call??'ga_request';$settings=cp_settings($db);
    if(!in_array($provider,['green','evolution'],true)||$settings['provider']!==$provider||!$settings['enabled'])return 'paused';
    $row=cp_q($db,"SELECT * FROM ga_outbox WHERE estado='pending' AND intentar_despues<=? ORDER BY creado,id LIMIT 1",[time()])->fetch();
    if(!$row)return 'empty';
    if(!cp_group_id($row['chat'])){ga_outbox_status($db,$row['id'],'cancelled');return 'cancelled';}
    $source=$row['chat'];
    $permissions=cp_group($db,$source);
    if(!$settings['replies']||$row['creado']<time()-900||$row['instancia']!==$cfg['instance_id']||
        !$permissions||!$permissions['autorizado']||!$permissions['respuestas']||
        $row['source_group']!==$source||(int)$row['group_version']!==(int)$permissions['revision']){ga_outbox_status($db,$row['id'],'cancelled');return 'cancelled';}
    $method='sendMessage';$payload=['chatId'=>$row['chat'],'message'=>$row['texto']];
    if(!empty($row['grafica'])){
        // Render the committed data snapshot before changing state or making any external request.
        try{
            $chart=json_decode($row['grafica'],true,32,JSON_THROW_ON_ERROR);
            $png=cpg_png($chart);$method='sendFileByUpload';
            $payload=['chatId'=>$row['chat'],'caption'=>$row['texto'],'file'=>new CURLStringFile($png,'grafica-precios.png','image/png')];
        }catch(Throwable $e){ga_outbox_status($db,$row['id'],'failed','chart');return 'failed';}
    }
    ga_outbox_status($db,$row['id'],'sending');cp_q($db,'UPDATE ga_outbox SET intentos=intentos+1 WHERE id=?',[$row['id']]);
    try{
        $sent=$call($cfg,$method,$payload);
        if(!is_array($sent)||!is_string($sent['idMessage']??null)||!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$sent['idMessage']))throw new GreenApiException('protocol');
        ga_outbox_status($db,$row['id'],'queued','',$sent['idMessage']);return 'queued';
    }catch(GreenApiException $e){
        $retry=$e->retrySafe&&(int)$row['intentos']<4;
        $state=$retry?'pending':(in_array($e->kind,['credentials','request','limited','quota'],true)?'failed':'uncertain');
        ga_outbox_status($db,$row['id'],$state,$e->kind,'',$retry?time()+min(300,15*(2**(int)$row['intentos'])):0);return $state;
    }catch(Throwable $e){
        ga_outbox_status($db,$row['id'],'uncertain','uncertain');throw $e;
    }
}
function ga_activate(PDO $db,array $cfg,string $actor,?callable $call=null): array {
    if(!ga_healthy($db))throw new InvalidArgumentException('El receptor automático no está disponible en este equipo. Inicia la tarea SistemaGestion-GreenAPI y actualiza esta página.');
    $probe=ga_probe($cfg,$call);$cfg['owner']=ga_owner();ga_save_config($cfg);
    $settings=cp_settings($db);
    if($settings['provider']!=='green'||!$settings['enabled'])$settings['green_since']=time();
    $settings['provider']='green';$settings['enabled']=true;cp_save_settings($db,$settings,$actor);
    ga_runtime($db,'verified',['updated'=>time(),'fingerprint'=>ga_fingerprint($cfg)]);return $probe;
}
