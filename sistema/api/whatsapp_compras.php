<?php
declare(strict_types=1);
require_once __DIR__.'/whatsapp_lib.php';
require_once dirname(__DIR__).'/includes/compras_bot.php';

function cp_event(array $payload,array $cfg,array $settings): ?array {
    if(!$settings['enabled']||($payload['instance']??'')!==$cfg['instance'])return null;
    if(strtolower(str_replace('_','.',(string)($payload['event']??'')))!=='messages.upsert')return null;
    $data=$payload['data']??[];$key=$data['key']??[];
    if(!is_array($data)||!is_array($key)||!is_bool($key['fromMe']??null))return null;
    $remote=$key['remoteJid']??'';$id=$key['id']??'';$timestamp=$data['messageTimestamp']??0;
    if(is_array($timestamp))$timestamp=$timestamp['low']??0;
    if(!is_string($remote)||!is_string($id)||!preg_match('/^[a-zA-Z0-9_\-]{1,200}$/D',$id)||!is_numeric($timestamp))return null;
    $timestamp=(int)$timestamp;
    if($timestamp<(int)$settings['since']||$timestamp>time()+120)return null;
    $isGroup=cp_group_id($remote);
    if(!$isGroup||$remote!==$settings['group_id'])return null;
    $author=$isGroup?($key['participantAlt']??$key['participant']??$data['participant']??''):($key['remoteJidAlt']??$remote);
    if($key['fromMe']&&$isGroup&&$author===''){
        $owner=wa_phone(is_string($payload['sender']??null)?$payload['sender']:'');
        if($owner!=='')$author=$owner.'@s.whatsapp.net';
    }
    if(!is_string($author)||!preg_match('/^\d+@(?:s\.whatsapp\.net|lid)$/D',$author))return null;
    $message=$data['message']??[];
    if(!is_array($message))return null;
    if(isset($message['ephemeralMessage']['message']))$message=$message['ephemeralMessage']['message'];
    $text=$message['conversation']??$message['extendedTextMessage']['text']??'';
    if(!is_string($text)||trim($text)===''||mb_strlen($text)>16000)return null;
    if($key['fromMe']&&wa_automated_echo($cfg,$remote,$id,$text))return null;
    $name=$data['pushName']??'';
    return ['id'=>hash('sha256',$cfg['instance'].'|'.$remote.'|'.$id),'group_id'=>$settings['group_id'],
        'author'=>$author,'name'=>is_string($name)?mb_substr($name,0,120):'','text'=>trim($text),
        'timestamp'=>$timestamp,'remote'=>$isGroup||wa_phone($remote)?$remote:$author,'group'=>$isGroup,'type'=>'texto'];
}
function wa_compras_process(array $payload,array $cfg,bool $dry=false,array $hooks=[]): array {
    $db=$hooks['db']??cp_db();$settings=cp_settings($db,$cfg);
    if($settings['provider']!=='evolution')return ['ok'=>true,'status'=>'provider_inactive'];
    $event=cp_event($payload,$cfg,$settings);
    if(!$event)return ['ok'=>true,'status'=>'ignored'];
    $permissions=cp_group($db,$event['group_id']);
    if(!$permissions||!$permissions['autorizado']||(!$permissions['captura']&&!$permissions['respuestas']))
        return ['ok'=>true,'status'=>'ignored'];
    cp_upsert($db,'cp_control',['id'=>1,'ultimo_evento'=>time()],['id'],['ultimo_evento']);
    $question=cp_query_text($event['text'],$event['group']);
    if($question===null){
        if(!$permissions['captura']||$event['timestamp']<$permissions['captura_desde'])return ['ok'=>true,'status'=>'capture_skipped'];
        return cp_store($db,$event);
    }
    if(!$settings['replies']||!$permissions['respuestas']||$event['timestamp']<$permissions['respuestas_desde'])
        return ['ok'=>true,'status'=>'replies_disabled'];
    cp_begin($db);
    try {
        if(cp_q($db,'SELECT 1 FROM cp_consultas WHERE id=?',[$event['id']])->fetchColumn()){
            cp_commit($db);return ['ok'=>true,'status'=>'duplicate'];
        }
        // Capture is never rate limited. Only explicit answers are limited.
        if((int)cp_q($db,'SELECT COUNT(*) FROM cp_consultas WHERE creado>?',[time()-60])->fetchColumn()>=8){
            cp_commit($db);return ['ok'=>true,'status'=>'rate_limited'];
        }
        cp_q($db,'INSERT INTO cp_consultas VALUES(?,?,?)',[$event['id'],time(),'processing']);cp_commit($db);
    }catch(Throwable $e){cp_rollback($db);throw $e;}
    $reply="*Asistente de compras*\n\n".cp_answer($db,$question,$settings);
    $status=$dry?'preview':'answered';
    try{
        $current=cp_settings($db,$cfg);$currentGroup=cp_group($db,$event['group_id']);
        if(!$current['enabled']||$current['provider']!=='evolution'||!$current['replies']||
            !$currentGroup||!$currentGroup['autorizado']||!$currentGroup['respuestas']||
            (int)$currentGroup['revision']!==(int)$permissions['revision']){
            cp_q($db,'UPDATE cp_consultas SET estado=? WHERE id=?',['cancelled',$event['id']]);
            return ['ok'=>true,'status'=>'cancelled'];
        }
        if(!$dry){
            if(isset($hooks['send']))$hooks['send']($event['remote'],['kind'=>'text','text'=>$reply]);
            else wa_send($cfg,$event['remote'],['kind'=>'text','text'=>$reply]);
        }
    }catch(Throwable $e){$status='send_error';}
    cp_q($db,'UPDATE cp_consultas SET estado=? WHERE id=?',[$status,$event['id']]);
    return ['ok'=>$status!=='send_error','status'=>$status,'kind'=>'text']+($dry?['preview'=>$reply]:[]);
}
