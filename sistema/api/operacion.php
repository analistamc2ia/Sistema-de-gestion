<?php
require_once dirname(__DIR__).'/includes/app.php';
$user=sg_user();sg_admin($user);$method=$_SERVER['REQUEST_METHOD'];if($method==='POST')sg_require_csrf();session_write_close();
try{
 $config=sg_config();$statusFile=$config['private_root'].'/ops/backup-status.json';
 if($method==='POST'){
  $body=json_decode(file_get_contents('php://input'),true);if(($body['accion']??'')!=='respaldar')sg_json(['ok'=>false,'error'=>'Acción no válida.'],400);
  if(is_file($config['private_root'].'/ops/backup.lock')&&filemtime($config['private_root'].'/ops/backup.lock')>time()-7200)sg_json(['ok'=>true,'message'=>'El respaldo ya está en curso.']);
  if(PHP_OS_FAMILY!=='Windows'){
   if(empty($config['backup_request_file']))throw new RuntimeException('El respaldo automático todavía no está configurado en el servidor.');
   if(file_put_contents($config['backup_request_file'],gmdate('c'),LOCK_EX)===false)throw new RuntimeException('No se pudo solicitar el respaldo.');
   sg_json(['ok'=>true,'message'=>'Respaldo solicitado. Puedes continuar trabajando.']);
  }
  $pipes=[];$process=proc_open(['schtasks.exe','/Run','/TN',$config['backup_task']],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
  if(!is_resource($process))throw new RuntimeException('No se pudo iniciar el respaldo.');fclose($pipes[0]);stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($process)!==0)throw new RuntimeException('La tarea de respaldo no está disponible. Revisa su instalación en el servidor.');
  sg_json(['ok'=>true,'message'=>'Respaldo iniciado. Puedes continuar trabajando.']);
 }
 function sg_health(string $url): bool{$ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>2,CURLOPT_CONNECTTIMEOUT=>1]);curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);return $code>=200&&$code<300;}
 $services=[['nombre'=>'Automatizaciones n8n','ok'=>sg_health($config['n8n_url'].'/healthz')],['nombre'=>'Índice de documentos','ok'=>sg_health($config['chroma_url'].'/api/v2/heartbeat')],['nombre'=>'Búsqueda local (Ollama)','ok'=>sg_health($config['ollama_url'].'/api/tags')]];
 try{require_once __DIR__.'/whatsapp_lib.php';$wa=wa_config();$state=wa_json_request($wa['evolution_url'].'/instance/connectionState/'.rawurlencode($wa['instance']),null,['apikey: '.$wa['evolution_key']],2);$connected=($state['instance']['state']??'')==='open';}catch(Throwable){$connected=false;}
 $services[]=['nombre'=>'WhatsApp','ok'=>$connected];
 $backups=[];foreach(glob($config['backup_root'].'/respaldo-*.json')?:[] as $file){$data=json_decode(file_get_contents($file),true);if(is_array($data)&&!empty($data['verified']))$backups[]=$data;}usort($backups,fn($a,$b)=>strcmp($b['created'],$a['created']));
 $status=is_file($statusFile)?json_decode(file_get_contents($statusFile),true):['state'=>'idle','stage'=>'Aún no hay respaldos.'];
 sg_json(['ok'=>true,'estado'=>$status,'respaldos'=>array_slice($backups,0,7),'servicios'=>$services,'horario'=>$config['backup_hour'],'retencion'=>$config['backup_retention'],'carpeta'=>$config['backup_root']]);
}catch(Throwable $e){sg_json(['ok'=>false,'error'=>$e instanceof RuntimeException?$e->getMessage():'No se pudo consultar la operación del sistema.'],500);}
