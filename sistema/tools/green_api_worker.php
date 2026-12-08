<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
ini_set('display_errors','0');ini_set('log_errors','0');set_time_limit(0);
require_once dirname(__DIR__).'/includes/evolution_api.php';

$once=in_array('--once',$argv,true);$db=null;$lock=null;
try{
    $lock=fopen(ga_root().'/green-api-worker.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit(0);
    $db=cp_db();ga_schema($db);ga_recover($db);$errors=0;$validated='';$validatedAt=0;
    do{
        try{
            if($db===null){$db=cp_db();ga_schema($db);ga_recover($db);}
            // A backup process can remove the lock while this long-running worker is alive.
            clearstatcache(true,ga_root().'/ops/backup.lock');
            $settings=cp_settings($db);
            if($settings['provider']==='evolution'&&$settings['enabled']){
                if(is_file(ga_root().'/ops/backup.lock')){ga_heartbeat($db,'backup');if(!$once)sleep(5);continue;}
                $cfg=ev_config();$fingerprint=ev_fingerprint($cfg);
                if($fingerprint!==$validated||time()-$validatedAt>300){
                    ga_heartbeat($db,'connecting');ev_probe($cfg);$validated=$fingerprint;$validatedAt=time();
                    ga_runtime($db,'evolution_verified',['updated'=>time(),'fingerprint'=>$fingerprint]);
                }
                ga_heartbeat($db,'listening');ev_send_one($db,$cfg);$errors=0;
                if(!$once)sleep(2);continue;
            }
            $cfg=ga_config();
            if($settings['provider']!=='green'||!$settings['enabled']){
                ga_heartbeat($db,'standby');if(!$once)sleep(5);continue;
            }
            if($cfg['owner']!==ga_owner()){
                ga_heartbeat($db,'other_host');if(!$once)sleep(5);continue;
            }
            // Backups and migrations take a consistent storage snapshot; pause between notifications while they run.
            if(is_file(ga_root().'/ops/backup.lock')){
                ga_heartbeat($db,'backup');if(!$once)sleep(5);continue;
            }
            $cfg=ga_validate($cfg);ga_heartbeat($db,'connecting');
            $fingerprint=ga_fingerprint($cfg);
            if($fingerprint!==$validated||time()-$validatedAt>300){
                ga_probe($cfg);$validated=$fingerprint;$validatedAt=time();
                ga_runtime($db,'verified',['updated'=>time(),'fingerprint'=>$fingerprint]);
            }
            ga_heartbeat($db,'listening');
            ga_send_one($db,$cfg);
            ga_poll_once($db,$cfg);
            // Reply promptly after persisting a query instead of waiting through the next poll.
            ga_send_one($db,$cfg);
            ga_heartbeat($db,'listening');$errors=0;
        }catch(Throwable $e){
            $errors++;$validated='';$kind=$e instanceof GreenApiException?$e->kind:'processing';
            // A send interrupted after acceptance must not be blindly repeated.
            try{ga_recover($db);ga_heartbeat($db,'error',$kind);}catch(Throwable $ignored){}
            // Reopen after a database interruption. Recovery marks interrupted
            // sends as uncertain before consuming another notification.
            if($e instanceof PDOException)$db=null;
            if(!$once)sleep(min(45,5*$errors));
        }
    }while(!$once);
    exit(0);
}catch(Throwable $e){
    if($db)try{ga_heartbeat($db,'error','processing');}catch(Throwable $ignored){}
    fwrite(STDERR,"El receptor del bot de compras no pudo iniciarse. Revisa la configuración privada y la conexión a la base de compras.\n");exit(1);
}finally{if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}}
