<?php
declare(strict_types=1);

function catalogoTrabajoChat(): array {
    static $catalog;
    return $catalog ??= json_decode((string)file_get_contents(__DIR__.'/chat_busqueda_catalogo.json'),true,64,JSON_THROW_ON_ERROR);
}

function terminoTrabajoChat(string $text,string $group): string {
    $q=' '.normalizarPublicoChat($text).' ';$found=[];
    foreach(catalogoTrabajoChat()[$group] as $id=>$item)foreach($item['aliases'] as $alias){
        $word=normalizarPublicoChat($alias);
        if(str_contains($q,' '.$word.' '))$found[$id]=max($found[$id] ?? 0,strlen($word));
    }
    arsort($found,SORT_NUMERIC);return array_key_first($found) ?? '';
}

function quiereBuscarChat(string $question): bool {
    return preg_match('/\b(busc[a-z]*|investig[a-z]*|internet|web|actual[a-z]*|proveedor[a-z]*|distribuidor[a-z]*|fabricante[a-z]*|cotiz[a-z]*|comprar|adquirir|venden|precio[a-z]*|costo[a-z]*|disponibilidad|enlace[a-z]*|fuentes|sitios)\b/',normalizarPublicoChat($question))===1;
}

function temaCompraChat(string $question,string $context=''): string {
    $object=terminoTrabajoChat($question,'objects');
    $prior=terminoTrabajoChat($context,'objects');
    if(!$object&&$prior&&preg_match('/\b(y|ellos|esas|esos|opciones|alternativas|proveedores|cual|cuales|donde|material|acero|plastico|madera)\b/',normalizarPublicoChat($question)))$object=$prior;
    if(!$object||(!quiereBuscarChat($question)&&!quiereBuscarChat($context)))return '';
    $city=terminoTrabajoChat($question,'cities') ?: terminoTrabajoChat($context,'cities') ?: 'mexico';
    $material=terminoTrabajoChat($question,'materials');
    // Several requested alternatives must not be reduced to one material.
    $combined=normalizarPublicoChat($question);
    if(preg_match('/plast[a-z]*.*(?:metal|madera)|(?:metal|madera).*plast[a-z]*/',$combined))$material='general';
    return 'compra:'.$object.':'.$city.':'.($material ?: 'general');
}

function descriptorCompraChat(string $topic): ?array {
    if(!str_starts_with($topic,'compra:'))return null;
    $c=catalogoTrabajoChat();
    if(!preg_match('/^compra:([a-z_]+):([a-z_]+):([a-z_]+)$/D',$topic,$m)||!isset($c['objects'][$m[1]],$c['cities'][$m[2]],$c['materials'][$m[3]]))throw new InvalidArgumentException('Tema de compra no válido.');
    $query=trim('proveedores fabricantes '.$c['objects'][$m[1]]['query'].' '.$c['materials'][$m[3]]['query'].' '.$c['cities'][$m[2]]['query']);
    $query=preg_replace('/\s+/',' ',$query);
    return ['id'=>$topic,'query'=>$query,'label'=>$c['objects'][$m[1]]['label'].' · '.$c['cities'][$m[2]]['query'],'type'=>'compras','commercial'=>true];
}

function validarConsultaExplicitaChat(string $query): string {
    $query=trim(preg_replace('/\s+/u',' ',$query));
    if(mb_strlen($query)<5||mb_strlen($query)>160||!preg_match('/^[\p{L} ]+$/uD',$query))throw new InvalidArgumentException('En la búsqueda pública escribe solo palabras del tema, producto y ciudad; sin cifras, códigos, enlaces ni datos internos.');
    $q=normalizarPublicoChat($query);
    if(preg_match('/\b(confidencial|interno|interna|password|contrasena|clave|token|correo|telefono|domicilio|empleado|expediente|nomina|lote|factura|pedido|cliente|nuestro|nuestra|empresa|archivo|documento)\b/',$q))throw new InvalidArgumentException('Usa únicamente términos públicos generales, sin identificar personas, archivos ni operaciones de la empresa.');
    return $query;
}

function descriptorExplicitoChat(string $query): array {
    $query=validarConsultaExplicitaChat($query);
    return ['id'=>'publica:'.hash('sha256',$query),'query'=>$query,'label'=>$query,'type'=>'publica','commercial'=>true,'explicit'=>true];
}

