<?php
require_once dirname(__DIR__).'/includes/documents.php';
$user=sg_user();$method=$_SERVER['REQUEST_METHOD'];if ($method==='POST') sg_require_csrf();session_write_close();
try {
 $body=str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')?json_decode(file_get_contents('php://input'),true):$_POST;$body=is_array($body)?$body:[];
 $action=$method==='GET'?($_GET['accion'] ?? 'listar'):($body['accion'] ?? '');
 if ($action==='listar') sg_json(['ok'=>true,'documentos'=>array_values(array_filter(sg_documents(),fn($d)=>$user['role']==='admin'||!$d['archived']))]);
 if ($action==='trabajos') {
  $jobs=$user['role']==='admin'?sg_all('SELECT * FROM jobs ORDER BY created DESC LIMIT 30'):sg_all('SELECT * FROM jobs WHERE owner=? ORDER BY created DESC LIMIT 30',[$user['id']]);
  foreach($jobs as &$job)if(!in_array($job['status'],['listo','error','revision_pendiente']) && strtotime($job['updated'])<time()-900){sg_exec("UPDATE jobs SET status='error',error=?,updated=? WHERE id=?",['El proceso no confirmó su finalización. Reintenta desde aquí.',sg_now(),$job['id']]);$job['status']='error';$job['error']='El proceso no confirmó su finalización. Reintenta desde aquí.';}unset($job);
  sg_json(['ok'=>true,'trabajos'=>array_map('sg_job_public',$jobs)]);
 }
 if ($action==='versiones') {
  $id=(string)($_GET['documento'] ?? '');$doc=sg_one('SELECT * FROM documents WHERE id=?',[$id]);if(!$doc || ($doc['archived']&&$user['role']!=='admin'))sg_json(['ok'=>false,'error'=>'Documento no disponible.'],404);
  $versions=sg_all('SELECT id,sequence,revision,created,created_by,imported,approved FROM versions WHERE document_id=? ORDER BY sequence DESC',[$id]);$versions=array_values(array_filter($versions,fn($v)=>$v['approved']||$v['created_by']===$user['id']||$user['role']==='admin'));foreach($versions as &$v){unset($v['created_by']);$v['vigente']=$v['id']===$doc['current_version'];$v['url']='/sistema/modules/fuente.php?version='.$v['id'];}unset($v);
  sg_json(['ok'=>true,'versiones'=>$versions,'documento'=>['nombre'=>$doc['name'],'id'=>$id]]);
 }
 if ($method!=='POST') sg_json(['ok'=>false,'error'=>'Método no permitido.'],405);
 if ($action==='reintentar') {
  $job=sg_one('SELECT * FROM jobs WHERE id=?',[(string)($body['id'] ?? '')]);if(!$job || ($job['owner']!==$user['id'] && $user['role']!=='admin'))sg_json(['ok'=>false,'error'=>'Trabajo no disponible.'],404);
  if($job['status']!=='error')throw new RuntimeException('Solo se pueden reintentar trabajos con error.');
  $new=sg_retry_job($job);sg_json(['ok'=>true,'id'=>$new['id']]);
 }
 sg_admin($user);
 if($action==='sincronizar'){sg_json(['ok'=>true,'importados'=>sg_import_existing()]);}
 if ($action==='revision') {
  $v=sg_version((string)($body['version'] ?? ''));if(!$v)throw new RuntimeException('Versión no disponible.');$label=trim((string)($body['revision'] ?? ''));if(mb_strlen($label)>60||preg_match('/[\x00-\x1f]/',$label))throw new RuntimeException('Revisión no válida.');sg_exec('UPDATE versions SET revision=? WHERE id=?',[$label,$v['id']]);sg_json(['ok'=>true]);
 }
 if ($action==='archivar') {
  $doc=sg_one('SELECT * FROM documents WHERE id=?',[(string)($body['documento'] ?? '')]);if(!$doc)throw new RuntimeException('Documento no disponible.');sg_archive_document($doc,$user,!empty($body['archivado']));sg_json(['ok'=>true]);
 }
 if ($action==='vigente') {
  $v=sg_version((string)($body['version'] ?? ''));if(!$v)throw new RuntimeException('Versión no disponible.');
  sg_publish_version($v,$user);sg_json(['ok'=>true]);
 }
 sg_json(['ok'=>false,'error'=>'Acción no válida.'],400);
} catch(Throwable $e){sg_json(['ok'=>false,'error'=>$e instanceof RuntimeException||$e instanceof InvalidArgumentException?$e->getMessage():'No se pudo completar la operación.'],422);}
