<?php
declare(strict_types=1);

function seleccionarFragmentoComparacionChat(string $text,string $question,int $limit): string {
    $text=trim($text);
    if (mb_strlen($text)<=$limit) return $text;
    $words=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower($question),-1,PREG_SPLIT_NO_EMPTY);
    $words=array_values(array_filter($words,fn($w)=>mb_strlen($w)>3));
    $lines=preg_split('/\R+/u',$text,-1,PREG_SPLIT_NO_EMPTY);$items=[];
    foreach ($lines as $i=>$line) {
        $line=trim(preg_replace('/\s+/u',' ',$line));if($line==='')continue;
        $score=$i===0?3:0;$lower=mb_strtolower($line);
        foreach($words as $word)if(str_contains($lower,$word))$score+=4;
        if(preg_match('/\d\s*(?:kg|g|mg|%|°c|ml|l\b)|producto|ingrediente|materia prima|lote|proceso|cantidad|especificaci/iu',$line))$score+=2;
        $items[]=['text'=>$line,'score'=>$score,'index'=>$i];
    }
    usort($items,fn($a,$b)=>($b['score']<=>$a['score'])?:($a['index']<=>$b['index']));
    $chosen=[];$used=0;
    foreach($items as $item)if($used+mb_strlen($item['text'])+1<=$limit){$chosen[]=$item;$used+=mb_strlen($item['text'])+1;}
    if(!$chosen){
        $piece=mb_substr($items[0]['text'] ?? $text,0,max(1,$limit-22));
        $space=mb_strrpos($piece,' ');if($space!==false&&$space>$limit/2)$piece=mb_substr($piece,0,$space);
        return $piece.' [fragmento parcial]';
    }
    usort($chosen,fn($a,$b)=>$a['index']<=>$b['index']);
    return implode("\n",array_column($chosen,'text'));
}

function evidenciasPorDocumentoChat(array $evidence,string $question,int $perDocument=1200): array {
    $context=$evidence['context'];$refs=$evidence['references'];$groups=[];
    foreach($refs as $i=>$ref){
        $heading='['.$ref['id'].'] '.$ref['name'].' — versión '.$ref['version_number'].' — '.$ref['label']."\n";
        $start=mb_strpos($context,$heading);if($start===false)continue;
        $bodyStart=$start+mb_strlen($heading);$end=mb_strlen($context);
        foreach(array_slice($refs,$i+1) as $next){$nextHeading='['.$next['id'].'] '.$next['name'].' — versión '.$next['version_number'].' — '.$next['label']."\n";$pos=mb_strpos($context,$nextHeading,$bodyStart);if($pos!==false){$end=$pos;break;}}
        $shortHeading='['.$ref['id'].'] '.mb_substr($ref['label'],0,160).' — versión '.$ref['version_number']."\n";
        $groups[$ref['name']][]=['heading'=>$shortHeading,'text'=>trim(mb_substr($context,$bodyStart,$end-$bodyStart))];
    }
    $out=[];
    foreach($groups as $name=>$sections){
        $pieces=[];$sectionLimit=max(200,intdiv($perDocument,count($sections)));
        foreach($sections as $section){$room=max(100,$sectionLimit-mb_strlen($section['heading'])-2);$pieces[]=$section['heading'].seleccionarFragmentoComparacionChat($section['text'],$question,$room);}
        $out[$name]=implode("\n\n",$pieces);
    }
    return $out;
}

function contextoWebComparacionChat(array $web): string {
    if(!($web['ok'] ?? false))return '';
    $lines=[];foreach(array_slice($web['fuentes'],0,2) as $i=>$s)$lines[]='[W'.($i+1).'] '.mb_substr($s['titulo'],0,80);
    return "\n\nCONTEXTO PÚBLICO AUXILIAR, PARCIAL; no prueba hechos internos:\n".mb_substr($web['texto'],0,400)."\n".implode("\n",$lines);
}

function esEntradaGrandeGroqChat(array $result): bool {
    return isset($result['error'])&&is_string($result['error'])&&preg_match('/HTTP\s*413\b/i',$result['error'])===1;
}

function reducirEntradaGroqChat(array $messages): ?array {
    $system=[];$current=null;
    foreach($messages as $m){if(($m['role'] ?? '')==='system')$system[]=$m;elseif(($m['role'] ?? '')==='user')$current=$m;}
    if(!$current)return null;
    $parts=is_array($current['content'])?$current['content']:[['type'=>'text','text'=>$current['content']]];
    $images=0;$result=[];
    foreach($parts as $p){
        if(($p['type'] ?? '')==='image_url'){$images++;if($images<=2)$result[]=$p;}
        elseif(($p['type'] ?? '')==='text'){$result[]=['type'=>'text','text'=>seleccionarFragmentoComparacionChat((string)$p['text'],'',650)];}
    }
    if(!$result)return null;
    array_unshift($result,['type'=>'text','text'=>'LECTURA REDUCIDA POR EL LÍMITE DE ENTRADA: se conserva la pregunta actual y fragmentos de cada fuente. Las imágenes pueden representar solo parte del documento. No conviertas una ausencia en los fragmentos en inexistencia; cita las fuentes y expresa límites cuando afecten la conclusión.']);
    $current['content']=$result;
    $reduced=[...$system,$current];
    return json_encode($reduced)===json_encode($messages)?null:$reduced;
}
