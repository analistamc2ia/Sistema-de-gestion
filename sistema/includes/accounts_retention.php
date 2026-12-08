<?php
declare(strict_types=1);

function sg_users_trash_days(): int {return 30;}
function sg_users_trash_deadline(string $deleted): DateTimeImmutable {
    return (new DateTimeImmutable($deleted,new DateTimeZone('UTC')))->add(new DateInterval('P'.sg_users_trash_days().'D'));
}
function sg_users_trash_expired(string $deleted): bool {return sg_users_trash_deadline($deleted)->getTimestamp()<=time();}
function sg_users_purge_expired(bool $preview=false): array {
    if(PHP_SAPI!=='cli')throw new RuntimeException('La limpieza solo se ejecuta mediante el mantenimiento local.');
    $result=['ok'=>true,'retention_days'=>sg_users_trash_days(),'purged'=>0,'messages_purged'=>0,'conversations_purged'=>0,'remaining'=>0,'deferred'=>false,'preview'=>$preview];
    $cfg=sg_config();$db=sg_db();$locked=false;$lock='sg_users_trash_'.substr(hash('sha256',$cfg['mysql_database']),0,32);
    $cutoff=gmdate('Y-m-d H:i:s',time()-sg_users_trash_days()*86400);
    try {
        $q=$db->prepare('SELECT COUNT(*) FROM usuarios WHERE eliminado_en IS NOT NULL AND activo=0 AND eliminado_en<=?');$q->execute([$cutoff]);$result['remaining']=(int)$q->get_result()->fetch_row()[0];$q->close();
        if($preview||!$result['remaining'])return $result;
        $backup=$cfg['private_root'].'/ops/backup.lock';
        if(is_file($backup)&&filemtime($backup)>time()-7200){$result['deferred']=true;return $result;}
        $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);$locked=(int)$q->get_result()->fetch_row()[0]===1;$q->close();
        if(!$locked){$result['deferred']=true;return $result;}
        $q=$db->prepare('SELECT id FROM usuarios WHERE eliminado_en IS NOT NULL AND activo=0 AND eliminado_en<=? ORDER BY eliminado_en,id LIMIT 1000');$q->execute([$cutoff]);$candidates=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
        foreach($candidates as $candidate){
            if(is_file($backup)&&filemtime($backup)>time()-7200){$result['deferred']=true;break;}
            $db->begin_transaction();
            try {
                // Recheck under the row lock: a restored account is never purged.
                $q=$db->prepare('SELECT id,username FROM usuarios WHERE id=? AND eliminado_en IS NOT NULL AND activo=0 AND eliminado_en<=? FOR UPDATE');$q->execute([$candidate['id'],$cutoff]);$record=$q->get_result()->fetch_assoc();$q->close();
                if(!$record){$db->commit();continue;}
                // This permanent reservation prevents another account inheriting old ownership.
                $hash=hash('sha256',$record['username']);$q=$db->prepare('SELECT usuario_id FROM usuarios_nombres_reservados WHERE username_hash=?');$q->execute([$hash]);$reserved=$q->get_result()->fetch_assoc();$q->close();
                if(!$reserved||$reserved['usuario_id']!==$record['id'])throw new RuntimeException('No se confirmó la reserva de identidad.');
                $owner='cuenta:'.$hash;
                $q=$db->prepare('DELETE m FROM mensajes m INNER JOIN conversaciones c ON c.id=m.conversacion_id WHERE c.usuario=?');$q->execute([$owner]);$messages=$q->affected_rows;$q->close();
                $q=$db->prepare('DELETE FROM conversaciones WHERE usuario=?');$q->execute([$owner]);$conversations=$q->affected_rows;$q->close();
                sg_users_audit($db,str_repeat('0',32),$record['id'],'purgar_30_dias');
                $q=$db->prepare('DELETE FROM usuarios WHERE id=? AND eliminado_en IS NOT NULL AND activo=0 AND eliminado_en<=?');$q->execute([$record['id'],$cutoff]);$purged=$q->affected_rows;$q->close();
                if($purged!==1)throw new RuntimeException('No se confirmó la eliminación de la cuenta.');
                $db->commit();$result['purged']++;$result['messages_purged']+=$messages;$result['conversations_purged']+=$conversations;
            } catch(Throwable $error){$db->rollback();throw $error;}
        }
        $q=$db->prepare('SELECT COUNT(*) FROM usuarios WHERE eliminado_en IS NOT NULL AND activo=0 AND eliminado_en<=?');$q->execute([$cutoff]);$result['remaining']=(int)$q->get_result()->fetch_row()[0];$q->close();
        return $result;
    } finally {
        if($locked){$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);$q->close();}
        $db->close();
    }
}