// Búsqueda libre (05/11/2026): convierte una pregunta en términos públicos para «Complementar con internet».
// Solo salen palabras: nunca cifras, enlaces, correos, documentos ni historial. Después,
// validarConsultaExplicitaChat aplica los mismos filtros de datos internos que «Términos públicos».
function consultaLibreChat(string $question): string {
    $q=preg_replace('/^\[Fotograf[ií]as? adjuntas?:[^\n]*\]\s*/u','',$question) ?? '';
    $n=normalizarPublicoChat($q);
    // Tipo de cambio: la consulta es fija (no lleva texto de la pregunta), por eso se resuelve antes del filtro de nombres.
    // 05/11/2026: «a pesos», «pesos mexicanos» o «MXN» también piden el tipo de cambio (del dólar, salvo que diga euro).
    $moneda=preg_match('/\b(dolar|dolares|usd|euro|euros)\b/',$n)===1;
    $pesos=preg_match('/\b(peso|pesos|mxn|convert[a-z]*|cambio)\b/',$n)===1;
    if(str_contains($n,'tipo de cambio')||($moneda&&$pesos)||preg_match('/\b(a pesos|pesos mexicanos|mxn)\b/',$n)===1){
        return validarConsultaExplicitaChat('tipo de cambio '.(preg_match('/\beuros?\b/',$n)?'euro':'dolar').' peso mexicano hoy');
    }
    // Nombres del grupo y sus razones sociales: no salen a internet.
    if(preg_match('/\b(moy|gem|pcb|ck28|k28|agroespecias|maximoy)\b/',$n))throw new InvalidArgumentException('La pregunta menciona a la empresa; no se envía a internet.');
    $q=preg_replace('~https?://\S+|\S+@\S+~u',' ',$q) ?? '';
    $q=preg_replace('/[^\p{L}\s]+/u',' ',$q) ?? '';
    $vacias=['a','al','de','del','el','la','las','los','lo','un','una','unos','unas','y','o','u','e','en','con','por','para','que','qué','me','te','se','mi','tu','su','sus','favor','puedes','podrias','podrías','dime','quiero','necesito','ayudame','ayúdame','hola','gracias','oye','porfa','sobre','cual','cuál','cuales','cuáles','como','cómo','cuanto','cuánto','cuanta','cuánta','cuantos','cuántos','es','son','hay','esta','está','este','eso','esto'];
    $palabras=[];
    foreach(preg_split('/\s+/u',trim($q)) ?: [] as $palabra){
        if(mb_strlen($palabra)<2||in_array(mb_strtolower($palabra,'UTF-8'),$vacias,true))continue;
        $palabras[]=$palabra;
        if(count($palabras)>=12)break;
    }
    $consulta=implode(' ',$palabras);
    if(mb_strlen($consulta)>160)$consulta=preg_replace('/\s+\S*$/u','',mb_substr($consulta,0,160)) ?? '';
    return validarConsultaExplicitaChat($consulta);
}
function estadoInternetChat(array $web): string {
    if($web['ok'] ?? false)return 'Se consultaron las fuentes web [W] adjuntas. Solo presenta datos actuales, proveedores y enlaces respaldados por esos extractos. Una página de proveedor es una declaración comercial, no una certificación independiente; no confirma stock, precio, capacidad ni idoneidad de compra si el extracto no los acredita.';
    if($web['desactivada'] ?? false)return 'Internet está desactivado. Puedes orientar con conocimiento general, pero no afirmes haber buscado ni dar como actuales precios, proveedores, contactos o disponibilidad sin verificar.';
    if($web['innecesaria'] ?? false)return 'Esta respuesta no ha requerido una consulta web. Contesta con conocimiento general y contexto; no afirmes haber buscado.';
    return 'La búsqueda web no pudo verificarse en esta consulta. Responde lo que sí se pueda con el contexto y conocimiento general; no inventes proveedores, enlaces, resultados de búsqueda ni datos actuales. El estado de búsqueda se mostrará por separado en la interfaz: no repitas encabezados ni avisos de Internet en tu respuesta.';
}

function presupuestoRespuestaChat(array $request,string $question,array $web=[],bool $visual=false): int {
    $choice=$request['extension'] ?? 'auto';
    if(!in_array($choice,['auto','breve','detallada'],true))throw new InvalidArgumentException('Selecciona una extensión de respuesta válida.');
    if($choice==='breve')return 350;
    if($choice==='detallada')return $visual?600:900;
    if(($web['ok'] ?? false)&&in_array($web['tipo_publico'] ?? '',['compras','publica'],true))return $visual?600:900;
    if(preg_match('/compara|comparacion|detall|paso a paso|analiza|alternativas/',normalizarPublicoChat($question)))return 600;
    return 500;
}

function resolverConversacionLibreChat(string $question,array $history,array $web,array $request): array {
    global $MODELO;
    $content=estadoInternetChat($web).contextoPublicoChat($web)."\n\nPREGUNTA ACTUAL:\n".$question;
    $messages=mensajesAnaliticosChat($content,$history,12000);
    $result=llamarGroq($MODELO,$messages,75,null,presupuestoRespuestaChat($request,$question,$web));
    if(isset($result['error']))return ['error'=>$result['error'],'retry_after'=>(int)($result['retry_after'] ?? 0)];
    return ['respuesta'=>respuestaConFuentesChat($result['texto'],$web),'referencias'=>[],'documentos_consultados'=>[],
        'conversacion_libre'=>true,'rag_usado'=>false,'uso_tokens'=>$result['uso_tokens'] ?? [],
        'intentos_generacion'=>!empty($result['reintento_compacto'])?2:1]+datosWebChat($web);
}
