<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/documents.php';
require_once __DIR__.'/whatsapp_conversacion.php';
require_once __DIR__.'/whatsapp_ia.php';

function wa_config(): array {
    return sg_whatsapp_config();
}
function wa_settings(array $cfg): array {
    return json_decode((string)file_get_contents($cfg['storage'].'/settings.json'), true, 32, JSON_THROW_ON_ERROR);
}
function wa_phone(string $value): string {
    if (str_contains($value,'@')) {
        if (!preg_match('/^(\d{10,15})@s\.whatsapp\.net$/D',$value,$m)) return '';
        $value=$m[1];
    } else {
        if (!preg_match('/^\+?[\d\s()\-]{10,25}$/D',$value)) return '';
        $value=preg_replace('/\D/','',$value);
    }
    if (!preg_match('/^\d{10,15}$/D',$value)) return '';
    if (preg_match('/^521(\d{10})$/D',$value,$m)) $value='52'.$m[1];
    return $value;
}
function wa_documents(array $cfg,array $settings): array {
    $root=realpath($cfg['documents']); $docs=[];
    if (!$root) return [];
    foreach ($settings['allowed_documents'] ?? [] as $name) {
        if (!is_string($name) || preg_match('/[\\\\\/\x00-\x1f]/',$name) || !str_ends_with($name,'.txt')) continue;
        $path=realpath($root.'/'.$name);
        if (!$path || !is_file($path) || strcasecmp(dirname($path),$root)!==0) continue;
        $version=sg_current($name);if(!$version)continue;
        $docs[$name]=$version['text_path'];
    }
    uksort($docs,'strnatcasecmp'); return $docs;
}
function wa_json_request(string $url,?array $payload=null,array $headers=[],int $timeout=15): array {
    $ch=curl_init($url);
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>$timeout,CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json'],$headers)];
    if ($payload!==null) { $options[CURLOPT_POST]=true; $options[CURLOPT_POSTFIELDS]=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); }
    curl_setopt_array($ch,$options); $raw=curl_exec($ch); $status=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw===false || $status<200 || $status>=300) throw new RuntimeException('servicio_no_disponible');
    $data=json_decode($raw,true); return is_array($data)?$data:[];
}
function wa_db(array $cfg): PDO {
    $platform=sg_platform_config();
    if(($platform['platform_driver']??'sqlite')==='mysql'){$db=sg_platform_connect($platform);sg_platform_ready($db);return $db;}
    if(($platform['platform_driver']??'sqlite')!=='sqlite')throw new RuntimeException('Motor del agente no válido.');
    $db=new PDO('sqlite:'.$cfg['storage'].'/estado.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec('CREATE TABLE IF NOT EXISTS eventos (id TEXT PRIMARY KEY, persona TEXT NOT NULL, estado TEXT NOT NULL, creado INTEGER NOT NULL, terminado INTEGER, caracteres INTEGER DEFAULT 0)');
    $db->exec('CREATE INDEX IF NOT EXISTS eventos_persona_fecha ON eventos(persona,creado)');
    $db->exec('CREATE TABLE IF NOT EXISTS sesiones (id TEXT PRIMARY KEY, documento TEXT NOT NULL, actualizado INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS salidas (id TEXT PRIMARY KEY, chat TEXT NOT NULL, mensaje TEXT NOT NULL DEFAULT "", huella TEXT NOT NULL, creado INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS salidas_chat_fecha ON salidas(chat,creado)');
    $db->exec('CREATE TABLE IF NOT EXISTS conversaciones_bot (id TEXT PRIMARY KEY, datos TEXT NOT NULL, actualizado INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS identidades_bot (jid TEXT PRIMARY KEY, actualizado INTEGER NOT NULL)');
    return $db;
}
function wa_reply_fingerprint(string $destination,string $text): string {
    return hash('sha256',$destination.'|'.trim(str_replace("\r\n","\n",$text)));
}
function wa_register_outgoing(array $cfg,string $destination,string $text): string {
    $id=bin2hex(random_bytes(16));
    sg_wa_prepare(wa_db($cfg),'INSERT INTO salidas(id,chat,huella,creado) VALUES(?,?,?,?)')->execute([$id,hash('sha256',$destination),wa_reply_fingerprint($destination,$text),time()]);
    return $id;
}
function wa_automated_echo(array $cfg,string $destination,string $messageId,string $text): bool {
    try {
        $query=sg_wa_prepare(wa_db($cfg),'SELECT COUNT(*) FROM salidas WHERE chat=? AND (mensaje=? OR (huella=? AND creado>=?))');
        $query->execute([hash('sha256',$destination),hash('sha256',$messageId),wa_reply_fingerprint($destination,$text),time()-600]);
        return (int)$query->fetchColumn()>0;
    } catch (Throwable $error) { return true; }
}
function wa_event(array $payload,array $cfg,array $settings): ?array {
    if (!($settings['enabled'] ?? false)) return null;
    if (strtolower(str_replace('_','.',(string)($payload['event'] ?? '')))!=='messages.upsert' || ($payload['instance'] ?? '')!==$cfg['instance']) return null;
    $data=$payload['data'] ?? []; $key=$data['key'] ?? [];
    if (!is_array($data) || !is_array($key) || !is_bool($key['fromMe'] ?? null)) return null;
    $fromMe=$key['fromMe'];
    $id=$key['id'] ?? ''; $remote=$key['remoteJid'] ?? '';
    if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_\-]{1,200}$/D',$id) || !is_string($remote)) return null;
    $timestamp=$data['messageTimestamp'] ?? 0;
    if (is_array($timestamp)) $timestamp=$timestamp['low'] ?? 0;
    if (!is_numeric($timestamp) || (float)$timestamp<time()-300 || (float)$timestamp>time()+120) return null;
    $isGroup=str_ends_with($remote,'@g.us');
    if ($fromMe && !$isGroup) return null;
    if ($isGroup) {
        if (!($settings['allow_test_group'] ?? false) || $remote!==$cfg['test_group']['id']) return null;
        $phone=wa_phone((string)($key['participantAlt'] ?? '')) ?: wa_phone((string)($key['participant'] ?? '')) ?: wa_phone((string)($data['participant'] ?? ''));
        if ($fromMe) {
            $owner=wa_phone((string)($payload['sender'] ?? ''));
            if ($owner!=='' && $phone!=='' && $owner!==$phone) return null;
            $phone=$owner ?: $phone;
        }
    } else {
        $phone=wa_phone((string)($key['remoteJidAlt'] ?? '')) ?: wa_phone($remote);
        if (!$phone || (!str_ends_with($remote,'@s.whatsapp.net') && !preg_match('/^\d+@lid$/D',$remote))) return null;
    }
    $allowed=array_map('wa_phone',$settings['allowed_numbers'] ?? []);
    if (!$phone || !in_array($phone,$allowed,true)) return null;
    $message=$data['message'] ?? []; if (!is_array($message)) return null;
    for ($i=0;$i<3;$i++) {
        $wrapped=$message['ephemeralMessage']['message'] ?? $message['viewOnceMessage']['message'] ?? $message['viewOnceMessageV2']['message'] ?? null;
        if (!is_array($wrapped)) break; $message=$wrapped;
    }
    $text=$message['conversation'] ?? $message['extendedTextMessage']['text'] ?? '';
    if (!is_string($text)) return null;
    $text=trim($text);
    if ($text==='') return null;
    if ($fromMe) wa_remember_bot_jids($cfg,$payload);
    if ($fromMe && wa_automated_echo($cfg,$remote,$id,$text)) return null;
    if ($isGroup) {
        $mode=wa_group_mode($settings);
        if ($mode==='commands' && !preg_match('/^\/(ia|ayuda|documentos|documento|resumen|reporte)(?:\s|$)/iu',$text)) return null;
        if ($mode==='addressed') {
            $addressed=wa_addressed_text($cfg,$payload,$message,$remote,$text);
            if ($addressed===null) return null;
            $text=$addressed;
        }
    }
    if (mb_strlen($text)>2000) $text='/mensaje_demasiado_largo';
    if (preg_match('/^\/ia(?:\s|$)/iu',$text)) $text=trim(mb_substr($text,3));
    $destination=$isGroup?$remote:(wa_phone($remote)?$remote:(string)$key['remoteJidAlt']);
    return ['id'=>hash('sha256',$cfg['instance'].'|'.$id),'phone'=>$phone,'remote'=>$destination,'group'=>$isGroup,'text'=>$text,'session'=>hash('sha256',$cfg['instance'].'|'.$remote.'|'.$phone)];
}
function wa_menu(): string {
    return "Puedo conversar, ayudarte a redactar y consultar información pública, además de resumir documentos autorizados y preparar sus reportes. Háblame con tus propias palabras.\n\n• Busca proveedores de tarimas industriales en Guadalajara.\n• Explícame qué es HACCP.\n• Ayúdame a redactar una solicitud de cotización.\n• Resume DF Almacén.\n• Envíame el reporte de DF Molienda.\n\nEn el grupo empieza con Asistente, mencióname o responde a uno de mis mensajes. Cada persona tiene su propio contexto durante 24 horas. Para cambiar de tema: Asistente, nueva conversación.\n\nLas búsquedas utilizan solo términos públicos generales. Si hace falta, indica: Asistente, búsqueda pública: producto tema ciudad. No incluyas datos internos. Puedes pedir una respuesta sin internet. Las fotografías se analizan desde la página del sistema.";
}
function wa_context(array $cfg,array $docs,string $question): array {
    $allowed=array_map(fn($name)=>substr($name,0,-4),array_keys($docs)); $pieces=[]; $sources=[];
    try {
        $vector=wa_json_request($cfg['embedding_url'],['model'=>$cfg['embedding_model'],'prompt'=>mb_substr($question,0,2000)],[],15)['embedding'] ?? [];
        if (!$vector) throw new RuntimeException('sin_embedding');
        $base=$cfg['chroma_url'].'/api/v2/tenants/default_tenant/databases/default_database/collections';
        $collection=wa_json_request($base.'/documentos',null,[],3);
        if (empty($collection['id'])) throw new RuntimeException('sin_indice');
        $versions=sg_current_version_ids($allowed);if(!$versions)throw new RuntimeException('sin_versiones');
        $where=['version_id'=>['$in'=>$versions]];
        $found=wa_json_request($base.'/'.rawurlencode($collection['id']).'/query',['query_embeddings'=>[$vector],'n_results'=>5,'where'=>$where,'include'=>['documents','metadatas']],[],12);
        foreach ($found['documents'][0] ?? [] as $i=>$piece) {
            $source=$found['metadatas'][0][$i]['nombre'] ?? '';
            if (!is_string($piece) || !in_array($source,$allowed,true) || !in_array($found['metadatas'][0][$i]['version_id']??'', $versions,true)) continue;
            $pieces[]='Archivo: '.$source."\n".mb_substr($piece,0,3000); $sources[$source]=true;
        }
    } catch (Throwable $error) { /* La lectura local de documentos autorizados es el respaldo. */ }
    $partial=false;
    if (!$pieces) {
        $words=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower($question),-1,PREG_SPLIT_NO_EMPTY); $ranked=[];
        foreach ($docs as $name=>$path) {
            $raw=(string)file_get_contents($path); $lower=mb_strtolower($raw); $score=0;
            foreach (array_unique($words) as $word) if (mb_strlen($word)>=3) $score+=mb_substr_count($lower,$word);
            $ranked[]=['name'=>$name,'raw'=>$raw,'score'=>$score];
        }
        usort($ranked,fn($a,$b)=>$b['score']<=>$a['score']);
        foreach (array_slice($ranked,0,2) as $file) {
            $name=substr($file['name'],0,-4); $pieces[]='Archivo: '.$name."\n".mb_substr($file['raw'],0,6500); $sources[$name]=true;
            if (mb_strlen($file['raw'])>6500) $partial=true;
        }
        if (count($docs)>2) $partial=true;
    }
    return ['text'=>mb_substr(implode("\n\n",$pieces),0,14000),'sources'=>array_keys($sources),'partial'=>$partial];
}
function wa_answer(array $cfg,array $docs,string $question,bool $summary=false,array $history=[]): string {
    return wa_flexible_answer($cfg,$docs,$question,$summary,$history);
}
function wa_report(array $cfg,string $name,string $textPath): array {
    require_once __DIR__.'/reportes_lib.php';
    $original=substr($name,0,-4); $source=$textPath; $filename=$name; $fallback=true;
    $version=sg_current($name);
    if ($version && is_file($version['original_path']) && in_array(strtolower(pathinfo($original,PATHINFO_EXTENSION)),['pdf','docx','xlsx','csv','txt'],true)) {
        $source=$version['original_path']; $filename=$original; $fallback=false;
    }
    if ($fallback && in_array(strtolower(pathinfo($original,PATHINFO_EXTENSION)),['pdf','docx','xlsx','csv','txt'],true)) {
        foreach ([$cfg['documents'].'/uploads/'.$original,dirname(__DIR__).'/documentos/uploads/'.$original] as $path) if (is_file($path)) {
            $real=realpath($path); $expected=realpath(dirname($path));
            if ($real && strcasecmp(dirname($real),$expected)===0) { $source=$real; $filename=$original; $fallback=false; break; }
        }
    }
    $report=reportes_engine(['action'=>'parse','path'=>$source,'filename'=>$filename])['report'];
    $report['created']=(new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City')))->format('Y-m-d H:i');
    if ($fallback) $report['warnings'][]='No se encontró un original compatible: este reporte utiliza el texto guardado.';
    reportes_summary($report,false);
    $dir=$cfg['storage'].'/reportes'; if (!is_dir($dir)) mkdir($dir,0700,true);
    $path=$dir.'/'.bin2hex(random_bytes(16)).'.pdf';
    reportes_engine(['action'=>'pdf','report'=>$report,'output'=>$path]);
    if (filesize($path)>8*1024*1024) throw new RuntimeException('reporte_demasiado_grande');
    return ['path'=>$path,'filename'=>'reporte-whatsapp.pdf','caption'=>'Reporte de '.$original.'. Datos y gráficas generados desde el documento; revisa las advertencias del PDF.'];
}
function wa_send(array $cfg,string $destination,array $reply): void {
    if ($reply['kind']==='document') {
        $payload=['number'=>$destination,'mediatype'=>'document','mimetype'=>'application/pdf','fileName'=>$reply['filename'],'caption'=>$reply['caption'],'media'=>base64_encode((string)file_get_contents($reply['path']))];
        $route='sendMedia';
    } else { $payload=['number'=>$destination,'text'=>$reply['text']]; $route='sendText'; }
    $outgoing=wa_register_outgoing($cfg,$destination,$reply['text'] ?? $reply['caption'] ?? '');
    $response=wa_json_request($cfg['evolution_url'].'/message/'.$route.'/'.rawurlencode($cfg['instance']),$payload,['apikey: '.$cfg['evolution_key']],30);
    $sentId=$response['key']['id'] ?? '';
    if (is_string($sentId) && $sentId!=='') sg_wa_prepare(wa_db($cfg),'UPDATE salidas SET mensaje=? WHERE id=?')->execute([hash('sha256',$sentId),$outgoing]);
}
function wa_process(array $payload,array $cfg,bool $dry=false,array $hooks=[]): array {
    $settings=wa_settings($cfg); $event=wa_event($payload,$cfg,$settings);
    if (!$event) return ['ok'=>true,'status'=>'ignored'];
    $db=wa_db($cfg); $person=hash('sha256',$event['phone']); $now=time();
    sg_platform_begin($db);
    try {
        $exists=sg_wa_prepare($db,'SELECT id FROM eventos WHERE id=?'); $exists->execute([$event['id']]);
        $alreadyProcessed=$exists->fetchColumn(); $exists->closeCursor();
        if ($alreadyProcessed) { sg_platform_commit($db); return ['ok'=>true,'status'=>'duplicate']; }
        $count=sg_wa_prepare($db,'SELECT COUNT(*) FROM eventos WHERE persona=? AND creado>=?'); $count->execute([$person,$now-60]);
        $recentCount=(int)$count->fetchColumn(); $count->closeCursor();
        if ($recentCount>=6) { sg_platform_commit($db); return ['ok'=>true,'status'=>'rate_limited']; }
        sg_wa_prepare($db,'INSERT INTO eventos(id,persona,estado,creado) VALUES(?,?,?,?)')->execute([$event['id'],$person,'processing',$now]); sg_platform_commit($db);
    } catch (Throwable $error) { sg_platform_rollback($db); throw $error; }
    $reply=['kind'=>'text','text'=>'']; $status='answered';
    try {
        $docs=wa_documents($cfg,$settings); $names=array_keys($docs); $text=$event['text'];
        $session=sg_wa_prepare($db,'SELECT documento FROM sesiones WHERE id=? AND actualizado>?'); $session->execute([$event['session'],$now-86400]);
        $selected=$session->fetchColumn() ?: ''; $session->closeCursor(); if (!isset($docs[$selected])) $selected='';
        $memory=wa_conversation($db,$event['session'],$docs);
        $route=wa_natural_intent($text,$docs,$selected,$memory['pending']);
        $intent=$route['intent']; $matches=$route['matches']; $scope=[]; $remember=false; $rememberKind='documental'; $question=$route['question'];
        if(wa_general_query($text,$route,$memory,$selected))$intent='general';
        if ($intent==='help') $reply['text']=wa_menu();
        elseif ($intent==='thanks') $reply['text']='Con gusto. ¿Qué más necesitas? Puedes seguir con el tema o comenzar una nueva conversación.';
        elseif ($intent==='too_long') $reply['text']='Escribe una consulta de hasta 2,000 caracteres para poder procesarla.';
        elseif ($intent==='unknown') $reply['text']='Puedes decirme lo que necesitas con tus propias palabras, por ejemplo: Asistente, ¿qué documentos tienes disponibles?';
        elseif ($intent==='reset' || $intent==='all') {
            sg_wa_prepare($db,'DELETE FROM sesiones WHERE id=?')->execute([$event['session']]);
            $memory=['turns'=>[],'pending'=>[],'scope'=>$intent==='all'?$names:[],'mode'=>$intent==='all'?'documents':'general'];
            $reply['text']=$intent==='reset'?'Comenzamos una nueva conversación. ¿Qué necesitas consultar?':'Consultaré los documentos autorizados. ¿Qué necesitas saber?';
        } elseif ($intent==='list') {
            $lines=[]; foreach (array_slice($names,0,30) as $i=>$name) $lines[]=($i+1).'. '.substr($name,0,-4);
            $reply['text']=$lines?"Estos son los documentos autorizados:\n\n".implode("\n",$lines)."\n\nDime el nombre o el número del archivo que quieres consultar, resumir o convertir en reporte. En el grupo comienza con Asistente o responde a este mensaje.":'No hay documentos autorizados disponibles.';
            $memory['pending']=['intent'=>'select','candidates'=>array_slice($names,0,30)];
        } elseif($intent==='general') {
            $generalHistory=array_values(array_filter($memory['turns'],fn($turn)=>($turn['kind'] ?? 'documental')==='general'));
            $reply['text']=isset($hooks['answer'])?$hooks['answer']([],$question,false,$generalHistory):wa_answer($cfg,[],$question,false,$generalHistory);
            $memory['mode']='general';$memory['scope']=[];$memory['pending']=[];$remember=true;$rememberKind='general';
        } elseif (!$docs) $reply['text']='No hay documentos autorizados disponibles. Solicita al administrador que revise el acceso.';
        elseif (in_array($intent,['select','summary','report'],true)) {
            if (!$matches && !$route['explicit'] && count($docs)===1) $matches=$names;
            if (count($matches)!==1) {
                $choices=$matches ?: $names; $reply['text']=($route['explicit'] && !$matches?"No encuentro un archivo autorizado con ese nombre o número.\n\n":'').wa_clarification($choices,$intent);
                $memory['pending']=['intent'=>$intent,'candidates'=>array_slice($choices,0,30)];
            } else {
                $name=$matches[0]; $scope=[$name=>$docs[$name]];
                if ($selected!==$name) $memory['turns']=[];
                $memory['scope']=[$name];$memory['mode']='documents';
                sg_wa_prepare($db,'INSERT INTO sesiones(id,documento,actualizado) VALUES(?,?,?) ON CONFLICT(id) DO UPDATE SET documento=excluded.documento,actualizado=excluded.actualizado')->execute([$event['session'],$name,$now]);
                $memory['pending']=[];
                if ($intent==='select') $reply['text']='Consultaré '.substr($name,0,-4).'. ¿Qué necesitas saber? También puedes pedirme un resumen o su reporte PDF.';
                elseif ($intent==='summary') {
                    $reply['text']=isset($hooks['answer'])?$hooks['answer']($scope,$text,true,[]):wa_answer($cfg,$scope,$text,true);
                    $remember=true;
                } else {
                    $file=isset($hooks['report'])?$hooks['report']($name,$docs[$name]):wa_report($cfg,$name,$docs[$name]); $reply=['kind'=>'document']+$file;
                }
            }
        } else {
            if ($route['explicit'] && !$matches) {
                $reply['text']=wa_clarification($names,'question'); $memory['pending']=['intent'=>'question','candidates'=>array_slice($names,0,30),'question'=>$question];
            } else {
                $scope=$matches?array_intersect_key($docs,array_fill_keys($matches,true)):($memory['scope']?array_intersect_key($docs,array_fill_keys($memory['scope'],true)):$docs);
                // El historial anterior no prueba datos de un archivo diferente.
                if ($route['explicit']) {
                    $scopeNames=array_keys($scope);
                    $memory['turns']=array_values(array_filter($memory['turns'],fn($turn)=>!array_diff(array_keys($turn['versions']),$scopeNames)));
                    if (count($scope)===1) {
                        sg_wa_prepare($db,'INSERT INTO sesiones(id,documento,actualizado) VALUES(?,?,?) ON CONFLICT(id) DO UPDATE SET documento=excluded.documento,actualizado=excluded.actualizado')->execute([$event['session'],array_key_first($scope),$now]);
                    } else sg_wa_prepare($db,'DELETE FROM sesiones WHERE id=?')->execute([$event['session']]);
                }
                $memory['scope']=array_keys($scope);$memory['mode']='documents';
                $reply['text']=isset($hooks['answer'])?$hooks['answer']($scope,$question,false,$memory['turns']):wa_answer($cfg,$scope,$question,false,$memory['turns']);
                $memory['pending']=[]; $remember=true;
            }
        }
        if ($remember) {
            $versions=[]; foreach ($scope as $name=>$path) $versions[$name]=hash_file('sha256',$path);
            $memory['turns'][]=['question'=>mb_substr($question,0,700),'answer'=>mb_substr($reply['text'],0,1400),'versions'=>$versions,'kind'=>$rememberKind];
        }
        wa_save_conversation($db,$event['session'],$memory);
    } catch (WaMensajeUsuario $error) { $status='error'; $reply=['kind'=>'text','text'=>$error->getMessage()]; }
    catch (Throwable $error) { $status='error'; $reply=['kind'=>'text','text'=>'No pude completar la consulta. Inténtalo más tarde o consulta el documento desde la página del sistema.']; }
    if ($reply['kind']==='text') $reply['text']="*Asistente documental*\n\n".$reply['text'];
    elseif ($reply['kind']==='document') $reply['caption']="Asistente documental · ".$reply['caption'];
    try { if (!$dry) wa_send($cfg,$event['remote'],$reply); }
    catch (Throwable $error) { $status='send_error'; }
    if (($reply['kind'] ?? '')==='document' && isset($reply['path'])) {
        $temporary=realpath($reply['path']); $reportDir=realpath($cfg['storage'].'/reportes');
        if ($temporary && $reportDir && strcasecmp(dirname($temporary),$reportDir)===0 && preg_match('/^[a-f0-9]{32}\.pdf$/D',basename($temporary))) @unlink($temporary);
    }
    $length=mb_strlen($reply['text'] ?? $reply['caption'] ?? '');
    sg_wa_prepare($db,'UPDATE eventos SET estado=?,terminado=?,caracteres=? WHERE id=?')->execute([$dry?'preview':$status,time(),$length,$event['id']]);
    $result=['ok'=>$status!=='send_error','status'=>$dry?'preview':$status,'kind'=>$reply['kind']];
    if ($dry) { $result['preview']=$reply['text'] ?? $reply['caption']; $result['destination']=$event['remote']; $result['processing_status']=$status; }
    return $result;
}
