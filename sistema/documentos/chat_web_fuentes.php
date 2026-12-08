<?php
declare(strict_types=1);

function ipPublicaWebChat(string $ip): bool {
    return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false;
}

function resolverUrlPublicaChat(string $base,string $relative): string {
    if (str_starts_with($relative,'https://') || str_starts_with($relative,'http://')) return $relative;
    if (str_starts_with($relative,'//')) return 'https:'.$relative;
    $parts=parse_url($base);$origin='https://'.($parts['host'] ?? '');
    if (str_starts_with($relative,'/')) return $origin.$relative;
    return $origin.rtrim(str_replace('\\','/',dirname($parts['path'] ?? '/')),'/').'/'.$relative;
}

function descargarPaginaPublicaChat(string $url,bool $commercial=false): ?array {
    for ($redirect=0;$redirect<3;$redirect++) {
        if (!validarFuentePublicaChat(['url'=>$url],$commercial)) return null;
        $host=(string)parse_url($url,PHP_URL_HOST);
        $addresses=@gethostbynamel($host);
        if (!$addresses) return null;
        // Pin the checked public address, and check every redirect separately.
        // This prevents a retrieved URL from accessing the LAN or localhost.
        foreach ($addresses as $ip) if (!ipPublicaWebChat($ip)) return null;
        $html='';$location='';$contentType='';
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE=>[$host.':443:'.$addresses[0]],CURLOPT_PROXY=>'',
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERAGENT=>'SistemaGestion/1.0 (lectura de fuentes publicas)',
            CURLOPT_HTTPHEADER=>['Accept: text/html,application/xhtml+xml,text/plain','Accept-Language: es,en;q=0.8'],
            CURLOPT_HEADERFUNCTION=>static function($handle,string $header)use(&$location,&$contentType):int {
                if (stripos($header,'Location:')===0) $location=trim(substr($header,9));
                if (stripos($header,'Content-Type:')===0) $contentType=trim(substr($header,13));
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$html):int {
                if (strlen($html)+strlen($chunk)>2000000) return 0;   // 05/11/2026: antes 550 KB; muchas páginas de noticias pesan más
                $html.=$chunk;return strlen($chunk);
            },
        ]);
        $success=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if ($success===false) return null;
        if (in_array($code,[301,302,303,307,308],true) && $location!=='') {$url=resolverUrlPublicaChat($url,$location);continue;}
        if ($code!==200 || !preg_match('~^(text/html|application/xhtml\+xml|text/plain)\b~i',$contentType) || trim($html)==='') return null;
        return ['url'=>$url,'html'=>$html];
    }
    return null;
}

