<?php
declare(strict_types=1);
require_once __DIR__.'/app.php';
require_once __DIR__.'/compras_storage.php';

function cp_db(?string $path=null): PDO {
    if($path===null){
        cp_storage_access();$config=cp_storage_config();$driver=$config['compras_driver']??'sqlite';
        if($driver==='mysql'){$db=cp_mysql_connect($config);cp_mysql_ready($db);cp_group_schema($db);return $db;}
        if($driver!=='sqlite')throw new RuntimeException('Motor de compras no válido.');
    }
    $db=new PDO('sqlite:'.($path ?? sg_config()['private_root'].'/compras.sqlite'),null,null,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
    $db->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=10000; PRAGMA journal_mode=WAL;');
    $db->exec("CREATE TABLE IF NOT EXISTS cp_config (id INTEGER PRIMARY KEY CHECK(id=1), datos TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS cp_mensajes (
            id TEXT PRIMARY KEY, grupo TEXT NOT NULL, autor TEXT NOT NULL, nombre TEXT NOT NULL,
            texto TEXT NOT NULL, publicado INTEGER NOT NULL, recibido INTEGER NOT NULL, tipo TEXT NOT NULL DEFAULT 'texto');
        CREATE INDEX IF NOT EXISTS cp_mensajes_fecha ON cp_mensajes(grupo,publicado);
        CREATE TABLE IF NOT EXISTS cp_ofertas (
            id INTEGER PRIMARY KEY AUTOINCREMENT, mensaje TEXT NOT NULL REFERENCES cp_mensajes(id),
            posicion INTEGER NOT NULL, original TEXT NOT NULL, producto TEXT NOT NULL, clave TEXT NOT NULL,
            precio REAL, unidad TEXT NOT NULL, mercado TEXT NOT NULL, condiciones TEXT NOT NULL,
            serie TEXT NOT NULL, estado TEXT NOT NULL CHECK(estado IN ('valido','pendiente','descartado')),
            motivo TEXT NOT NULL, suposiciones TEXT NOT NULL DEFAULT '', UNIQUE(mensaje,posicion));
        CREATE INDEX IF NOT EXISTS cp_ofertas_serie ON cp_ofertas(serie,estado,mensaje);
        CREATE TABLE IF NOT EXISTS cp_auditoria (
            id INTEGER PRIMARY KEY AUTOINCREMENT, oferta INTEGER, actor TEXT NOT NULL, accion TEXT NOT NULL,
            anterior TEXT NOT NULL, nuevo TEXT NOT NULL, creado INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS cp_consultas (id TEXT PRIMARY KEY, creado INTEGER NOT NULL, estado TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS cp_control (id INTEGER PRIMARY KEY CHECK(id=1), ultimo_evento INTEGER NOT NULL);
    ");
    $columns=$db->query('PRAGMA table_info(cp_ofertas)')->fetchAll();
    if(!in_array('suposiciones',array_column($columns,'name'),true)){
        cp_begin($db);
        try{
            if(!in_array('suposiciones',array_column($db->query('PRAGMA table_info(cp_ofertas)')->fetchAll(),'name'),true))
                $db->exec("ALTER TABLE cp_ofertas ADD COLUMN suposiciones TEXT NOT NULL DEFAULT ''");
            cp_commit($db);
        }catch(Throwable $e){cp_rollback($db);throw $e;}
    }
    cp_group_schema($db);
    return $db;
}
function cp_q(PDO $db,string $sql,array $params=[]): PDOStatement {
    $q=$db->prepare($sql);$q->execute($params);return $q;
}
function cp_settings(PDO $db,array $wa=[]): array {
    $raw=cp_q($db,'SELECT datos FROM cp_config WHERE id=1')->fetchColumn();
    $defaults=['provider'=>'evolution','green_since'=>0,'enabled'=>false,'replies'=>true,'group_id'=>$wa['test_group']['id']??'',
        'group_name'=>$wa['test_group']['name']??'','since'=>time(),'minimum'=>3,'discount'=>10];
    return array_replace($defaults,$raw?json_decode($raw,true,32,JSON_THROW_ON_ERROR):[]);
}
function cp_save_settings(PDO $db,array $settings,string $actor): void {
    if (!preg_match('/^\d+(?:-\d+)?@g\.us$/D',(string)($settings['group_id']??''))) throw new InvalidArgumentException('El grupo no es válido.');
    if(!in_array($settings['provider']??'evolution',['evolution','green'],true))throw new InvalidArgumentException('Proveedor no válido.');
    $settings['minimum']=max(3,min(100,(int)$settings['minimum']));
    $settings['discount']=max(1,min(50,(float)$settings['discount']));
    $json=json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $old=cp_q($db,'SELECT datos FROM cp_config WHERE id=1')->fetchColumn()?:'{}';
    cp_begin($db);
    try {
        cp_upsert($db,'cp_config',['id'=>1,'datos'=>$json],['id'],['datos']);
        cp_q($db,'INSERT INTO cp_auditoria(actor,accion,anterior,nuevo,creado) VALUES(?,?,?,?,?)',[$actor,'configurar',$old,$json,time()]);
        cp_group_seed($db,$settings);
        cp_commit($db);
    } catch(Throwable $e) {cp_rollback($db);throw $e;}
}
function cp_fold(string $text): string {
    $text=mb_strtolower(trim($text));
    $text=strtr($text,['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$text));
}
function cp_product(string $name): array {
    $name=preg_replace('/^\s*(?:\d+[.)]\s+|[•*\-–]\s*)/u','',$name);
    $name=trim(preg_replace('/\s+/u',' ',preg_replace('/^[\s•*]+|[\s:,*\-–]+$/u','',$name)));
    $name=preg_replace('/\s+(?:a|en|precio|por)$/iu','',$name);
    $key=cp_fold($name);
    $known=['oregano'=>'Orégano','chile ancho'=>'Chile ancho','chile chiltepin'=>'Chile chiltepín',
        'chiltepin'=>'Chile chiltepín','comino'=>'Comino','pimienta negra'=>'Pimienta negra'];
    $name=$known[$key]??mb_convert_case($name,MB_CASE_TITLE,'UTF-8');
    return ['producto'=>$name,'clave'=>cp_fold($name)];
}
function cp_number(string $raw): ?float {
    if(preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?$/D',$raw))$raw=str_replace(',','',$raw);
    elseif(preg_match('/^\d+,\d{1,2}$/D',$raw))$raw=str_replace(',','.',$raw);
    elseif(!preg_match('/^\d+(?:\.\d{1,2})?$/D',$raw))return null;
    $n=(float)$raw;return $n>0&&$n<=10000000?$n:null;
}
function cp_conditions(string $conditions,string $product): string {
    $conditions=trim($conditions);
    // A product name alone is not a distinct quality, presentation or delivery condition.
    return cp_fold($conditions)===cp_fold($product)?'':$conditions;
}
function cp_series(string $key,string $market,string $conditions): string {
    return hash('sha256',$key.'|'.cp_fold($market).'|'.cp_fold($conditions));
}
function cp_conversation(string $text): bool {
    return (bool)preg_match('/\b(?:hola|buenos dias|buenas tardes|buenas noches|gracias|reunion|junta|telefono|tel|celular|whatsapp|llama|llamen|contacto|pedido|factura|folio|cuenta|transferencia|recolectar|recoger|personas|participantes)\b/u',cp_fold($text));
}
function cp_parts(string $line): ?array {
    $line=trim(preg_replace('/^\s*(?:\d+[.)]\s+|[•*\-–]\s*)/u','',$line));
    $parts=[];
    if(preg_match('/^(.*?)\$\s*(-?\d[\d.,]*)(.*)$/u',$line,$parts)
        ||preg_match('/^(.*?)\s+(-?\d[\d.,]*)(.*)$/u',$line,$parts))
        return [$parts[1],$parts[2],$parts[3]];
    if(preg_match('/^(-?\d[\d.,]*)\s*((?:pesos|mxn|usd|d[oó]lares|dlls|eur)\b.*)$/iu',$line,$parts))
        return ['', $parts[1], $parts[2]];
    return null;
}
function cp_parse(string $text): array {
    $lines=array_values(array_filter(array_map('trim',preg_split('/[\r\n;]+/u',$text)),fn($line)=>$line!==''));
    $notes=[];$candidates=[];
    for($i=0;$i<count($lines);$i++){
        $line=$lines[$i];$original=$line;
        // Join adjacent lines only within this message; never borrow another sender's product.
        if(!cp_parts($line)&&!cp_conversation($line)&&preg_match('/\p{L}/u',$line)
            &&isset($lines[$i+1])&&preg_match('/^\$?\s*-?\d[\d.,]*(?:\s|\/|$)/u',$lines[$i+1])){
            $original=$line."\n".$lines[++$i];$line.=' '.$lines[$i];
        }
        $parts=cp_parts($line);
        if(cp_conversation($line))continue;
        if($parts!==null)$candidates[]=[$line,$original,$parts];
        elseif(preg_match('/(?:\$|pesos\b|mxn\b|usd\b|d[oó]lares\b|dlls\b)/iu',$line))$candidates[]=[$line,$original,null];
        elseif(!preg_match('/^\d+$/D',$line))$notes[]=$line;
    }
    $context=mb_substr(implode(' · ',$notes),0,300);
    $foreign=(bool)preg_match('/\b(?:usd|dolares|dolar|dlls|eur|euros)\b/',cp_fold($text));
    $out=[];
    foreach($candidates as [$line,$original,$parts]){
        $row=['original'=>$original,'producto'=>'Por identificar','clave'=>'','precio'=>null,'unidad'=>'Por confirmar',
            'mercado'=>'Sin especificar','condiciones'=>$context,'estado'=>'pendiente','motivo'=>'Confirma producto, precio y unidad.','suposiciones'=>''];
        if($parts!==null){
            $row=array_replace($row,cp_product($parts[0]));
            $value=cp_number($parts[1]);$tail=trim($parts[2]);
            $tail=trim(preg_replace('/^(?:pesos|mxn)\b\s*/iu','',$tail));
            $unit=[];$factor=null;$assumptions=[];
            if(!preg_match('/(?:\$|\b(?:pesos|mxn)\b)/iu',$line))$assumptions[]='Moneda: MXN por convención del grupo.';
            if(preg_match('/^(?:(?:por(?:\s+el)?|el)\s+|\/\s*)?(kilogramos?|kilos?|kgs?|gramos?|gr|g|toneladas?|ton)\b(.*)$/iu',$tail,$unit)){
                $u=cp_fold($unit[1]);$factor=in_array($u,['g','gr','gramo','gramos'],true)?1000:(in_array($u,['ton','tonelada','toneladas'],true)?0.001:1);
                $row['condiciones']=trim(implode(' · ',array_filter([$context,trim($unit[2]," \t,.-")])));
            }elseif($tail===''){
                $factor=1;$assumptions[]='Unidad: kilogramo por convención del grupo.';
            }
            if($factor!==null)$row['unidad']='kg';
            $row['suposiciones']=implode(' ',$assumptions);
            $unsafe=preg_match('/\b(?:ayer|antes|anterior|agotad[oa]s?|vendid[oa]s?|busco|buscamos|compre|pague|ya no|semana pasada|mes pasado|no comprar)\b/u',cp_fold($line.' '.$context))
                ||str_contains($line,'?')||str_contains($line,'¿')||substr_count($line,'$')>1
                ||preg_match('/\d/',$tail)||preg_match('/\b(?:kg|kilos?|gramos?|costales?|cajas?|bultos?|sacos?|toneladas?)\b/u',$row['clave']);
            if($foreign)$row['motivo']='Confirma la moneda: las comparaciones utilizan MXN.';
            elseif($unsafe)$row['motivo']='El texto contiene cantidades adicionales, una consulta o una oferta no vigente.';
            elseif(!$value)$row['motivo']='El importe es ambiguo o no es un precio positivo válido.';
            elseif(!$factor)$row['motivo']='La presentación no es inequívoca; no se supone el peso de costales o cajas.';
            elseif(mb_strlen($row['clave'])<3||mb_strlen($row['producto'])>120||!preg_match('/\p{L}/u',$row['clave'])
                ||preg_match('/\b(?:oferta|vendo|tenemos|precio)\b/u',$row['clave'])||preg_match('/[<>{}]/',$row['producto']))$row['motivo']='Confirma el nombre del producto.';
            elseif($value*$factor>10000000)$row['motivo']='Revisa la conversión a precio por kilogramo.';
            else {$row['precio']=round($value*$factor,4);$row['estado']='valido';$row['motivo']='';}
        }
        $row['condiciones']=cp_conditions($row['condiciones'],$row['producto']);
        $row['serie']=cp_series($row['clave'],$row['mercado'],$row['condiciones']);$out[]=$row;
    }
    return $out;
}
function cp_store(PDO $db,array $event): array {
    $rows=cp_parse($event['text']);
    if(!$rows)return ['ok'=>true,'status'=>'ignored','registered'=>0,'pending'=>0];
    cp_begin($db);
    try {
        if(cp_q($db,'SELECT 1 FROM cp_mensajes WHERE id=?',[$event['id']])->fetchColumn()){
            cp_commit($db);return ['ok'=>true,'status'=>'duplicate','registered'=>0,'pending'=>0];
        }
        cp_q($db,'INSERT INTO cp_mensajes(id,grupo,autor,nombre,texto,publicado,recibido,tipo) VALUES(?,?,?,?,?,?,?,?)',[
            $event['id'],$event['group_id'],$event['author'],$event['name'],$event['text'],$event['timestamp'],time(),$event['type']??'texto']);
        foreach($rows as $i=>$r)cp_q($db,'INSERT INTO cp_ofertas(mensaje,posicion,original,producto,clave,precio,unidad,mercado,condiciones,serie,estado,motivo,suposiciones) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',[
            $event['id'],$i,$r['original'],$r['producto'],$r['clave'],$r['precio'],$r['unidad'],$r['mercado'],$r['condiciones'],$r['serie'],$r['estado'],$r['motivo'],$r['suposiciones']]);
        cp_commit($db);
    }catch(Throwable $e){cp_rollback($db);throw $e;}
    $valid=count(array_filter($rows,fn($r)=>$r['estado']==='valido'));
    return ['ok'=>true,'status'=>'captured','registered'=>$valid,'pending'=>count($rows)-$valid];
}
function cp_date(int $time): DateTimeImmutable {
    return (new DateTimeImmutable('@'.$time))->setTimezone(new DateTimeZone('America/Mexico_City'));
}
function cp_median(array $values): ?float {
    if(!$values)return null;sort($values,SORT_NUMERIC);$n=count($values);$i=intdiv($n,2);
    return round($n%2?$values[$i]:($values[$i-1]+$values[$i])/2,4);
}
function cp_comparison(PDO $db,string $series,string $group,array $settings,int $now): array {
    $latest=cp_q($db,"SELECT o.*,m.publicado FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE o.serie=? AND m.grupo=? AND o.estado='valido' AND m.publicado<=? ORDER BY m.publicado DESC,o.id DESC LIMIT 1",[$series,$group,$now])->fetch();
    if(!$latest)return ['latest'=>null,'week'=>null,'month'=>null,'signal'=>'Sin cotizaciones válidas.'];
    // Anchor to the quote's date. A quote from last month is not presented as today's offer.
    $date=cp_date((int)$latest['publicado']);$week=$date->modify('monday this week')->setTime(0,0);$month=$date->modify('first day of this month')->setTime(0,0);
    $result=['latest'=>$latest,'stale'=>$now-(int)$latest['publicado']>172800];
    foreach(['week'=>[$week->modify('-1 week'),$week],'month'=>[$month->modify('-1 month'),$month]] as $period=>[$from,$to]){
        $rows=cp_q($db,"SELECT o.precio,m.publicado FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE o.serie=? AND m.grupo=? AND o.estado='valido' AND m.publicado>=? AND m.publicado<?",[$series,$group,$from->getTimestamp(),$to->getTimestamp()])->fetchAll();
        $days=[];foreach($rows as $r)$days[cp_date((int)$r['publicado'])->format('Y-m-d')][]=(float)$r['precio'];
        // Daily medians prevent repeated publications on one day from dominating the baseline.
        $median=cp_median(array_map('cp_median',array_values($days)));
        $sufficient=count($rows)>=$settings['minimum']&&count($days)>=2;
        $result[$period]=['count'=>count($rows),'days'=>count($days),'median'=>$median,
            'change'=>$sufficient&&$median?round(((float)$latest['precio']/$median-1)*100,2):null,
            'sufficient'=>$sufficient,'from'=>$from->format('Y-m-d'),'to'=>$to->modify('-1 day')->format('Y-m-d')];
    }
    $w=$result['week']['change'];$m=$result['month']['change'];
    $below=($w!==null&&$w<=-$settings['discount'])||($m!==null&&$m<=-$settings['discount']);
    $opposite=$w!==null&&$m!==null&&($w<0&&$m>0||$w>0&&$m<0);
    $result['opportunity']=$below&&!$result['stale']&&!$opposite;
    $result['signal']=$result['stale']?'Cotización anterior: confirma si la oferta sigue disponible.':($opposite?'Referencias distintas: revisa ambas comparaciones.':($below?'Posible oportunidad de precio.':($w===null&&$m===null?'Histórico insuficiente para evaluar.':'Precio comparado con el histórico disponible.')));
    return $result;
}
function cp_catalog(PDO $db,string $group): array {
    return cp_q($db,"SELECT o.serie,MIN(o.producto) producto,MIN(o.mercado) mercado,MIN(o.condiciones) condiciones,COUNT(*) AS cantidad,MAX(m.publicado) AS ultima
        FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE m.grupo=? AND o.estado='valido'
        GROUP BY o.serie ORDER BY producto,mercado,condiciones",[$group])->fetchAll();
}
function cp_bucket(DateTimeImmutable $date,string $unit): DateTimeImmutable {
    return match($unit){
        'week'=>$date->modify('monday this week')->setTime(0,0),
        'month'=>$date->modify('first day of this month')->setTime(0,0),
        'year'=>$date->setDate((int)$date->format('Y'),1,1)->setTime(0,0),
        default=>$date->setTime(0,0)
    };
}
function cp_history(PDO $db,string $series,string $group,string $from,string $to,string $unit): array {
    if(!in_array($unit,['day','week','month','year'],true))throw new InvalidArgumentException('Selecciona una agrupación válida.');
    $tz=new DateTimeZone('America/Mexico_City');$a=DateTimeImmutable::createFromFormat('!Y-m-d',$from,$tz);$b=DateTimeImmutable::createFromFormat('!Y-m-d',$to,$tz);
    if(!$a||!$b||$a->format('Y-m-d')!==$from||$b->format('Y-m-d')!==$to||$b<$a||$b>$a->modify('+30 years'))throw new InvalidArgumentException('Revisa las fechas del período.');
    $start=cp_bucket($a,$unit);$end=cp_bucket($b,$unit);$step='+1 '.$unit;$buckets=[];$cursor=$start;
    while($cursor<=$end){
        if(count($buckets)>=2000)throw new InvalidArgumentException('Para este período, agrupa por semanas, meses o años.');
        $buckets[$cursor->format('Y-m-d')]=[];$cursor=$cursor->modify($step);
    }
    $q=cp_q($db,"SELECT o.precio,m.publicado FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje
        WHERE o.serie=? AND m.grupo=? AND o.estado='valido' AND m.publicado>=? AND m.publicado<? ORDER BY m.publicado",[$series,$group,$a->getTimestamp(),$b->modify('+1 day')->getTimestamp()]);
    $count=0;
    while($r=$q->fetch()){$k=cp_bucket(cp_date((int)$r['publicado']),$unit)->format('Y-m-d');$buckets[$k][]=(float)$r['precio'];$count++;}
    $points=[];
    foreach($buckets as $date=>$values)$points[]=['date'=>$date,'median'=>cp_median($values),'min'=>$values?min($values):null,'max'=>$values?max($values):null,'count'=>count($values)];
    return ['points'=>$points,'count'=>$count,'from'=>$from,'to'=>$to,'unit'=>$unit];
}
function cp_review(PDO $db,int $id,array $body,string $actor,string $group): void {
    cp_begin($db);
    try{
        $old=cp_q($db,'SELECT o.* FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE o.id=? AND m.grupo=?',[$id,$group])->fetch();
        if(!$old)throw new InvalidArgumentException('La cotización no está disponible.');
        if(($body['action']??'')==='discard'){
            cp_q($db,"UPDATE cp_ofertas SET estado='descartado',motivo='Descartada durante la revisión.' WHERE id=?",[$id]);$new=['estado'=>'descartado'];
        }elseif(($body['action']??'')==='location'){
            $market=(string)($body['market']??'');
            if(!in_array($market,['Sin especificar','Guadalajara','CDMX','Monterrey'],true))throw new InvalidArgumentException('Selecciona una localidad válida.');
            $series=cp_series($old['clave'],$market,$old['condiciones']);
            cp_q($db,'UPDATE cp_ofertas SET mercado=?,serie=? WHERE id=?',[$market,$series,$id]);
            $new=['mercado'=>$market,'serie'=>$series];
        }else{
            $product=cp_product((string)($body['product']??''));$price=cp_number((string)($body['price']??''));
            $market=(string)($body['market']??'Sin especificar');$conditions=cp_conditions((string)($body['conditions']??''),$product['producto']);
            if(mb_strlen($product['clave'])<3||mb_strlen($product['producto'])>120||!$price||!in_array($market,['Sin especificar','Guadalajara','CDMX','Monterrey'],true)||mb_strlen($conditions)>300)throw new InvalidArgumentException('Revisa producto, precio por kg, localidad y condiciones.');
            $series=cp_series($product['clave'],$market,$conditions);
            cp_q($db,"UPDATE cp_ofertas SET producto=?,clave=?,precio=?,unidad='kg',mercado=?,condiciones=?,serie=?,estado='valido',motivo='' WHERE id=?",[$product['producto'],$product['clave'],$price,$market,$conditions,$series,$id]);
            $new=$product+['precio'=>$price,'mercado'=>$market,'condiciones'=>$conditions,'estado'=>'valido'];
        }
        cp_q($db,'INSERT INTO cp_auditoria(oferta,actor,accion,anterior,nuevo,creado) VALUES(?,?,?,?,?,?)',[$id,$actor,$body['action']??'review',json_encode($old,JSON_UNESCAPED_UNICODE),json_encode($new,JSON_UNESCAPED_UNICODE),time()]);
        cp_commit($db);
    }catch(Throwable $e){cp_rollback($db);throw $e;}
}

require_once __DIR__.'/compras_groups.php';
