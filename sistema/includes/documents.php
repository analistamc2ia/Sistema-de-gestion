<?php
declare(strict_types=1);
require_once __DIR__.'/app.php';
function sg_catalog_schema(): void {
 if(sg_platform_is_mysql(sg_catalog_db())){sg_platform_ready(sg_catalog_db());return;}
 sg_catalog_db()->exec("CREATE TABLE IF NOT EXISTS documents(id TEXT PRIMARY KEY,name TEXT NOT NULL UNIQUE,area TEXT NOT NULL DEFAULT '',current_version TEXT,archived INTEGER NOT NULL DEFAULT 0,created_by TEXT NOT NULL,created TEXT NOT NULL);
 CREATE TABLE IF NOT EXISTS versions(id TEXT PRIMARY KEY,document_id TEXT NOT NULL REFERENCES documents(id),sequence INTEGER NOT NULL,digest TEXT NOT NULL,revision TEXT NOT NULL DEFAULT '',original_path TEXT NOT NULL,text_path TEXT NOT NULL,created_by TEXT NOT NULL,created TEXT NOT NULL,imported INTEGER NOT NULL DEFAULT 0,UNIQUE(document_id,digest),UNIQUE(document_id,sequence));
 CREATE TABLE IF NOT EXISTS jobs(id TEXT PRIMARY KEY,owner TEXT NOT NULL,name TEXT NOT NULL,area TEXT NOT NULL,staged_path TEXT NOT NULL,digest TEXT NOT NULL,version_id TEXT NOT NULL,status TEXT NOT NULL,error TEXT NOT NULL DEFAULT '',notice TEXT NOT NULL DEFAULT '',send_email INTEGER NOT NULL DEFAULT 0,recipients TEXT NOT NULL DEFAULT '',execution_id TEXT NOT NULL DEFAULT '',attempt INTEGER NOT NULL DEFAULT 1,created TEXT NOT NULL,updated TEXT NOT NULL);
 CREATE INDEX IF NOT EXISTS jobs_owner ON jobs(owner,created);CREATE INDEX IF NOT EXISTS jobs_execution ON jobs(execution_id);
 CREATE TABLE IF NOT EXISTS audit(id INTEGER PRIMARY KEY,user_id TEXT NOT NULL,action TEXT NOT NULL,document_id TEXT NOT NULL,version_id TEXT NOT NULL,created TEXT NOT NULL);");
 $fields=sg_all('PRAGMA table_info(versions)');if(!in_array('approved',array_column($fields,'name'),true))sg_catalog_db()->exec('ALTER TABLE versions ADD COLUMN approved INTEGER NOT NULL DEFAULT 1');
 $fields=sg_all('PRAGMA table_info(jobs)');if(!in_array('can_publish',array_column($fields,'name'),true))sg_catalog_db()->exec('ALTER TABLE jobs ADD COLUMN can_publish INTEGER NOT NULL DEFAULT 0');
 sg_catalog_db()->exec("DROP INDEX IF EXISTS jobs_active_name; CREATE UNIQUE INDEX jobs_active_name ON jobs(name) WHERE status NOT IN('listo','error','revision_pendiente');");
}
function sg_document(string $name): ?array { return sg_one('SELECT d.*,v.id AS version_id,v.sequence,v.revision,v.original_path,v.text_path,v.digest,v.imported FROM documents d LEFT JOIN versions v ON v.id=d.current_version WHERE '.sg_catalog_name_column('d.name').'=?',[strtolower($name)]); }
function sg_operation_allowed(): void {
 $lock=sg_config()['private_root'].'/ops/backup.lock';
 if(is_file($lock) && filemtime($lock)>time()-7200)throw new RuntimeException('El respaldo está en curso. Espera unos minutos y vuelve a intentarlo.');
}
function sg_document_lock(string $name,callable $operation): mixed {
 $root=sg_config()['private_root'].'/ops/locks';if(!is_dir($root))mkdir($root,0700,true);
 $handle=fopen($root.'/'.hash('sha256',mb_strtolower($name)).'.lock','c');
 if(!$handle || !flock($handle,LOCK_EX|LOCK_NB)){if($handle)fclose($handle);throw new RuntimeException('Ese documento tiene una operación en curso. Inténtalo en unos momentos.');}
 try{return $operation();}finally{flock($handle,LOCK_UN);fclose($handle);}
}
function sg_current_version_ids(array $names=[]): array {
 $docs=array_filter(sg_documents(),fn($d)=>!$d['archived'] && $d['version_id'] && (!$names||in_array($d['name'],$names,true)));
 return array_values(array_column($docs,'version_id'));
}
function sg_current(string $alias): ?array {
 if (!str_ends_with(strtolower($alias),'.txt')) return null;
 try { $name=sg_name(substr($alias,0,-4)); } catch(Throwable) { return null; }
 $doc=sg_document($name);return $doc && !$doc['archived'] && $doc['version_id'] && is_file($doc['text_path'])?$doc:null;
}
function sg_documents(): array { return sg_all('SELECT d.id,d.name,d.area,d.archived,v.id AS version_id,v.sequence,v.revision,v.created,v.imported FROM documents d LEFT JOIN versions v ON v.id=d.current_version ORDER BY '.sg_catalog_name_column('d.name')); }
// Archived documents keep their .txt alias on disk, so the library is counted from the catalog, never from the folder.
function sg_library_files(): array {
 $root=sg_config()['documents_root'];
 $files=array_values(array_filter(array_map(fn($d)=>$root.'/'.$d['name'].'.txt',array_filter(sg_documents(),fn($d)=>!$d['archived']&&$d['version_id'])),'is_file'));
 usort($files,fn($a,$b)=>filemtime($b)<=>filemtime($a));return $files;
}
function sg_snapshot(string $name,string $original,string $text,string $actor,string $area='',bool $imported=false,?string $versionId=null,bool $publish=true): array {
 sg_name($name);$db=sg_catalog_db();$digest=hash_file('sha256',is_file($original)?$original:$text);
 $doc=sg_document($name);$docId=$doc['id'] ?? sg_id();
 $same=$doc?sg_one('SELECT * FROM versions WHERE document_id=? AND digest=?',[$docId,$digest]):null;
 if ($same) { if($publish){sg_exec('UPDATE documents SET current_version=?,archived=0 WHERE id=?',[$same['id'],$docId]);sg_exec('UPDATE versions SET approved=1 WHERE id=?',[$same['id']]);}return $same; }
 $vid=$versionId ?? sg_id();if (!preg_match('/^[a-f0-9]{32}$/D',$vid)) throw new RuntimeException('Versión no válida.');
 $dir=sg_config()['private_root'].'/versions/'.$vid;if (!is_dir($dir)) mkdir($dir,0700,true);
 $originalPath='';if (is_file($original)) { $originalPath=$dir.'/original.'.strtolower(pathinfo($name,PATHINFO_EXTENSION));if (!copy($original,$originalPath)) throw new RuntimeException('No se pudo conservar el original.'); }
 $textPath=$dir.'/texto.txt';if (!copy($text,$textPath)) throw new RuntimeException('No se pudo conservar el texto.');
 $sequence=(int)(sg_one('SELECT MAX(sequence) AS n FROM versions WHERE document_id=?',[$docId])['n'] ?? 0)+1;
 $db->beginTransaction();try {
 if (!$doc) sg_exec('INSERT INTO documents(id,name,area,created_by,created) VALUES(?,?,?,?,?)',[$docId,$name,$area,$actor,sg_now()]);
 sg_exec('INSERT INTO versions(id,document_id,sequence,digest,original_path,text_path,created_by,created,imported,approved) VALUES(?,?,?,?,?,?,?,?,?,?)',[$vid,$docId,$sequence,$digest,$originalPath,$textPath,$actor,sg_now(),$imported?1:0,$publish?1:0]);
 if($publish)sg_exec('UPDATE documents SET current_version=?,archived=0,area=? WHERE id=?',[$vid,$area ?: ($doc['area'] ?? ''),$docId]);
 sg_exec('INSERT INTO audit(user_id,action,document_id,version_id,created) VALUES(?,?,?,?,?)',[$actor,$imported?'importar':'nueva_version',$docId,$vid,sg_now()]);$db->commit();
 } catch(Throwable $e) {$db->rollBack();throw $e;}
 return sg_one('SELECT * FROM versions WHERE id=?',[$vid]);
}
function sg_import_existing(): int {
 $count=0;$root=sg_config()['documents_root'];
 foreach (glob($root.'/*.txt')?:[] as $text) { $name=substr(basename($text),0,-4);if (sg_document($name)||sg_one('SELECT id FROM jobs WHERE '.sg_catalog_name_column('name').'=? LIMIT 1',[strtolower($name)])) continue;
 $original=$root.'/uploads/'.$name;sg_snapshot($name,is_file($original)?$original:'',$text,'historial_anterior','',true);$count++; }
 return $count;
}
function sg_version(string $id): ?array {
 if (!preg_match('/^[a-f0-9]{32}$/D',$id)) return null;
 return sg_one('SELECT v.*,d.name,d.area,d.archived,d.current_version FROM versions v JOIN documents d ON d.id=v.document_id WHERE v.id=?',[$id]);
}
function sg_sources(array $version): array {
 $file=dirname($version['text_path']).'/fuentes.json';
 if (is_file($file)) { $data=json_decode((string)file_get_contents($file),true);if (is_array($data)) return $data; }
 $lock=fopen($file.'.lock','c');if(!$lock)throw new RuntimeException('No se pudo preparar la fuente.');flock($lock,LOCK_EX);
 try {if(is_file($file)){$data=json_decode((string)file_get_contents($file),true);if(is_array($data))return $data;}
 $sections=[];
 if ($version['original_path'] && is_file($version['original_path'])) {
  $pipes=[];$p=proc_open([sg_config()['python'],'-X','utf8',dirname(__DIR__).'/tools/document_sources.py'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
  if (is_resource($p)) { fwrite($pipes[0],json_encode(['path'=>$version['original_path'],'name'=>$version['name']]));fclose($pipes[0]);$raw=stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);proc_close($p);$data=json_decode($raw,true);if (is_array($data['sections'] ?? null)) $sections=$data['sections']; }
 }
 if (!$sections) $sections=[['id'=>'s1','label'=>'Texto disponible; ubicación original no identificada','text'=>mb_substr((string)file_get_contents($version['text_path']),0,16000),'page'=>null]];
 file_put_contents($file.'.tmp',json_encode($sections,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),LOCK_EX);rename($file.'.tmp',$file);return $sections;
 } finally {flock($lock,LOCK_UN);fclose($lock);}
}
function sg_evidence(array $aliases,string $question): array {
 $references=[];$texts=[];$budget=5900;$aliases=array_slice(array_values(array_unique($aliases)),0,3);$words=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower($question),-1,PREG_SPLIT_NO_EMPTY);$words=array_filter($words,fn($s)=>mb_strlen($s)>3);
 foreach ($aliases as $alias) {
  $doc=sg_current($alias);if (!$doc) continue;$v=sg_version($doc['version_id']);$sections=sg_sources($v);
  foreach ($sections as $i=>&$s) {$s['_order']=$i;$s['_score']=0;foreach($words as $word)$s['_score']+=substr_count(mb_strtolower($s['text']),$word);}unset($s);
  usort($sections,fn($a,$b)=>($b['_score']<=>$a['_score'])?:($a['_order']<=>$b['_order']));$sections=array_slice($sections,0,count($aliases)>1?2:4);usort($sections,fn($a,$b)=>$a['_order']<=>$b['_order']);
  foreach ($sections as $s) {
   $id='D'.(count($references)+1);$reference=['id'=>$id,'version'=>$v['id'],'section'=>$s['id'],'name'=>$v['name'],'version_number'=>(int)$v['sequence'],'label'=>$s['label'],'url'=>'/sistema/modules/fuente.php?version='.$v['id'].'&seccion='.rawurlencode($s['id'])];
   $heading='['.$id.'] '.$v['name'].' — versión '.$v['sequence'].' — '.$s['label']."\n";
   $available=min(count($aliases)>1?850:1250,$budget-mb_strlen($heading)-2);if($available<100)continue;
   $piece=$heading.mb_substr($s['text'],0,$available);$budget-=mb_strlen($piece)+2;$references[]=$reference;$texts[]=$piece;
  }
 }
 return ['references'=>$references,'context'=>implode("\n\n",$texts)];
}
function sg_safe_references($value): array {
 if (!is_array($value)) return [];$out=[];
 foreach(array_slice($value,0,8) as $ref) { if (!is_array($ref) || !($v=sg_version((string)($ref['version'] ?? ''))) || $v['archived'] || !$v['approved']) continue;
 foreach(sg_sources($v) as $s)if($s['id']===($ref['section'] ?? '')) { $out[]=['id'=>'D'.(count($out)+1),'version'=>$v['id'],'section'=>$s['id'],'name'=>$v['name'],'version_number'=>(int)$v['sequence'],'label'=>$s['label'],'url'=>'/sistema/modules/fuente.php?version='.$v['id'].'&seccion='.rawurlencode($s['id'])];break; }
 }return $out;
}
function sg_job_public(array $job): array { unset($job['staged_path'],$job['recipients'],$job['digest'],$job['owner']);return $job; }
function sg_upload_type_valid(string $name,string $path): bool {
 $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));$mime=mime_content_type($path);
 if(in_array($extension,['docx','xlsx'],true)){
  $zip=new ZipArchive();if($zip->open($path)!==true)return false;
  try{$required=$extension==='docx'?'word/document.xml':'xl/workbook.xml';if($zip->locateName('[Content_Types].xml')===false||$zip->locateName($required)===false||$zip->numFiles>2000)return false;$bytes=0;for($i=0;$i<$zip->numFiles;$i++){$bytes+=(int)($zip->statIndex($i)['size']??0);if($bytes>100*1024*1024)return false;}return true;}finally{$zip->close();}
 }
 if($extension==='pdf')return $mime==='application/pdf';
 if($extension==='xls'){ $handle=fopen($path,'rb');$magic=fread($handle,8);fclose($handle);return bin2hex($magic)==='d0cf11e0a1b11ae1'; }
 if(in_array($extension,['jpg','jpeg','png','webp'],true)){$actual=@getimagesize($path);$expected=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];return ($actual['mime']??'')===$expected[$extension];}
 return false;
}
function sg_restore_alias(?array $document): void {
 if(!$document||!$document['version_id'])return;$root=sg_config()['documents_root'];
 if($document['original_path'])copy($document['original_path'],$root.'/uploads/'.$document['name']);copy($document['text_path'],$root.'/'.$document['name'].'.txt');
}
function sg_archive_document(array $document,array $user,bool $archived): void {
 sg_document_lock($document['name'],function()use($document,$user,$archived){
  sg_operation_allowed();if(sg_one("SELECT id FROM jobs WHERE ".sg_catalog_name_column('name')."=? AND status NOT IN('listo','error','revision_pendiente')",[strtolower($document['name'])]))throw new RuntimeException('Espera a que termine el procesamiento de ese documento.');
  sg_exec('UPDATE documents SET archived=? WHERE id=?',[$archived?1:0,$document['id']]);sg_exec('INSERT INTO audit(user_id,action,document_id,version_id,created) VALUES(?,?,?,?,?)',[$user['id'],$archived?'archivar':'restaurar',$document['id'],$document['current_version'],sg_now()]);
 });
}
function sg_new_job(array $file,string $name,string $area,array $user,bool $sendEmail,array $recipients): array {
 return sg_document_lock($name,function()use($file,$name,$area,$user,$sendEmail,$recipients){sg_operation_allowed();return sg_new_job_locked($file,$name,$area,$user,$sendEmail,$recipients);});
}
function sg_new_job_locked(array $file,string $name,string $area,array $user,bool $sendEmail,array $recipients): array {
 $existing=sg_document($name);if($existing)$name=$existing['name'];
 sg_name($name);$active=sg_one("SELECT id FROM jobs WHERE name=? AND status NOT IN('listo','error','revision_pendiente')",[$name]);if ($active) throw new RuntimeException('Ese archivo ya se está procesando. Revisa su estado antes de volver a cargarlo.');
 $digest=hash_file('sha256',$file['tmp_name']);$doc=sg_document($name);
 if (!$sendEmail && $doc && !$doc['archived'] && $doc['digest']===$digest) return ['duplicate'=>true,'document'=>$doc['id'],'version'=>(int)$doc['sequence'],'message'=>'Este archivo ya está disponible como versión '.$doc['sequence'].'. Se conservó la versión existente.'];
 $id=sg_id();$dir=sg_config()['private_root'].'/jobs/'.$id;mkdir($dir,0700,true);$target=$dir.'/original.'.strtolower(pathinfo($name,PATHINFO_EXTENSION));
 if (!move_uploaded_file($file['tmp_name'],$target)) throw new RuntimeException('No se pudo conservar el archivo recibido.');
 $same=$doc?sg_one('SELECT id FROM versions WHERE document_id=? AND digest=?',[$doc['id'],$digest]):null;
 sg_exec('INSERT INTO jobs(id,owner,name,area,staged_path,digest,version_id,status,send_email,recipients,created,updated,can_publish) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',[$id,$user['id'],$name,$area,$target,$digest,$same['id'] ?? sg_id(),'recibido',$sendEmail?1:0,implode(',',$recipients),sg_now(),sg_now(),$user['role']==='admin'?1:0]);
 return sg_one('SELECT * FROM jobs WHERE id=?',[$id]);
}
function sg_retry_job(array $job): array {
 return sg_document_lock($job['name'],function()use($job){
  sg_operation_allowed();
  if(sg_one("SELECT id FROM jobs WHERE ".sg_catalog_name_column('name')."=? AND status NOT IN('listo','error','revision_pendiente')",[strtolower($job['name'])]))throw new RuntimeException('Ese documento ya tiene un proceso activo.');
  if(!is_file($job['staged_path']))throw new RuntimeException('El original de este intento ya no está disponible. Vuelve a cargar el archivo.');
  $doc=sg_document($job['name']);$same=$doc?sg_one('SELECT id FROM versions WHERE document_id=? AND digest=?',[$doc['id'],$job['digest']]):null;
  $new=$job;$new['id']=sg_id();$new['version_id']=$same['id']??sg_id();$new['attempt']=(int)$job['attempt']+1;$new['created']=sg_now();$new['updated']=sg_now();$new['execution_id']='';$new['status']='recibido';$new['error']='';
  sg_exec('INSERT INTO jobs(id,owner,name,area,staged_path,digest,version_id,status,send_email,recipients,attempt,created,updated,can_publish) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$new['id'],$new['owner'],$new['name'],$new['area'],$new['staged_path'],$new['digest'],$new['version_id'],$new['status'],$new['send_email'],$new['recipients'],$new['attempt'],$new['created'],$new['updated'],$new['can_publish']]);
  sg_dispatch_job($new);return $new;
 });
}
function sg_publish_version(array $version,array $user): void {
 sg_document_lock($version['name'],function()use($version,$user){
  sg_operation_allowed();
  if(sg_one("SELECT id FROM jobs WHERE ".sg_catalog_name_column('name')."=? AND status NOT IN('listo','error','revision_pendiente')",[strtolower($version['name'])]))throw new RuntimeException('Espera a que termine el proceso activo de ese documento.');
  // Register the operation so the backup also waits for an administrator's publication.
  $job=sg_id();sg_exec('INSERT INTO jobs(id,owner,name,area,staged_path,digest,version_id,status,created,updated,can_publish) VALUES(?,?,?,?,?,?,?,?,?,?,1)',[$job,$user['id'],$version['name'],$version['area'],$version['original_path'],$version['digest'],$version['id'],'indexando',sg_now(),sg_now()]);
  try {
   $result=sg_http(sg_config()['indexer_url'],['nombre'=>$version['name'],'texto'=>file_get_contents($version['text_path']),'area'=>$version['area'],'version_id'=>$version['id']],120);
   if(empty($result['ok']))throw new RuntimeException('El índice no confirmó la versión. Se conservó la anterior.');
   $root=sg_config()['documents_root'];$old=sg_document($version['name']);
   try{if($version['original_path']&&!copy($version['original_path'],$root.'/uploads/'.$version['name']))throw new RuntimeException('No se pudo actualizar el original.');if(!copy($version['text_path'],$root.'/'.$version['name'].'.txt'))throw new RuntimeException('No se pudo actualizar el texto.');}
   catch(Throwable $error){if($old){if($old['original_path'])copy($old['original_path'],$root.'/uploads/'.$old['name']);copy($old['text_path'],$root.'/'.$old['name'].'.txt');}throw $error;}
   sg_catalog_db()->beginTransaction();
   try{sg_exec('UPDATE documents SET current_version=?,archived=0 WHERE id=?',[$version['id'],$version['document_id']]);sg_exec('UPDATE versions SET approved=1 WHERE id=?',[$version['id']]);sg_exec("UPDATE jobs SET status='listo',updated=? WHERE version_id=? AND status IN('revision_pendiente','indexando')",[sg_now(),$version['id']]);sg_exec('INSERT INTO audit(user_id,action,document_id,version_id,created) VALUES(?,?,?,?,?)',[$user['id'],'marcar_vigente',$version['document_id'],$version['id'],sg_now()]);sg_catalog_db()->commit();}catch(Throwable $e){sg_catalog_db()->rollBack();throw $e;}
  }catch(Throwable $e){sg_exec("UPDATE jobs SET status='error',error=?,updated=? WHERE id=?",['No se pudo marcar la versión vigente. Se conservó la selección anterior.',sg_now(),$job]);throw $e;}
 });
}
function sg_dispatch_job(array $job): void {
 try { sg_http(sg_config()['reader_url'],['archivo'=>new CURLFile($job['staged_path'],mime_content_type($job['staged_path']),$job['name']),'nombre_original'=>$job['name'],'area'=>$job['area'],'area_nombre'=>$job['area'],'timestamp'=>sg_now(),'enviar_correo'=>$job['send_email']?'true':'false','destinatarios'=>$job['recipients'],'job_id'=>$job['id'],'version_id'=>$job['version_id']],30,true); }
 catch(Throwable $e) { sg_exec("UPDATE jobs SET status='error',error=?,updated=? WHERE id=?",[$e->getMessage(),sg_now(),$job['id']]);throw $e; }
}
function sg_job_event(array $request): array {
 $id=(string)($request['job_id'] ?? '');$execution=(string)($request['execution_id'] ?? '');
 if (!$id && !$execution) return ['ok'=>true,'prueba'=>true];
 $job=$id?sg_one('SELECT * FROM jobs WHERE id=?',[$id]):sg_one('SELECT * FROM jobs WHERE execution_id=? ORDER BY created DESC LIMIT 1',[$execution]);
 if (!$job) return ['ok'=>true,'sin_trabajo'=>true];
 $state=(string)($request['estado'] ?? '');$states=['recibido'=>0,'extrayendo'=>1,'analizando'=>2,'guardando'=>3,'indexando'=>4,'listo'=>5,'error'=>6];
 if (!isset($states[$state])) throw new InvalidArgumentException('Estado no válido.');
 if ($state==='error') { if (in_array($job['status'],['listo','revision_pendiente'])) sg_exec('UPDATE jobs SET notice=?,updated=? WHERE id=?',['La versión se conservó. Revisa el envío de correo en n8n si lo solicitaste.',sg_now(),$job['id']]);else {sg_restore_alias(sg_document($job['name']));sg_exec("UPDATE jobs SET status='error',error=?,updated=? WHERE id=?",['No se completó el procesamiento. Puedes reintentar conservando el archivo original.',sg_now(),$job['id']]);}return ['ok'=>true]; }
 if($job['status']==='revision_pendiente')return ['ok'=>true,'revision_pendiente'=>true];
 if ($job['status']==='error') throw new RuntimeException('Este intento terminó; inicia un reintento desde Documentos.');
 if ($states[$state]<$states[$job['status']]) return ['ok'=>true,'ignorado'=>true];
 if ($state==='listo' && $job['status']!=='listo') {
  $root=sg_config()['documents_root'];$text=$root.'/'.$job['name'].'.txt';$original=$root.'/uploads/'.$job['name'];
  if (!is_file($text) || !is_file($original) || !hash_equals($job['digest'],hash_file('sha256',$original))) throw new RuntimeException('No se confirmó la integridad del archivo procesado.');
  $current=sg_document($job['name']);$publish=!$current||!$current['current_version']||$job['can_publish'];
  $version=sg_snapshot($job['name'],$job['staged_path'],$text,$job['owner'],$job['area'],false,$job['version_id'],(bool)$publish);
  if(!$publish && $current['current_version']!==$version['id']){$state='revision_pendiente';sg_restore_alias($current);}
 }
 sg_exec('UPDATE jobs SET status=?,execution_id=CASE WHEN ?<>\'\' THEN ? ELSE execution_id END,error=\'\',updated=? WHERE id=?',[$state,$execution,$execution,sg_now(),$job['id']]);return ['ok'=>true];
}
