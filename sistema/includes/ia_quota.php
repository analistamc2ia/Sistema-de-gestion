<?php
declare(strict_types=1);
require_once __DIR__.'/app.php';

function sg_ia_models(): array {
    return [
        'openai/gpt-oss-120b'=>['nombre'=>'Asistente','modelo_corto'=>'GPT OSS · 120B','descripcion'=>'Preguntas y resúmenes de texto en el chat'],
        'qwen/qwen3.8-27b'=>['nombre'=>'Fotografías y documentos','modelo_corto'=>'Qwen 3.8 · 27B','descripcion'=>'Fotografías, documentos con imágenes, reportes, WhatsApp y respaldo del asistente'],
        'openai/gpt-oss-20b'=>['nombre'=>'Búsquedas en internet','modelo_corto'=>'GPT OSS · 20B','descripcion'=>'Consultas de información pública'],
    ];
}
function sg_ia_can_view(array $user): bool {return in_array($user['role']??'', ['admin','gerente'],true);}
function sg_ia_integer(mixed $value,int $min=0,int $max=1000000000): ?int {
    return is_int($value)&&$value>=$min&&$value<=$max?$value:null;
}
function sg_ia_metric(mixed $value,int $observed): ?array {
    if(!is_array($value))return null;
    $limit=sg_ia_integer($value['limite']??null,1);
    $remaining=sg_ia_integer($value['restante']??null);
    if($limit===null||$remaining===null||$remaining>$limit)return null;
    $reset=sg_ia_integer($value['reinicio_segundos']??null,0,172800);
    return ['limite'=>$limit,'restante'=>$remaining,'reinicio_en'=>$reset===null?null:$observed+$reset];
}
function sg_ia_validate(array $input,int $now): array {
    $model=$input['modelo']??null;
    if(!is_string($model)||!isset(sg_ia_models()[$model]))throw new InvalidArgumentException('Modelo de cuota no válido.');
    $observed=sg_ia_integer($input['observado_en']??null,$now-172800,$now+60);
    $status=sg_ia_integer($input['http_status']??null,100,599);
    if($observed===null||$status===null)throw new InvalidArgumentException('Lectura de cuota no válida.');
    $rpd=sg_ia_metric($input['rpd']??null,$observed);
    $tpm=sg_ia_metric($input['tpm']??null,$observed);
    $retry=$status===429?sg_ia_integer($input['retry_after']??null,1,86400):null;
    if($rpd===null&&$tpm===null&&$retry===null)throw new InvalidArgumentException('No hay datos de cuota válidos.');
    return ['modelo'=>$model,'observado_en'=>$observed,'http_status'=>$status,'rpd'=>$rpd,'tpm'=>$tpm,'esperar_hasta'=>$retry===null?null:$observed+$retry];
}
function sg_ia_read_unlocked(string $root): array {
    if(sg_platform_uses_mysql($root)) {
        $db=sg_platform_connect(sg_platform_config());sg_platform_ready($db);$models=[];
        foreach($db->query('SELECT modelo,datos FROM ia_cuotas') as $row)$models[$row['modelo']]=json_decode($row['datos'],true,32,JSON_THROW_ON_ERROR);
        return $models;
    }
    $path=$root.'/cuotas-ia.json';
    if(!is_file($path))return [];
    $raw=file_get_contents($path,false,null,0,32769);
    if(!is_string($raw)||strlen($raw)>32768)throw new RuntimeException('Registro de cuota no disponible.');
    $data=json_decode($raw,true);
    if(!is_array($data)||($data['version']??null)!==1||!is_array($data['modelos']??null))throw new RuntimeException('Registro de cuota no disponible.');
    return $data['modelos'];
}
function sg_ia_record(string $root,array $input,?int $now=null): bool {
    $now??=time();$entry=sg_ia_validate($input,$now);
    sg_platform_uses_mysql($root);
    $lock=fopen($root.'/cuotas-ia.lock','c');
    if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('No se pudo guardar la lectura.');
    try {
        $models=sg_ia_read_unlocked($root);$prior=$models[$entry['modelo']]??null;
        // Delayed callbacks cannot replace a newer observation. At the same
        // instant, preserve a 429 over a successful parallel response.
        if($prior&&($prior['observado_en']>$entry['observado_en']||($prior['observado_en']===$entry['observado_en']&&$prior['http_status']===429&&$entry['http_status']!==429)))return false;
        $models[$entry['modelo']]=$entry;
        $models=array_intersect_key($models,sg_ia_models());
        if(sg_platform_uses_mysql($root)) {
            $db=sg_platform_connect(sg_platform_config());sg_platform_ready($db);
            $db->prepare('INSERT INTO ia_cuotas(modelo,datos) VALUES(?,?) ON DUPLICATE KEY UPDATE datos=VALUES(datos)')->execute([$entry['modelo'],json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
            return true;
        }
        $temp=tempnam($root,'.ia-cuota-');
        if($temp===false)throw new RuntimeException('No se pudo guardar la lectura.');
        try {
            if(file_put_contents($temp,json_encode(['version'=>1,'modelos'=>$models],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))===false||!rename($temp,$root.'/cuotas-ia.json'))throw new RuntimeException('No se pudo guardar la lectura.');
        } finally {if(is_file($temp))unlink($temp);}
        return true;
    } finally {flock($lock,LOCK_UN);fclose($lock);}
}
function sg_ia_report(string $root,?int $now=null): array {
    $now??=time();$models=[];$readable=true;
    try {$stored=sg_ia_read_unlocked($root);}catch(Throwable){$stored=[];$readable=false;}
    foreach(sg_ia_models() as $id=>$details){
        $entry=$stored[$id]??null;$age=$entry?max(0,$now-(int)$entry['observado_en']):null;
        $expired=$age!==null&&$age>=86400;
        $wait=$entry['esperar_hasta']??null;
        $state=!$entry||$expired?'sin_lectura':($wait&&$wait>$now?'pausa':(($entry['http_status']??200)>=400?'incidencia':'observado'));
        $models[]=$details+['id'=>$id,'estado'=>$state,'observado_en'=>$entry['observado_en']??null,'lectura_antigua'=>$age!==null&&$age>120,'rpd'=>$expired?null:($entry['rpd']??null),'tpm'=>$expired?null:($entry['tpm']??null),'esperar_hasta'=>$wait,'tokens_diarios_restantes'=>null];
    }
    return ['ok'=>true,'servidor_ahora'=>$now,'registro_disponible'=>$readable,'modelos'=>$models];
}
