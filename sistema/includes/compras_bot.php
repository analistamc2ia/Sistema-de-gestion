<?php
declare(strict_types=1);
require_once __DIR__.'/compras.php';

function cp_query_text(string $text,bool $group): ?string {
    if(preg_match('/^\/(?:grafica|grafico)(?:\s+(.*))?$/iu',trim($text),$m))return 'gráfica '.trim($m[1]??'');
    if(preg_match('/^(?:asistente(?:\s+compras)?\s*[,:\s]\s*|\/(?:precio|precios|historial|comparar)\s+)/iu',$text,$m))return trim(mb_substr($text,mb_strlen($m[0])));
    if(preg_match('/^\/(?:ayuda|precios)$/iu',trim($text)))return '';
    return $group?null:$text;
}
function cp_money(float $amount): string {return '$'.number_format($amount,2,'.',',').' MXN/kg';}
function cp_market_label(string $market): string {
    return $market==='Sin especificar'?'Localidad por asignar':$market;
}
function cp_query_markets(string $question): array {
    $markets=[];
    foreach(['Guadalajara'=>'guadalajara|gdl','CDMX'=>'cdmx|ciudad de mexico|distrito federal','Monterrey'=>'monterrey|mty','Sin especificar'=>'sin localidad|sin especificar|por asignar'] as $market=>$aliases){
        if(preg_match('/\b(?:'.$aliases.')\b/u',$question))$markets[]=$market;
    }
    return $markets;
}
function cp_price_lines(PDO $db,array $product,array $settings,int $now): array {
    $stats=cp_comparison($db,$product['serie'],$settings['group_id'],$settings,$now);$latest=$stats['latest'];
    if(!$latest)return [$product['producto'].' · '.cp_market_label($product['mercado']),'Sin cotizaciones válidas a esta fecha.'];
    $label=$product['producto'].' · '.cp_market_label($product['mercado']);
    if($product['condiciones']!=='')$label.=' · '.$product['condiciones'];
    $lines=[$label,'Última cotización: '.cp_money((float)$latest['precio']).' · '.cp_date((int)$latest['publicado'])->format('d/m/Y H:i'),$stats['signal']];
    foreach(['week'=>'Semana anterior','month'=>'Mes anterior'] as $key=>$period){
        $r=$stats[$key];
        if(!$r['sufficient']){$lines[]=$period.": histórico insuficiente ({$r['count']} cotizaciones / {$r['days']} días).";continue;}
        $change=$r['change']==0?'sin variación':number_format(abs($r['change']),1).' % '.($r['change']<0?'menor':'mayor');
        $lines[]=$period.': '.cp_money($r['median']).' de referencia; '.$change." ({$r['count']} cotizaciones / {$r['days']} días).";
    }
    return $lines;
}
function cp_answer(PDO $db,string $question,array $settings): string {
    $catalog=cp_catalog($db,$settings['group_id']);$q=cp_fold($question);
    $help="Registro las cotizaciones de texto del grupo y comparo precios por kilogramo.\n\nPuedes escribir:\n• Asistente, precio del orégano\n• Asistente, precio del orégano en Guadalajara\n• /precio chile ancho en CDMX\n• /historial chile chiltepín en Monterrey\n• Asistente, gráfica del orégano en Guadalajara del último mes\n• /grafica mulato en Guadalajara de 2023\n• Asistente, gráfica de orégano en Guadalajara todo el histórico\n\nSi hay varias opciones, te muestro el último precio de cada localidad y condición. Consulta las gráficas en Sistema de Gestión → Compras y precios.";
    if(!$q||preg_match('/^(?:ayuda|hola|que haces|como funciona)$/',$q))return $help;
    $matches=[];
    foreach($catalog as $p)if(preg_match('/(?:^| )'.preg_quote(cp_fold($p['producto']),'/').'(?: |$)/u',$q))$matches[]=$p;
    if(!$matches)return $catalog?"No encontré ese producto en las cotizaciones válidas. Productos registrados: ".implode(', ',array_unique(array_column(array_slice($catalog,0,20),'producto'))).".\n\n".$help:"Todavía no hay cotizaciones válidas en el histórico.\n\n".$help;
    $markets=cp_query_markets($q);
    if($markets){
        $filtered=array_values(array_filter($matches,fn($p)=>in_array($p['mercado'],$markets,true)));
        if(!$filtered){
            $available=array_unique(array_map(fn($p)=>cp_market_label($p['mercado']),$matches));
            return 'No hay cotizaciones válidas de '.implode(', ',array_unique(array_column($matches,'producto'))).' en '.implode(', ',array_map('cp_market_label',$markets)).".\n\nLocalidades disponibles: ".implode(', ',$available).".\n\nPrueba: Asistente, precio del ".mb_strtolower($matches[0]['producto']).'.';
        }
        $missing=array_values(array_diff($markets,array_unique(array_column($filtered,'mercado'))));
        $matches=$filtered;
    }
    // An explicitly named condition selects that option; otherwise list the real alternatives.
    $conditions=array_values(array_filter($matches,fn($p)=>$p['condiciones']!==''&&preg_match('/(?:^| )'.preg_quote(cp_fold($p['condiciones']),'/').'(?: |$)/u',$q)));
    if($conditions)$matches=$conditions;
    $total=count($matches);$limit=5;$now=time();$blocks=[];
    if($total>1)$blocks[]='Encontré '.$total.' opciones. Última cotización y comparación de cada una:';
    foreach(array_slice($matches,0,$limit) as $p)$blocks[]=implode("\n",cp_price_lines($db,$p,$settings,$now));
    if($total>$limit)$blocks[]='Se muestran '.$limit.' de '.$total.' opciones. Agrega la localidad o las condiciones a tu consulta para acotar.';
    if(!empty($missing))$blocks[]='Sin cotizaciones en: '.implode(', ',array_map('cp_market_label',$missing)).'.';
    if($total>1){
        $p=$matches[0];
        $example='Asistente, precio del '.mb_strtolower($p['producto']);
        $example.=$p['mercado']==='Sin especificar'?' sin localidad':' en '.$p['mercado'];
        if($p['condiciones']!=='')$example.=' '.$p['condiciones'];
        $blocks[]='Para consultar una opción: '.$example;
    }
    $blocks[]='Cada opción se compara con su propio histórico. Referencia: mediana de los precios medianos diarios del período anterior a la fecha de la cotización.';
    $blocks[]='Confirma calidad, disponibilidad y flete antes de comprar. El precio publicado no acredita una compra realizada.';
    return implode("\n\n",$blocks);
}
