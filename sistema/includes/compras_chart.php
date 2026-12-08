<?php
declare(strict_types=1);
require_once __DIR__.'/compras_bot.php';

function cpg_requested(string $question): bool {return (bool)preg_match('/\b(?:grafica|grafico|graficas|graficos|graficar)\b/u',cp_fold($question));}
function cpg_text(string $text): string {return strtr(mb_strtolower(trim($text)),['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);}
function cpg_date(string $date): DateTimeImmutable {
    $format=str_contains($date,'/')?'d/m/Y':'Y-m-d';
    $d=DateTimeImmutable::createFromFormat('!'.$format,$date,new DateTimeZone('America/Mexico_City'));
    if(!$d||$d->format($format)!==$date)throw new InvalidArgumentException('La fecha no es válida. Usa DD/MM/AAAA o AAAA-MM-DD.');
    return $d;
}
function cpg_period(string $question,int $now,int $first,int $last): array {
    $q=cpg_text($question);$today=cp_date($now)->setTime(0,0);$to=$today;$from=$to->modify('-29 days');$explicit=false;$unit=null;
    if(preg_match('/\b(?:por|agrupar por|agrupad[oa] por)\s+(dias?|semanas?|mes(?:es)?|anos?)\b/u',$q,$m)){
        $unit=match(rtrim($m[1],'s')){'dia'=>'day','semana'=>'week','ano'=>'year',default=>'month'};
        $q=str_replace($m[0],'',$q);
    }
    $months=['enero'=>1,'febrero'=>2,'marzo'=>3,'abril'=>4,'mayo'=>5,'junio'=>6,'julio'=>7,'agosto'=>8,'septiembre'=>9,'setiembre'=>9,'octubre'=>10,'noviembre'=>11,'diciembre'=>12];
    $monthPattern=implode('|',array_keys($months));
    $datePattern='(?:\d{4}-\d{2}-\d{2}|\d{2}\/\d{2}\/\d{4})';
    if(preg_match('/\b(?:todo el historico|todo su historico|historico completo|todas las fechas)\b/u',$q,$m)){
        $from=cp_date($first)->setTime(0,0);$to=cp_date($last)->setTime(0,0);$explicit=true;
    }elseif(preg_match('/\b(?:desde|del?|entre)\s+('.$datePattern.')\s+(?:hasta(?: el)?|al?|y)\s+('.$datePattern.')\b/u',$q,$m)){
        $from=cpg_date($m[1]);$to=cpg_date($m[2]);$explicit=true;
    }elseif(preg_match('/\b(?:desde|del?|entre)\s+('.$monthPattern.')\s+(?:de\s+)?(\d{4})\s+(?:hasta|al?|y)\s+('.$monthPattern.')\s+(?:de\s+)?(\d{4})\b/u',$q,$m)){
        $from=cpg_date(sprintf('%04d-%02d-01',(int)$m[2],$months[$m[1]]));$to=cpg_date(sprintf('%04d-%02d-01',(int)$m[4],$months[$m[3]]))->modify('last day of this month');$explicit=true;
    }elseif(preg_match('/\b(?:ultimos?|ultimas?)\s+(?:(\d{1,4})\s+)?(dias?|semanas?|mes(?:es)?|anos?)\b/u',$q,$m)){
        $n=($m[1]??'')===''?1:(int)$m[1];if($n<1||$n>3660)throw new InvalidArgumentException('Indica un período entre 1 y 3660 unidades.');
        $period=match(rtrim($m[2],'s')){'dia'=>'days','semana'=>'weeks','ano'=>'years',default=>'months'};
        // Use bounded calendar arithmetic so March 31 minus one month never rolls into March.
        if($period==='months'||$period==='years'){
            $count=$period==='years'?$n*12:$n;$target=$to->modify('first day of this month')->modify('-'.$count.' months');
            $day=min((int)$to->format('j'),(int)$target->format('t'));$from=$target->setDate((int)$target->format('Y'),(int)$target->format('m'),$day)->modify('+1 day');
        }else{$days=$period==='weeks'?$n*7:$n;$from=$to->modify('-'.($days-1).' days');}
        $explicit=true;
    }elseif(preg_match('/\b(mes|semana|ano)\s+(?:pasad[oa]|anterior)\b/u',$q,$m)){
        [$from,$to]=match($m[1]){
            'mes'=>[$today->modify('first day of last month'),$today->modify('first day of this month')->modify('-1 day')],
            'semana'=>[$today->modify('monday last week'),$today->modify('monday this week')->modify('-1 day')],
            default=>[$today->setDate((int)$today->format('Y')-1,1,1),$today->setDate((int)$today->format('Y')-1,12,31)]
        };$explicit=true;
    }elseif(preg_match('/\b('.$monthPattern.')\s+(?:de\s+)?(\d{4})\b/u',$q,$m)){
        $from=cpg_date(sprintf('%04d-%02d-01',(int)$m[2],$months[$m[1]]));$to=$from->modify('last day of this month');$explicit=true;
    }elseif(preg_match('/\b(?:de|del|en|ano)\s+(\d{4})\b/u',$q,$m)){
        $from=cpg_date($m[1].'-01-01');$to=cpg_date($m[1].'-12-31');$explicit=true;
    }
    if($explicit)$q=str_replace($m[0],'',$q);
    // Never silently replace an unsupported or partly parsed date request with a default range.
    if(preg_match('/\b(?:desde|hasta|entre|ultimo|ultimos|ultima|ultimas|hoy|ayer|enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre|\d{4})\b/u',$q))
        throw new InvalidArgumentException('No pude interpretar el período. Prueba «del último mes», «de 2023», «del 01/09/2023 al 29/02/2024» o «todo el histórico».');
    if($to<$from||$from>$today||$to>$from->modify('+30 years'))throw new InvalidArgumentException('Revisa el período: el inicio debe ser anterior al final y el intervalo no puede superar 30 años.');
    if($to>$today)$to=$today;
    $days=(int)$from->diff($to)->days+1;
    $unit=$unit??($days<=120?'day':($days<=730?'week':'month'));
    $buckets=match($unit){'day'=>$days,'week'=>(int)ceil($days/7)+1,'month'=>(int)ceil($days/28)+1,default=>(int)ceil($days/365)+1};
    if($buckets>2000)throw new InvalidArgumentException('El período es demasiado amplio para esa agrupación. Pide la gráfica por meses o años.');
    return ['from'=>$from->format('Y-m-d'),'to'=>$to->format('Y-m-d'),'unit'=>$unit,'default'=>!$explicit];
}
function cpg_label(array $p): string {return $p['producto'].' · '.cp_market_label($p['mercado']).($p['condiciones']!==''?' · '.$p['condiciones']:'');}
function cpg_reply(PDO $db,string $question,array $settings,?int $now=null): array {
    $now=$now??time();$q=cp_fold($question);$catalog=cp_catalog($db,$settings['group_id']);$matches=[];
    foreach($catalog as $p)if(preg_match('/(?:^| )'.preg_quote(cp_fold($p['producto']),'/').'(?: |$)/u',$q))$matches[]=$p;
    if(!$matches)return ['text'=>'No encontré ese producto en el histórico de este grupo. Prueba: Asistente, gráfica del orégano en Guadalajara del último mes.','chart'=>null];
    // Prefer a fully named variety over its shorter parent name (e.g. chile ancho / chile ancho chico).
    $length=max(array_map(fn($p)=>mb_strlen(cp_fold($p['producto'])),$matches));
    $matches=array_values(array_filter($matches,fn($p)=>mb_strlen(cp_fold($p['producto']))===$length));
    $markets=cp_query_markets($q);if($markets)$matches=array_values(array_filter($matches,fn($p)=>in_array($p['mercado'],$markets,true)));
    if(!$matches)return ['text'=>'No hay cotizaciones de ese producto en la localidad solicitada dentro de este grupo.','chart'=>null];
    $conditions=array_values(array_filter($matches,fn($p)=>$p['condiciones']!==''&&preg_match('/(?:^| )'.preg_quote(cp_fold($p['condiciones']),'/').'(?: |$)/u',$q)));
    if($conditions)$matches=$conditions;
    if(count($matches)!==1)return ['text'=>"Indica una sola localidad y presentación para la gráfica:\n• ".implode("\n• ",array_map('cpg_label',array_slice($matches,0,8)))."\n\nEjemplo: Asistente, gráfica de ".cpg_label($matches[0]).' del último mes.','chart'=>null];
    $p=$matches[0];$bounds=cp_q($db,"SELECT MIN(m.publicado) primero,MAX(m.publicado) ultimo FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE o.serie=? AND m.grupo=? AND o.estado='valido' AND m.publicado<=?",[$p['serie'],$settings['group_id'],$now])->fetch();
    if(!$bounds['primero'])return ['text'=>'No hay cotizaciones válidas de ese producto a esta fecha.','chart'=>null];
    try{$period=cpg_period($question,$now,(int)$bounds['primero'],(int)$bounds['ultimo']);$h=cp_history($db,$p['serie'],$settings['group_id'],$period['from'],$period['to'],$period['unit']);}
    catch(InvalidArgumentException $e){return ['text'=>$e->getMessage(),'chart'=>null];}
    if(!$h['count'])return ['text'=>'No hay cotizaciones de '.cpg_label($p).' del '.$h['from'].' al '.$h['to'].'. Último registro: '.cp_date((int)$bounds['ultimo'])->format('d/m/Y').'. Prueba «Asistente, gráfica de '.$p['producto'].' en '.cp_market_label($p['mercado']).' todo el histórico».','chart'=>null];
    $a=cpg_date($h['from'])->getTimestamp();$b=cpg_date($h['to'])->modify('+1 day')->getTimestamp();
    $last=cp_q($db,"SELECT o.precio,m.publicado FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE o.serie=? AND m.grupo=? AND o.estado='valido' AND m.publicado>=? AND m.publicado<? ORDER BY m.publicado DESC,o.id DESC LIMIT 1",[$p['serie'],$settings['group_id'],$a,$b])->fetch();
    $valid=array_values(array_filter($h['points'],fn($v)=>$v['count']>0));
    $chart=['version'=>4,'product'=>$p['producto'],'market'=>cp_market_label($p['mercado']),'conditions'=>$p['condiciones'],'group'=>$settings['group_name']??'Grupo de compras','history'=>$h,
        'latest'=>['price'=>(float)$last['precio'],'date'=>cp_date((int)$last['publicado'])->format('Y-m-d')],'stale'=>$now-(int)$last['publicado']>172800,'generated'=>cp_date($now)->format('Y-m-d H:i')];
    $unitLabel=match($h['unit']){'day'=>'día','week'=>'semana','month'=>'mes',default=>'año'};
    $text=cpg_label($p)."\n".cpg_date($h['from'])->format('d/m/Y').' — '.cpg_date($h['to'])->format('d/m/Y')."\n".$h['count'].' cotizaciones · Mediana por '.$unitLabel."\nÚltima del período: ".cp_money($chart['latest']['price']).' · '.cp_date((int)$last['publicado'])->format('d/m/Y');
    if(count($valid)>1){$change=($valid[count($valid)-1]['median']/$valid[0]['median']-1)*100;$text.="\nCambio entre primera y última mediana con datos: ".($change>0?'+':'').number_format($change,1).'%.';}
    else $text.="\nSolo hay un punto con datos; no permite evaluar una tendencia.";
    if($chart['stale'])$text.="\nCotización antigua: confirma precio y disponibilidad actuales.";
    $text.="\nLínea sólida entre puntos con datos, aunque haya períodos sin cotizaciones. Es una guía visual; no representa precios registrados entre los puntos.";
    $text.="\nPrecios publicados; no acreditan compras realizadas.";
    return ['text'=>mb_substr($text,0,990),'chart'=>$chart];
}
function cpg_font(bool $bold=false): string {
    $fonts=$bold?['/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf','C:/Windows/Fonts/arialbd.ttf']:['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf','C:/Windows/Fonts/arial.ttf'];
    foreach($fonts as $f)if(is_readable($f))return $f;
    throw new RuntimeException('No está disponible la fuente de la gráfica.');
}
// Version 4 connects observed medians across gaps in every grouping; older snapshots retain their policy.
function cpg_segments(array $history,int $version): array {
    $segments=[];$previous=null;$points=$history['points'];
    foreach($points as $i=>$point){
        if($point['median']===null)continue;
        if($previous!==null){
            $style=null;
            if($version>=4||$i===$previous+1)$style='solid';
            elseif($version>=2&&$history['unit']==='day'){
                $missing=(int)cpg_date($points[$previous]['date'])->diff(cpg_date($point['date']))->format('%r%a')-1;
                if($missing>=1&&$missing<=7)$style=$version>=3?'solid':'dashed';
            }
            if($style!==null)$segments[]=['from'=>$previous,'to'=>$i,'style'=>$style];
        }
        $previous=$i;
    }
    return $segments;
}
function cpg_dashed_line(GdImage $im,int $x1,int $y1,int $x2,int $y2,int $color): void {
    $length=hypot($x2-$x1,$y2-$y1);if($length<=0)return;
    for($at=0;$at<$length;$at+=16){
        $end=min($at+8,$length);
        $ax=$x1+($x2-$x1)*$at/$length;$ay=$y1+($y2-$y1)*$at/$length;
        $bx=$x1+($x2-$x1)*$end/$length;$by=$y1+($y2-$y1)*$end/$length;
        $nx=-($y2-$y1)/$length*1.5;$ny=($x2-$x1)/$length*1.5;
        imagefilledpolygon($im,array_map(fn($v)=>(int)round($v),[$ax+$nx,$ay+$ny,$bx+$nx,$by+$ny,$bx-$nx,$by-$ny,$ax-$nx,$ay-$ny]),$color);
    }
}
function cpg_png(array $chart): string {
    if(!function_exists('imagecreatetruecolor')||!in_array($chart['version']??0,[1,2,3,4],true))throw new RuntimeException('No está disponible el generador de gráficas.');
    $h=$chart['history'];$points=$h['points'];if(!$points||count($points)>2000)throw new RuntimeException('Datos de gráfica no válidos.');
    $values=[];foreach($points as $p)if($p['median']!==null){if(!is_numeric($p['median'])||$p['median']<=0||$p['median']>10000000)throw new RuntimeException('Precio de gráfica no válido.');$values[]=(float)$p['median'];}
    if(!$values)throw new RuntimeException('Sin datos para graficar.');
    $im=imagecreatetruecolor(1440,960);imageantialias($im,true);
    $color=fn($r,$g,$b)=>imagecolorallocate($im,$r,$g,$b);
    $bg=$color(244,248,247);$ink=$color(22,47,58);$muted=$color(82,105,114);$green=$color(15,126,102);$grid=$color(211,225,225);$white=$color(255,255,255);$amber=$color(132,82,8);
    $font=cpg_font();$bold=cpg_font(true);
    $text=function(string $s,int $size,int $x,int $y,int $c,bool $heavy=false,int $width=1310)use($im,$font,$bold){
        $f=$heavy?$bold:$font;$s=preg_replace('/[\x00-\x1f]/u',' ',$s);$original=$s;
        while($s!==''&&imagettfbbox($size,0,$f,$s)[2]>$width)$s=mb_substr($s,0,-1);
        if($s!==$original)$s=mb_substr($s,0,max(0,mb_strlen($s)-2)).'…';
        imagettftext($im,$size,0,$x,$y,$c,$f,$s);
    };
    imagefilledrectangle($im,0,0,1439,959,$bg);imagefilledrectangle($im,0,0,1439,171,$ink);
    $text('HISTÓRICO DE PRECIOS',16,54,40,$white,true);
    $text($chart['product'].' · '.$chart['market'],30,54,92,$white,true);
    $text($chart['conditions']!==''?$chart['conditions']:$chart['group'],16,54,132,$white);
    $units=['day'=>'día','week'=>'semana','month'=>'mes','year'=>'año'];
    $text(cpg_date($h['from'])->format('d/m/Y').' — '.cpg_date($h['to'])->format('d/m/Y').'   |   Mediana por '.$units[$h['unit']],18,54,215,$muted);
    $text($h['count'].' cotizaciones',19,54,260,$ink,true);
    $text('Última del período: $'.number_format($chart['latest']['price'],2).' · '.cpg_date($chart['latest']['date'])->format('d/m/Y'),19,630,260,$ink,true,750);
    $left=150;$right=1365;$top=330;$bottom=728;
    imagefilledrectangle($im,$left,$top,$right,$bottom,$white);
    $maximum=max($values)*1.12;$power=10**floor(log10($maximum));$cap=ceil($maximum/$power*2)/2*$power;
    $text('MXN / kg',17,54,305,$muted,true);
    for($i=0;$i<=5;$i++){$y=(int)round($bottom-($bottom-$top)*$i/5);imageline($im,$left,$y,$right,$y,$grid);$label=number_format($cap*$i/5,$cap<10?2:0);$text($label,15,12,$y+6,$muted,false,126);}
    $n=count($points);$positions=[];$ticks=[];
    for($i=0;$i<min(6,$n);$i++)$ticks[(int)round($i*($n-1)/max(1,min(6,$n)-1))]=true;
    foreach($points as $i=>$p){
        $x=$n===1?(int)(($left+$right)/2):(int)round($left+($right-$left)*$i/($n-1));
        if(isset($ticks[$i])){$label=cpg_date($p['date'])->format('d/m/Y');$w=imagettfbbox(14,0,$font,$label)[2];$text($label,14,(int)($x-$w/2),762,$muted);}
        if($p['median']===null)continue;
        $y=(int)round($bottom-($bottom-$top)*$p['median']/$cap);
        $positions[$i]=[$x,$y];
    }
    imagesetthickness($im,3);
    foreach(cpg_segments($h,$chart['version']) as $segment){
        [$x1,$y1]=$positions[$segment['from']];[$x2,$y2]=$positions[$segment['to']];
        if($segment['style']==='solid')imageline($im,$x1,$y1,$x2,$y2,$green);
        else cpg_dashed_line($im,$x1,$y1,$x2,$y2,$green);
    }
    imagesetthickness($im,1);
    foreach($positions as [$x,$y])imagefilledellipse($im,$x,$y,10,10,$green);
    if($chart['version']>=4){
        $text('Cada punto representa una mediana real. La línea une todos los puntos con datos.',17,54,818,$muted);
        $text('Es una guía visual; no representa precios registrados en los períodos sin datos.',17,54,850,$muted);
    }elseif($chart['version']>=3&&$h['unit']==='day'){
        $text('Cada punto es una mediana real. Línea sólida: une registros con hasta 7 días sin datos.',17,54,818,$muted);
        $text('La línea es una guía visual; no indica precios intermedios. Huecos mayores sin unir.',17,54,850,$muted);
    }elseif($chart['version']>=2&&$h['unit']==='day'){
        $text('Cada punto es una mediana real. Línea punteada: hasta 7 días sin cotizaciones.',17,54,818,$muted);
        $text('El punteado es una guía visual; no indica precios intermedios. Huecos mayores sin unir.',17,54,850,$muted);
    }else{
        $text('Cada punto representa la mediana de las cotizaciones del período.',17,54,818,$muted);
        $text('Los huecos indican períodos sin cotizaciones. No se interpolan precios.',17,54,850,$muted);
    }
    if(count($values)===1)$text('Un solo punto con datos: no es suficiente para evaluar una tendencia.',17,54,887,$amber,true);
    elseif($chart['stale'])$text('Cotización antigua: confirma precio y disponibilidad actuales.',17,54,887,$amber,true);
    $text('Sistema de Gestión · Compras y precios',14,54,932,$muted);
    $text('Generada: '.$chart['generated'].' · Hora CDMX',14,925,932,$muted,false,465);
    ob_start();try{if(!imagepng($im,null,6))throw new RuntimeException('No se pudo generar la imagen.');$png=ob_get_contents();}finally{ob_end_clean();}
    if(strlen($png)>2000000)throw new RuntimeException('La gráfica supera el tamaño permitido.');
    return $png;
}
