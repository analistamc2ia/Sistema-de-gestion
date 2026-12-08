<?php
declare(strict_types=1);

function cp_group_id(string $id): bool {return (bool)preg_match('/^\d{5,30}(?:-\d{5,20})?@g\.us$/D',$id);}
function cp_group_schema(PDO $db): void {
    if(!cp_is_mysql($db))$db->exec("CREATE TABLE IF NOT EXISTS cp_grupos (
        id TEXT PRIMARY KEY, nombre TEXT NOT NULL, captura INTEGER NOT NULL DEFAULT 0,
        respuestas INTEGER NOT NULL DEFAULT 0, autorizado INTEGER NOT NULL DEFAULT 0,
        captura_desde INTEGER NOT NULL DEFAULT 0, respuestas_desde INTEGER NOT NULL DEFAULT 0,
        revision INTEGER NOT NULL DEFAULT 1, ultimo_evento INTEGER NOT NULL DEFAULT 0);");
    $raw=cp_q($db,'SELECT datos FROM cp_config WHERE id=1')->fetchColumn();
    if($raw)cp_group_seed($db,json_decode($raw,true,32,JSON_THROW_ON_ERROR));
}
function cp_group_seed(PDO $db,array $settings): void {
    $id=(string)($settings['group_id']??'');if(!cp_group_id($id))return;
    // Preserve the original group and cutoffs. Never enable groups discovered later.
    $since=max(1,(int)($settings['since']??time()));
    cp_upsert($db,'cp_grupos',[
        'id'=>$id,'nombre'=>$settings['group_name']??$id,'captura'=>1,'respuestas'=>1,'autorizado'=>$since,
        'captura_desde'=>$since,'respuestas_desde'=>(int)($settings['green_since']??$since),
        'ultimo_evento'=>(int)cp_q($db,'SELECT ultimo_evento FROM cp_control WHERE id=1')->fetchColumn()
    ],['id'],[]);
}
function cp_groups(PDO $db,bool $authorizedOnly=false): array {
    return cp_q($db,'SELECT * FROM cp_grupos'.($authorizedOnly?' WHERE autorizado>0':'').' ORDER BY autorizado DESC,nombre,id')->fetchAll();
}
function cp_group(PDO $db,string $id): ?array {
    return cp_q($db,'SELECT * FROM cp_grupos WHERE id=?',[$id])->fetch()?:null;
}
function cp_group_discover(PDO $db,array $groups): void {
    cp_begin($db);
    try{
        foreach($groups as $g){
            if(!cp_group_id((string)($g['id']??'')))throw new InvalidArgumentException('Grupo no válido.');
            $name=mb_substr(trim((string)($g['name']??'')),0,200)?:$g['id'];
            cp_upsert($db,'cp_grupos',['id'=>$g['id'],'nombre'=>$name],['id'],['nombre']);
        }
        cp_commit($db);
    }catch(Throwable $e){cp_rollback($db);throw $e;}
}
function cp_group_save(PDO $db,string $id,bool $capture,bool $replies,string $actor,?int $now=null): void {
    $now=$now??time();cp_begin($db);
    try{
        $old=cp_group($db,$id);if(!$old)throw new InvalidArgumentException('Actualiza la lista y selecciona un grupo disponible.');
        $new=$old;$new['captura']=(int)$capture;$new['respuestas']=(int)$replies;
        if($capture&&!$old['captura'])$new['captura_desde']=$now;
        if($replies&&!$old['respuestas'])$new['respuestas_desde']=$now;
        if(($capture||$replies)&&!$old['autorizado'])$new['autorizado']=$now;
        if($old['captura']!==$new['captura']||$old['respuestas']!==$new['respuestas'])$new['revision']++;
        cp_q($db,'UPDATE cp_grupos SET captura=?,respuestas=?,autorizado=?,captura_desde=?,respuestas_desde=?,revision=? WHERE id=?',[
            $new['captura'],$new['respuestas'],$new['autorizado'],$new['captura_desde'],$new['respuestas_desde'],$new['revision'],$id]);
        cp_q($db,'INSERT INTO cp_auditoria(actor,accion,anterior,nuevo,creado) VALUES(?,?,?,?,?)',[
            $actor,'configurar_grupo',json_encode($old,JSON_UNESCAPED_UNICODE),json_encode($new,JSON_UNESCAPED_UNICODE),$now]);
        cp_commit($db);
    }catch(Throwable $e){cp_rollback($db);throw $e;}
}
function cp_scope(PDO $db,string $requested): array {
    $groups=cp_groups($db,true);$ids=array_column($groups,'id');
    if($requested==='all')return $groups;
    if(!in_array($requested,$ids,true))throw new InvalidArgumentException('Selecciona un grupo autorizado o todos los grupos.');
    return array_values(array_filter($groups,fn($g)=>$g['id']===$requested));
}
function cp_scope_sql(array $groups): array {
    $ids=array_column($groups,'id');
    return [$ids?'m.grupo IN ('.implode(',',array_fill(0,count($ids),'?')).')':'0=1',$ids];
}
function cp_scoped_detail(PDO $db,int $id,array $groups): ?array {
    [$where,$params]=cp_scope_sql($groups);$params[]=$id;
    $row=cp_q($db,"SELECT o.*,m.grupo,m.nombre,m.autor,m.texto,m.publicado FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE $where AND o.id=?",$params)->fetch();
    if(!$row)return null;
    $names=array_column($groups,'nombre','id');$row['group_name']=$names[$row['grupo']];
    $row['date']=cp_date((int)$row['publicado'])->format('d/m/Y H:i');return $row;
}
function cp_dashboard(PDO $db,array $settings,array $input): array {
    $selection=(string)($input['group']??$settings['group_id']);$groups=cp_scope($db,$selection);
    [$scope,$scopeParams]=cp_scope_sql($groups);$names=array_column($groups,'nombre','id');
    // Keep each chart and comparison tied to one source, even in the all-groups view.
    $catalog=cp_q($db,"SELECT o.serie,MIN(o.producto) producto,MIN(o.mercado) mercado,MIN(o.condiciones) condiciones,m.grupo,COUNT(*) cantidad,MAX(m.publicado) ultima
        FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE $scope AND o.estado='valido'
        GROUP BY o.serie,m.grupo ORDER BY producto,mercado,condiciones,m.grupo",$scopeParams)->fetchAll();
    foreach($catalog as &$item){$item['key']=hash('sha256',$item['grupo'].'|'.$item['serie']);$item['group_name']=$names[$item['grupo']];}unset($item);
    $selected=$catalog[0]??['key'=>'','serie'=>'','grupo'=>'','group_name'=>''];
    foreach($catalog as $item)if($item['key']===($input['series']??'')){$selected=$item;break;}
    $today=cp_date(time());$from=(string)($input['from']??$today->modify('-29 days')->format('Y-m-d'));
    $to=(string)($input['to']??$today->format('Y-m-d'));$unit=(string)($input['unit']??'day');
    $history=cp_history($db,$selected['serie'],$selected['grupo'],$from,$to,$unit);
    $comparison=cp_comparison($db,$selected['serie'],$selected['grupo'],$settings,time());
    $counts=cp_q($db,"SELECT COUNT(*) total,COUNT(DISTINCT CASE WHEN o.estado='valido' THEN o.clave END) productos,
        SUM(o.estado='valido') validos,SUM(o.estado='pendiente') pendientes,
        SUM(o.estado<>'descartado' AND o.mercado='Sin especificar') sin_localidad,MAX(m.recibido) ultima
        FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE $scope",$scopeParams)->fetch();
    $pending=($input['pending']??'0')==='1';$unassigned=($input['unassigned']??'0')==='1';
    $page=max(1,min(100000,(int)($input['page']??1)));$where=$scope." AND o.estado<>'descartado'";$params=$scopeParams;
    if($pending)$where.=" AND o.estado='pendiente'";
    if($unassigned)$where.=" AND o.mercado='Sin especificar'";
    if(!$pending&&!$unassigned){
        $where.=' AND o.serie=? AND m.grupo=? AND m.publicado>=? AND m.publicado<?';
        array_push($params,$selected['serie'],$selected['grupo'],(new DateTimeImmutable($from.' 00:00:00',new DateTimeZone('America/Mexico_City')))->getTimestamp(),
            (new DateTimeImmutable($to.' 00:00:00',new DateTimeZone('America/Mexico_City')))->modify('+1 day')->getTimestamp());
    }
    $total=(int)cp_q($db,"SELECT COUNT(*) FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE $where",$params)->fetchColumn();
    $rows=cp_q($db,"SELECT o.id,o.producto,o.precio,o.estado,o.mercado,o.motivo,m.grupo,m.nombre,m.publicado FROM cp_ofertas o JOIN cp_mensajes m ON m.id=o.mensaje WHERE $where ORDER BY m.publicado DESC,o.id DESC LIMIT 30 OFFSET ".(($page-1)*30),$params)->fetchAll();
    foreach($rows as &$row){$row['date']=cp_date((int)$row['publicado'])->format('d/m/Y H:i');$row['group_name']=$names[$row['grupo']];}unset($row);
    $last=$groups?max(array_column($groups,'ultimo_evento')):0;
    $earliest=cp_q($db,"SELECT MIN(m.publicado) FROM cp_mensajes m WHERE $scope",$scopeParams)->fetchColumn();
    $capturing=count(array_filter($groups,fn($g)=>(bool)$g['captura']));
    return ['ok'=>true,'groups'=>cp_groups($db,true),'group'=>$selection,'chart_group'=>$selected['group_name'],
        'catalog'=>$catalog,'series'=>$selected['key'],'history'=>$history,'comparison'=>$comparison,'counts'=>$counts,'rows'=>$rows,'page'=>$page,'total'=>$total,
        'capture'=>['enabled'=>$settings['enabled']&&$capturing>0,
            'group'=>$selection==='all'?'Todos los grupos autorizados':($groups[0]['nombre']??''),
            'active_groups'=>$settings['enabled']?$capturing:0,'total_groups'=>count($groups),
            'since'=>cp_date((int)$settings['since'])->format('d/m/Y H:i'),'last_event'=>$last?cp_date((int)$last)->format('d/m/Y H:i'):null],
        'earliest_date'=>$earliest?cp_date((int)$earliest)->format('Y-m-d'):$today->format('Y-m-d'),
        'rules'=>['minimum'=>$settings['minimum'],'discount'=>$settings['discount']]];
}