function extraerPaginaPublicaChat(array $page,array $descriptor): ?array {
    if (!is_string($page['html'] ?? null) || strlen($page['html'])>2000000 || !validarFuentePublicaChat(['url'=>$page['url'] ?? ''],!empty($descriptor['commercial']))) return null;
    $old=libxml_use_internal_errors(true);
    $doc=new DOMDocument();
    try {$loaded=$doc->loadHTML('<?xml encoding="UTF-8">'.$page['html'],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);}
    finally {libxml_clear_errors();libxml_use_internal_errors($old);}
    if (!$loaded) return null;
    $xpath=new DOMXPath($doc);
    $remove='//script|//style|//noscript|//svg|//nav|//iframe|//form'.(empty($descriptor['commercial'])?'|//header|//footer':'');
    foreach ($xpath->query($remove) as $node) $node->parentNode?->removeChild($node);
    $title=trim((string)$xpath->evaluate('string(//title)'));
    // Supplier homepages often contain several <article> cards. Choosing the
    // first card can hide the actual product and service-area paragraphs.
    $scope=$xpath->query('//main')->item(0) ?: $doc->getElementsByTagName('body')->item(0) ?: $doc->documentElement;
    $blocks=[];$seen=[];$index=0;
    foreach ($xpath->query('.//p|.//li|.//dd|.//td|.//h1|.//h2|.//h3|.//div[contains(@class,"abstract")]', $scope) as $node) {
        $text=trim(preg_replace('/\s+/u',' ',(string)$node->textContent));
        if (mb_strlen($text)<35 || isset($seen[$text])) continue;
        $seen[$text]=true;
        $segments=mb_strlen($text)<=1400?[$text]:(preg_split('/(?<=[.!?])\s+(?=[A-ZÁÉÍÓÚ])/u',$text) ?: []);
        foreach ($segments as $sentence) {
            if (mb_strlen($sentence)<35) continue;
            $sentenceKey='sentence:'.$sentence;
            if(isset($seen[$sentenceKey]))continue;$seen[$sentenceKey]=true;
            $norm=normalizarPublicoChat($sentence);$score=0;
            foreach (array_unique(explode(' ',normalizarPublicoChat($descriptor['query']))) as $word) if (strlen($word)>4 && str_contains($norm,$word)) $score+=2;
            if (($descriptor['aspect'] ?? '')==='origen' && preg_match('/native|origin|ancient|histor|cultivat|antigu|egyp|roman|assyr|asir|nativ/',$norm)) $score+=6;
            if (preg_match('/copyright|privacy policy|cookie|all rights reserved|subscribe|taxonomy|homotypic|synonym|first published|bibliography/',$norm)) $score-=5;
            if ($score>0) $blocks[]=['text'=>mb_substr($sentence,0,1100),'score'=>$score,'index'=>$index++];
        }
        if ($index>1000) break;
    }
    usort($blocks,fn($a,$b)=>$b['score']<=>$a['score']);
    $chosen=array_slice($blocks,0,4);
    usort($chosen,fn($a,$b)=>$a['index']<=>$b['index']);
    $excerpt='';foreach ($chosen as $block) {if(mb_strlen($excerpt.' '.$block['text'])>1300 && $excerpt!=='')continue;$excerpt.=($excerpt!==''?' ':'').$block['text'];}
    if (mb_strlen($excerpt)<70) return null;
    $related=[];
    // Kew exposes historical and usage details in a linked section, separate
    // from its short taxonomic summary. Follow only a link actually present.
    if (strtolower((string)parse_url($page['url'],PHP_URL_HOST))==='powo.science.kew.org' && ($descriptor['aspect'] ?? '')==='origen' && !str_contains($page['url'],'general-information')) {
        foreach ($xpath->query('//a[contains(@href,"general-information")]') as $link) {
            $target=resolverUrlPublicaChat($page['url'],$link->getAttribute('href'));
            if (validarFuentePublicaChat(['url'=>$target])) {$related[]=$target;break;}
        }
    }
    return ['url'=>$page['url'],'titulo'=>mb_substr(preg_replace('/[\r\n\[\]()]/u',' ',strip_tags($title ?: 'Fuente pública')),0,160),
            'extracto'=>$excerpt,'score'=>$blocks[0]['score'] ?? 0,'related'=>$related];
}

function evidenciaFuentesPublicasChat(array $sources,array $descriptor,?callable $fetch=null): array {
    $fetch ??= fn($url)=>descargarPaginaPublicaChat($url,!empty($descriptor['commercial']));$pages=[];$seen=[];
    foreach (array_slice($sources,0,3) as $source) {
        $url=$source['url'];if(isset($seen[$url]))continue;$seen[$url]=true;
        try {$raw=$fetch($url);$page=is_array($raw)?extraerPaginaPublicaChat($raw,$descriptor):null;} catch(Throwable) {$page=null;}
        if (!$page) continue;
        $pages[]=$page;
        foreach (array_slice($page['related'],0,1) as $related) {
            if(isset($seen[$related]))continue;$seen[$related]=true;
            try {$raw=$fetch($related);$extra=is_array($raw)?extraerPaginaPublicaChat($raw,$descriptor):null;} catch(Throwable) {$extra=null;}
            if($extra)$pages[]=$extra;
        }
        if(count($pages)>=3)break;
    }
    usort($pages,fn($a,$b)=>$b['score']<=>$a['score']);
    $pages=array_slice($pages,0,!empty($descriptor['commercial'])?3:2);$evidence=[];$used=[];
    foreach($pages as $i=>$page){$evidence[]='[W'.($i+1).'] '.$page['extracto'];$used[]=['url'=>$page['url'],'titulo'=>$page['titulo']];}
    return ['texto'=>implode("\n\n",$evidence),'fuentes'=>$used];
}
