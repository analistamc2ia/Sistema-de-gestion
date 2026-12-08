<?php
declare(strict_types=1);

function wa_normalize(string $text): string {
    $text=strtr(mb_strtolower($text),['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    $text=(string)preg_replace('/([a-z])([0-9])/u','$1 $2',$text);
    $text=(string)preg_replace('/([0-9])([a-z])/u','$1 $2',$text);
    return trim((string)preg_replace('/[^a-z0-9]+/u',' ',$text));
}
function wa_group_mode(array $settings): string {
    $mode=$settings['group_mode'] ?? 'addressed';
    return in_array($mode,['addressed','all','commands'],true)?$mode:'addressed';
}
function wa_known_reply(array $cfg,string $remote,array $context): bool {
    $id=$context['stanzaId'] ?? '';
    if (!is_string($id) || $id==='') return false;
    $query=sg_wa_prepare(wa_db($cfg),'SELECT COUNT(*) FROM salidas WHERE chat=? AND mensaje=? AND creado>=?');
    $query->execute([hash('sha256',$remote),hash('sha256',$id),time()-86400]);
    $known=(int)$query->fetchColumn()>0; $query->closeCursor(); return $known;
}
function wa_remember_bot_jids(array $cfg,array $payload): void {
    $key=$payload['data']['key'] ?? [];
    if (($key['fromMe'] ?? false)!==true || !wa_phone((string)($payload['sender'] ?? ''))) return;
    $db=wa_db($cfg);
    foreach ([$key['participant'] ?? '',$key['participantAlt'] ?? '',$payload['sender']] as $jid) {
        if (!is_string($jid) || !preg_match('/^\d{5,20}@(lid|s\.whatsapp\.net)$/D',$jid)) continue;
        sg_wa_prepare($db,'INSERT INTO identidades_bot(jid,actualizado) VALUES(?,?) ON CONFLICT(jid) DO UPDATE SET actualizado=excluded.actualizado')->execute([hash('sha256',$jid),time()]);
    }
}
function wa_is_bot_mention(array $cfg,string $jid,string $bot): bool {
    if ($bot!=='' && wa_phone($jid)===$bot) return true;
    if (!preg_match('/^\d{5,20}@lid$/D',$jid)) return false;
    $query=sg_wa_prepare(wa_db($cfg),'SELECT COUNT(*) FROM identidades_bot WHERE jid=? AND actualizado>=?');
    $query->execute([hash('sha256',$jid),time()-86400]); $known=(int)$query->fetchColumn()>0; $query->closeCursor(); return $known;
}
function wa_addressed_text(array $cfg,array $payload,array $message,string $remote,string $text): ?string {
    if (preg_match('/^\/(ia|ayuda|documentos|documento|resumen|reporte)(?:\s|$)/iu',$text)) return $text;
    $context=$message['extendedTextMessage']['contextInfo'] ?? $message['messageContextInfo'] ?? $payload['data']['contextInfo'] ?? [];
    if (!is_array($context)) $context=[];
    $bot=wa_phone((string)($payload['sender'] ?? ''));
    $mentioned=false;
    foreach (is_array($context['mentionedJid'] ?? null)?$context['mentionedJid']:[] as $jid) {
        if (is_string($jid) && wa_is_bot_mention($cfg,$jid,$bot)) $mentioned=true;
    }
    if ($mentioned) return trim((string)preg_replace('/^@\d{5,20}[\s,:;—\-]*/u','',$text));
    if (wa_known_reply($cfg,$remote,$context)) return $text;
    if (preg_match('/^(?:(?:hola|oye|hey|buenos\s+d[ií]as|buenas\s+tardes|buenas\s+noches)[\s,!:;]+)?@?asistente\b[\s,:;!—\-]*/iu',$text,$match)) {
        return trim(mb_substr($text,mb_strlen($match[0])));
    }
    return null;
}
function wa_document_matches(string $text,array $docs): array {
    $query=' '.wa_normalize($text).' '; $matches=[];
    $ignored=['pdf','xlsx','docx','csv','txt','png','jpg','jpeg','webp','df','diagrama','documento','archivo','de','del','la','el','los','las','y'];
    foreach (array_keys($docs) as $name) {
        $display=substr($name,0,-4);
        $stem=pathinfo($display,PATHINFO_FILENAME); $normalized=wa_normalize($stem);
        if ($normalized!=='' && str_contains($query,' '.$normalized.' ')) { $matches[]=$name; continue; }
        $tokens=array_values(array_unique(array_filter(explode(' ',$normalized),fn($token)=>strlen($token)>=3 && !in_array($token,$ignored,true))));
        if (!$tokens) continue;
        $hits=array_filter($tokens,fn($token)=>str_contains($query,' '.$token.' '));
        // Un término distintivo puede coincidir con varios archivos: se pide aclaración.
        $codeHit=(bool)array_filter($hits,fn($token)=>ctype_digit($token) && strlen($token)>=4);
        if ($hits && ($codeHit || count($hits)>=min(2,count($tokens)))) $matches[]=$name;
    }
    return array_values(array_unique($matches));
}
function wa_natural_intent(string $text,array $docs,string $selected='',array $pending=[]): array {
    $normalized=wa_normalize($text); $intent='question'; $number=null; $command=false;
    if (preg_match('/^\/documentos\s*$/iu',$text)) $intent='list';
    elseif (preg_match('/^\/documento\s+todos\s*$/iu',$text)) $intent='all';
    elseif (preg_match('/^\/(documento|resumen|reporte)(?:\s+(\d{1,3}))?\s*$/iu',$text,$match)) {
        $intent=['documento'=>'select','resumen'=>'summary','reporte'=>'report'][mb_strtolower($match[1])];
        $number=isset($match[2])?(int)$match[2]:null; $command=true;
    } elseif ($text==='/mensaje_demasiado_largo') $intent='too_long';
    elseif ($text==='' || preg_match('/^(?:ayuda|hola|hola que tal|buenos dias|buenas tardes|buenas noches|que puedes hacer|que sabes hacer|como te uso|como funciona|menu)$/D',$normalized) || preg_match('/^\/ayuda\s*$/iu',$text)) $intent='help';
    elseif (str_starts_with($text,'/')) $intent='unknown';
    elseif (preg_match('/^(?:muchas )?gracias(?: por (?:tu |la )?ayuda)?$|^(?:perfecto|excelente|entendido|de acuerdo|ok)$/D',$normalized)) $intent='thanks';
    elseif (preg_match('/^(?:nueva conversacion|empezar de nuevo|empecemos de nuevo|reiniciar conversacion|olvida (?:la conversacion|lo anterior)|borra (?:el contexto|la conversacion))$/D',$normalized)) $intent='reset';
    elseif (preg_match('/^(?:(?:quiero|puedes|podrias|por favor) )?(?:consultar|buscar en|revisar|usar|ver) todos (?:los )?(?:documentos|archivos)(?: por favor)?$/D',$normalized)) $intent='all';
    elseif (preg_match('/\b(?:que|cuales) (?:son )?(?:los )?(?:documentos|archivos) (?:hay|tienes|estan disponibles|puedo consultar|puedes consultar)\b|^(?:(?:me )?(?:puedes|podrias) )?(?:muestra(?:me)?|lista|dame|ver|ensename) (?:la lista de )?(?:los |tus )?(?:documentos|archivos|biblioteca)(?: disponibles| autorizados)?(?: por favor)?$/D',$normalized)) $intent='list';
    elseif (!preg_match('/\bno (?:quiero|necesito|generes|envies|mandes|hagas|crees)\b/',$normalized) && preg_match('/^(?:un )?(?:reporte|informe)\b|\b(?:genera(?:me|r|s)?|crea(?:me|r)?|envia(?:me|r|s)?|manda(?:me|r|s)?|comparte(?:me|r|s)?|descarga(?:me|r)?|prepara(?:me|r|s)?|dame|quiero|necesito|quisiera|pasame)\b.{0,100}\b(?:reporte|informe|pdf)\b/',$normalized)) $intent='report';
    elseif (preg_match('/^(?:un )?(?:resumen|sintesis)\b|\b(?:resume(?:me|lo)?|resumir|sintetiza(?:me)?)\b|\b(?:hazme|dame|quiero|necesito|hacer|haz|puedes|podrias|prepara|generar|genera)\b.{0,70}\b(?:resumen|sintesis)\b/',$normalized)) $intent='summary';
    elseif (preg_match('/^(?:(?:quiero|quisiera|vamos a|puedes|podrias) )?(?:selecciona(?:r)?|elige|usa(?:r)?|consulta(?:r)?|hablemos de|trabajemos con|revisa(?:r)?|ver)\b/',$normalized)) $intent='select';

    $matches=wa_document_matches($text,$docs); $explicit=(bool)$matches;
    if ($number!==null) { $names=array_keys($docs); $matches=isset($names[$number-1])?[$names[$number-1]]:[]; $explicit=true; }
    elseif (preg_match('/\b(?:documento|archivo|opcion|numero) (\d{1,3})\b/',$normalized,$match)) {
        $names=array_keys($docs); $matches=isset($names[(int)$match[1]-1])?[$names[(int)$match[1]-1]]:[]; $explicit=true;
    }
    $resuming=false;
    if ($pending && ($intent==='question' || $intent==='select') && preg_match('/^(?:(?:el|la|opcion|numero) )?(\d{1,3})$/D',$normalized,$match)) {
        $candidates=$pending['candidates'] ?? []; $matches=isset($candidates[(int)$match[1]-1]) && isset($docs[$candidates[(int)$match[1]-1]])?[$candidates[(int)$match[1]-1]]:[];
        $intent=$pending['intent']; $explicit=true; $resuming=true;
    } elseif ($pending && $intent==='question' && $matches && mb_strlen($text)<180 && !preg_match('/[?¿]/u',$text) && !preg_match('/\b(?:que|cual|cuales|cuanto|cuantos|como|por que|explica|dime|relacion)\b/',$normalized)) { $intent=$pending['intent']; $resuming=true; }
    if (!$explicit && in_array($intent,['select','summary','report'],true) && preg_match('/\b(?:diagrama|ficha tecnica|orden de fabricacion)\b/',$normalized)) {
        $explicit=true; $matches=[];
    }
    if (!$explicit && in_array($intent,['select','summary','report'],true) && preg_match('/\b(?:resume(?:me)?|resumir|sintetiza(?:me)?|selecciona(?:r)?|elige|usa(?:r)?|consulta(?:r)?|revisa(?:r)?|hablemos de|trabajemos con|(?:resumen|sintesis|reporte|informe)(?: en pdf)? (?:de|del))\s+(.+)$/D',$normalized,$match)) {
        $target=trim((string)preg_replace('/\b(?:el|la|los|las|de|del|ese|esa|este|esta|esto|lo|documento|archivo|diagrama|ficha|tecnica|orden|fabricacion|seleccionado|seleccionada|actual|anterior|mismo|misma|por|favor|pdf|completo|completa|breve|corto|corta|estructurado|estructurada|general|un|una)\b/','',$match[1]));
        if ($target!=='') { $explicit=true; $matches=[]; }
    }
    if (!$explicit && $selected!=='' && isset($docs[$selected])) $matches=[$selected];
    // Una petición que nombra otro archivo no debe caer silenciosamente en el anterior.
    if (!$explicit && preg_match('/\b(?:de|del|sobre) (?:el |la )?(?:documento|archivo|diagrama|ficha|orden)\s+(.+)/D',$normalized,$match)) {
        $tail=trim((string)preg_replace('/\b(?:seleccionado|actual|ese|este|por favor)\b/','',$match[1]));
        if ($tail!=='') { $matches=[]; $explicit=true; }
    }
    $question=$resuming && $intent==='question' && $matches && ($pending['intent'] ?? '')==='question'?($pending['question'] ?? $text)."\nAclaración del usuario: consulta ".implode('; ',array_map(fn($name)=>substr($name,0,-4),$matches)).'.':$text;
    return ['intent'=>$intent,'matches'=>$matches,'explicit'=>$explicit,'command'=>$command,'question'=>$question];
}
function wa_conversation(PDO $db,string $session,array $docs): array {
    $query=sg_wa_prepare($db,'SELECT datos,actualizado FROM conversaciones_bot WHERE id=?'); $query->execute([$session]); $row=$query->fetch(PDO::FETCH_ASSOC); $query->closeCursor();
    if (!$row || (int)$row['actualizado']<time()-86400) return ['turns'=>[],'pending'=>[],'scope'=>[]];
    $data=json_decode($row['datos'],true); if (!is_array($data)) return ['turns'=>[],'pending'=>[],'scope'=>[]];
    $data['turns']=array_values(array_filter(array_slice($data['turns'] ?? [],-3),function($turn) use ($docs) {
        if (!is_array($turn) || !is_string($turn['question'] ?? null) || !is_string($turn['answer'] ?? null) || !is_array($turn['versions'] ?? null)) return false;
        foreach ($turn['versions'] as $name=>$version) {
            if (!isset($docs[$name]) || !is_file($docs[$name]) || hash_file('sha256',$docs[$name])!==$version) return false;
        }
        return (bool)$turn['versions']||($turn['kind'] ?? '')==='general';
    }));
    $data['pending']=is_array($data['pending'] ?? null)?$data['pending']:[];
    $data['scope']=array_values(array_intersect(is_array($data['scope'] ?? null)?$data['scope']:[],array_keys($docs)));
    $mode=$data['mode'] ?? '';
    $data['mode']=in_array($mode,['general','documents'],true)?$mode:(!empty($data['scope'])?'documents':'');
    return $data;
}
function wa_save_conversation(PDO $db,string $session,array $data): void {
    $data['turns']=array_slice($data['turns'] ?? [],-3);
    sg_wa_prepare($db,'INSERT INTO conversaciones_bot(id,datos,actualizado) VALUES(?,?,?) ON CONFLICT(id) DO UPDATE SET datos=excluded.datos,actualizado=excluded.actualizado')->execute([$session,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),time()]);
    sg_wa_prepare($db,'DELETE FROM conversaciones_bot WHERE actualizado<?')->execute([time()-86400]);
}
function wa_clarification(array $names,string $intent): string {
    $verb=['report'=>'generar el reporte','summary'=>'hacer el resumen','select'=>'continuar','question'=>'responder'][$intent] ?? 'continuar';
    $lines=[]; foreach (array_slice($names,0,30) as $i=>$name) $lines[]=($i+1).'. '.substr($name,0,-4);
    return '¿Qué documento quieres usar para '.$verb.'?'.($lines?"\n\n".implode("\n",$lines):' No encuentro un archivo autorizado con ese nombre.')."\n\nDime su nombre o el número de esta lista. En el grupo puedes responder a este mensaje o comenzar con Asistente.";
}
