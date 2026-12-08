<?php
function sg_chat_owner(mysqli $db,int $id,array $user): ?array {
    $sql='SELECT * FROM conversaciones WHERE id=? AND (usuario=?'.($user['role']==='admin'?" OR usuario NOT LIKE 'cuenta:%'":'').')';
    $q=$db->prepare($sql);$q->bind_param('is',$id,$user['id']);$q->execute();$row=$q->get_result()->fetch_assoc();$q->close();return $row?:null;
}
function sg_chat_history_api(mysqli $db,array $user): bool {
    $action=$_POST['accion'] ?? '';
    if ($action==='listar_conversaciones') {
        $sql='SELECT id,titulo,documento,actualizado,CASE WHEN usuario LIKE \'cuenta:%\' THEN 0 ELSE 1 END AS anterior FROM conversaciones WHERE (usuario=?'.($user['role']==='admin'?" OR usuario NOT LIKE 'cuenta:%'":'').') ORDER BY actualizado DESC LIMIT 50';
        $q=$db->prepare($sql);$q->bind_param('s',$user['id']);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();sg_json(['ok'=>true,'conversaciones'=>$rows]);
    }
    if ($action==='nueva_conversacion') {
        $document=is_string($_POST['documento'] ?? null)?$_POST['documento']:'';$compare=is_string($_POST['documento_comparar'] ?? null)?$_POST['documento_comparar']:'';
        if (($document && !sg_current($document)) || ($compare && (!$document||$compare===$document||!sg_current($compare)))) sg_json(['ok'=>false,'error'=>'Selecciona documentos disponibles.'],400);
        $title=mb_substr(trim((string)($_POST['titulo'] ?? 'Nueva conversación')),0,200);$q=$db->prepare('INSERT INTO conversaciones(usuario,titulo,documento,documento_comparar) VALUES(?,?,?,?)');$q->bind_param('ssss',$user['id'],$title,$document,$compare);$q->execute();$id=$q->insert_id;$q->close();sg_json(['ok'=>true,'id'=>$id]);
    }
    if (in_array($action,['cargar_mensajes','guardar_mensaje','actualizar_titulo','eliminar_conversacion'],true)) {
        $id=(int)($_POST[$action==='guardar_mensaje'?'conv_id':'id'] ?? 0);$conv=sg_chat_owner($db,$id,$user);if(!$conv)sg_json(['ok'=>false,'error'=>'La conversación no está disponible para tu cuenta.'],404);
        if ($action==='cargar_mensajes') {
            $q=$db->prepare('SELECT rol,contenido,referencias_json,creado_en FROM mensajes WHERE conversacion_id=? ORDER BY creado_en,id');$q->bind_param('i',$id);$q->execute();$rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
            foreach($rows as &$r){$r['referencias']=json_decode($r['referencias_json'] ?? '[]',true)?:[];unset($r['referencias_json']);}unset($r);$conv['anterior']=!str_starts_with((string)$conv['usuario'],'cuenta:');unset($conv['usuario']);sg_json(['ok'=>true,'conversacion'=>$conv,'mensajes'=>$rows]);
        }
        if ($action==='guardar_mensaje') {
            $role=(string)($_POST['rol'] ?? '');$content=mb_substr((string)($_POST['contenido'] ?? ''),0,16000);if(!in_array($role,['user','assistant'],true)||$content==='')sg_json(['ok'=>false,'error'=>'Mensaje no válido.'],400);
            $refs=sg_safe_references(json_decode((string)($_POST['referencias'] ?? '[]'),true));$json=json_encode($refs,JSON_UNESCAPED_UNICODE);$q=$db->prepare('INSERT INTO mensajes(conversacion_id,rol,contenido,referencias_json) VALUES(?,?,?,?)');$q->bind_param('isss',$id,$role,$content,$json);$q->execute();$q->close();$q=$db->prepare('UPDATE conversaciones SET actualizado=NOW() WHERE id=?');$q->bind_param('i',$id);$q->execute();$q->close();sg_json(['ok'=>true]);
        }
        if ($action==='actualizar_titulo') {$title=mb_substr(trim((string)($_POST['titulo'] ?? '')),0,200);$q=$db->prepare('UPDATE conversaciones SET titulo=? WHERE id=?');$q->bind_param('si',$title,$id);$q->execute();$q->close();sg_json(['ok'=>true]);}
        $db->begin_transaction();try{$q=$db->prepare('DELETE FROM mensajes WHERE conversacion_id=?');$q->bind_param('i',$id);$q->execute();$q->close();$q=$db->prepare('DELETE FROM conversaciones WHERE id=?');$q->bind_param('i',$id);$q->execute();$q->close();$db->commit();}catch(Throwable $e){$db->rollback();throw $e;}sg_json(['ok'=>true]);
    }
    if ($action==='listar_indexados') {
        sg_admin($user);$docs=[];foreach(sg_documents() as $doc)if(!$doc['archived'])$docs[]=['nombre'=>$doc['name'],'area'=>$doc['area'],'chunks'=>'—','ids'=>[$doc['id']]];sg_json(['ok'=>true,'documentos'=>$docs]);
    }
    if ($action==='eliminar_doc') {
        sg_admin($user);$name=is_string($_POST['nombre'] ?? null)?$_POST['nombre']:'';$doc=sg_document($name);if(!$doc)sg_json(['ok'=>false,'error'=>'Documento no disponible.'],404);
        sg_archive_document($doc,$user,true);sg_json(['ok'=>true,'archivado'=>true]);
    }
    return false;
}
