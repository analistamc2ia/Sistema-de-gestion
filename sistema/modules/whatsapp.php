<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/auth.php';verificarRol(['admin']);
require_once dirname(__DIR__).'/includes/evolution_api.php';
require_once dirname(__DIR__).'/includes/ui.php';
header('Cache-Control: no-store');header('Referrer-Policy: same-origin');
$db=cp_db();ga_schema($db);$cfg=ga_config();$settings=cp_settings($db);
$nombre=$_SESSION['nombre'];$rol=$_SESSION['rol'];$active_module='whatsapp';$error='';$notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        $token=$_POST['csrf']??'';
        if(!is_string($token)||!hash_equals(sg_csrf(),$token)){http_response_code(403);throw new InvalidArgumentException('Actualiza la página antes de guardar.');}
        $actor=sg_account($_SESSION)['id'];$action=$_POST['action']??'';set_time_limit(60);
        if($action==='connection'){
            if($settings['provider']==='green'&&$settings['enabled'])throw new InvalidArgumentException('Pausa la captura antes de cambiar las credenciales.');
            $updated=$cfg;
            foreach(['api_url','instance_id'] as $field){if(!is_string($_POST[$field]??null))throw new InvalidArgumentException('Revisa los datos de la conexión.');$updated[$field]=trim($_POST[$field]);}
            if(!is_string($_POST['api_token']??null))throw new InvalidArgumentException('Revisa el token de la conexión.');
            if(trim($_POST['api_token'])!=='')$updated['token']=trim($_POST['api_token']);
            if($updated['instance_id']!==$cfg['instance_id']&&trim($_POST['api_token'])==='')throw new InvalidArgumentException('Al cambiar de instancia, escribe también su token.');
            ga_save_config($updated);$cfg=ga_config();$notice='Conexión guardada. Ahora puedes comprobarla y activar Green API.';
        }elseif($action==='test'){
            $probe=ga_probe($cfg);ga_runtime($db,'verified',['updated'=>time(),'fingerprint'=>ga_fingerprint($cfg)]);
            $notice='WhatsApp vinculado y configuración comprobada. Verifica la recepción del grupo enviando una consulta.'.(!$probe['phone_messages']?' Activa también las notificaciones de mensajes enviados desde el teléfono si publicarás precios con ese número.':'');
        }elseif($action==='activate'){
            $probe=ga_activate($db,$cfg,$actor);$notice='Green API activada. El receptor empezará a registrar las publicaciones del grupo. La entrada anterior queda inactiva.'.(!$probe['phone_messages']?' Las publicaciones desde el propio teléfono requieren activar outgoingMessageWebhook en Green API.':'');
        }elseif($action==='pause'){
            $updated=$settings;$updated['enabled']=false;cp_save_settings($db,$updated,$actor);$notice='Bot pausado para todos los grupos. El histórico se conserva.';
        }elseif($action==='test_evolution'){
            $evCfg=ev_config();ev_probe($evCfg);ga_runtime($db,'evolution_verified',['updated'=>time(),'fingerprint'=>ev_fingerprint($evCfg)]);
            $notice='Evolution está conectado y entrega los mensajes directamente al sistema.';
        }elseif($action==='legacy'||$action==='activate_evolution'){
            ev_activate($db,ev_config(),$actor);$notice='Evolution activada. Solo se procesan los grupos autorizados; el histórico y las gráficas se conservan.';
        }elseif($action==='discover_groups'){
            $count=$settings['provider']==='evolution'?ev_discover_groups($db,ev_config()):ga_discover_groups($db,$cfg);$notice='Lista actualizada: '.$count.' grupos encontrados. Selecciona cuáles pueden capturar precios y responder.';
        }elseif($action==='group_settings'){
            cp_group_save($db,(string)($_POST['group_id']??''),isset($_POST['capture']),isset($_POST['group_replies']),$actor);
            $notice='Permisos del grupo guardados. El histórico se conserva. Al habilitar una función, se procesan sus mensajes nuevos desde ese momento.';
        }elseif($action==='settings'){
            $updated=$settings;$updated['replies']=isset($_POST['replies']);
            $updated['minimum']=(int)($_POST['minimum']??3);$updated['discount']=(float)($_POST['discount']??10);
            cp_save_settings($db,$updated,$actor);$notice='Preferencias de compras guardadas.';
        }else throw new InvalidArgumentException('Acción no válida.');
        $cfg=ga_config();$settings=cp_settings($db);
    }catch(Throwable $e){$error=$e instanceof GreenApiException&&($settings['provider']==='evolution'||str_contains((string)($action??''),'evolution')||($action??'')==='legacy')?ev_error($e->kind):($e instanceof InvalidArgumentException||$e instanceof GreenApiException?$e->getMessage():'No se pudo completar la operación. Revisa el acceso a la configuración privada.');}
}
$groups=cp_groups($db);$groupsSync=ga_runtime($db,'groups_sync');
$chatQuota=$settings['provider']==='green'?ga_quota_status($db,$cfg,$groups):[];
$evolution=$settings['provider']==='evolution';$evCfg=$evolution?wa_config():[];
$evVerified=ga_runtime($db,'evolution_verified');
$worker=ga_runtime($db,'worker');$healthy=ga_healthy($db);$verified=ga_runtime($db,'verified');$last=ga_runtime($db,$evolution?'evolution_last_event':'last_event');
$connected=($verified['updated']??0)>time()-360&&($verified['fingerprint']??'')===ga_fingerprint($cfg);
$workerLabel=!$healthy?'Sin iniciar':match($worker['state']??''){'listening'=>'Proceso activo','connecting'=>'Conectando','error'=>'Revisar conexión','other_host'=>'Activar en este equipo','backup'=>'Respaldo en curso',default=>'En espera'};
$outbox=cp_q($db,"SELECT estado,COUNT(*) AS cantidad FROM ga_outbox GROUP BY estado")->fetchAll(PDO::FETCH_KEY_PAIR);
function cp_h(mixed $value): string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function ga_csrf_input(): void {echo '<input type="hidden" name="csrf" value="'.cp_h(sg_csrf()).'">';}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bot de compras — Sistema de Gestión</title>
<link rel="stylesheet" href="../theme.css?v=20261029t1"><link rel="stylesheet" href="../design-system.css?v=20261022m1"><link rel="stylesheet" href="compras.css?v=20261029g2"><link rel="stylesheet" href="green-api.css?v=20261029g2"><script src="../theme.js?v=20261029t1" defer></script><script src="../assets/shell.js?v=20261020r3" defer></script></head>
<body><?php require __DIR__.'/sidebar.php';?><main class="main"><header class="topbar"><h1><?=ui_icon('chat')?> Bot de compras</h1><div class="topbar-right"><button class="theme-btn" onclick="toggleTheme()" id="theme-icon" aria-label="Cambiar tema"><?=ui_icon('moon',17)?></button></div></header>
<div class="content cp-admin">
<section class="cp-intro"><div><p class="cp-eyebrow">WHATSAPP · <?=$evolution?'EVOLUTION API':'GREEN API'?></p><h2>De tus grupos al histórico.</h2><p>Elige qué grupos participan y consulta sus precios en un mismo lugar.</p></div><a class="btn secondary" href="compras.php">Ver compras y precios →</a></section>
<?php if($notice):?><p class="cp-alert ga-good" role="status"><?=cp_h($notice)?></p><?php endif;?>
<?php if($error):?><p class="cp-alert" role="alert"><?=cp_h($error)?></p><?php endif;?>
<?php if($chatQuota):?>
<section class="cp-panel" aria-labelledby="quota-heading">
 <h3 id="quota-heading">Green API notificó un límite de chats</h3>
 <p>Último aviso: <?=cp_h(cp_date((int)$chatQuota['updated'])->format('d/m/Y H:i:s'))?>. Chats utilizados: <?=(int)$chatQuota['used']?> de <?=(int)$chatQuota['total']?>.</p>
 <?php if($chatQuota['groups_to_verify']):?><p class="cp-alert" role="alert">Recepción pendiente de recuperar o verificar: <?=cp_h(implode(', ', $chatQuota['groups_to_verify']))?>.</p><?php else:?><p>Los grupos habilitados figuran en la lista permitida o recibieron un mensaje después del aviso. Confirma la respuesta en WhatsApp.</p><?php endif;?>
 <?php if($chatQuota['allowed_chats']):?><p>Chats permitidos que indicó Green API:</p><ul><?php foreach($chatQuota['allowed_chats'] as $quotaChat):?><li><?=cp_h(ga_quota_chat_label($quotaChat,$groups))?></li><?php endforeach;?></ul><?php endif;?>
 <p>Los permisos de este sistema no cambian la cuota de Green API. Solicita al proveedor revisar la asignación de chats o consulta sus planes. Reiniciar el receptor no libera esta cuota.</p>
 <a class="btn secondary" href="https://console.green-api.com/instanceList" target="_blank" rel="noopener noreferrer">Abrir Green API</a>
</section>
<?php endif;?>
<div class="ga-status-grid">
 <article><span>Conexión seleccionada</span><strong><?=$evolution?'Evolution API':'Green API'?></strong><small><?=$settings['enabled']?'Captura habilitada':'Captura pausada'?></small></article>
 <article><span>Receptor automático del bot</span><strong><?=cp_h($workerLabel)?></strong><small><?=$healthy?'El receptor está funcionando.':(PHP_OS_FAMILY==='Windows'?'Revisa el servicio del bot en el servidor.':'Solicita a Sistemas revisar el receptor automático del servidor.')?></small></article>
 <?php if($evolution):?><article><span>Instancia de Evolution</span><strong><?=cp_h($evCfg['instance']??'Sin configurar')?></strong><small><?=($evVerified['updated']??0)>time()-360?'Vinculación comprobada':'Pendiente de comprobar'?> · <a href="whatsapp.php">Actualizar estado</a></small></article>
 <?php else:?> <article><span>Instancia de Green API</span><strong><?=$connected?'Vinculación comprobada':($cfg['token']===''?'Falta guardar el token':'Pendiente de comprobar')?></strong><small><?=cp_h($cfg['instance_id']?:'Sin configurar')?> · <a href="whatsapp.php">Actualizar estado</a></small></article><?php endif;?>
</div>
<?php if($healthy&&($worker['state']??'')==='error'):?><p class="cp-alert" role="alert"><?=cp_h($evolution?ev_error($worker['error']??'processing'):ga_error($worker['error']??'processing'))?></p><?php endif;?>
<?php if(($outbox['uncertain']??0)>0||($outbox['failed']??0)>0):?><p class="cp-alert" role="status"><?=(int)($outbox['uncertain']??0)?> envíos por confirmar y <?=(int)($outbox['failed']??0)?> rechazados. Revisa el grupo de WhatsApp antes de repetir una consulta; los envíos sin confirmación no se reenvían automáticamente.</p><?php endif;?>
<section class="cp-panel ga-groups" id="grupos-autorizados" aria-labelledby="groups-heading">
 <div class="cp-panel-heading"><div><h3 id="groups-heading">Grupos autorizados</h3><p>Agrega el número vinculado a tu grupo de WhatsApp y actualiza esta lista. Después activa las funciones que necesites.</p></div>
 <form method="post" action="whatsapp.php#grupos-autorizados"><?php ga_csrf_input();?><button class="btn secondary" name="action" value="discover_groups">Actualizar grupos de WhatsApp</button></form></div>
 <p class="ga-note">La captura guarda precios en silencio. Las respuestas usan únicamente el histórico de ese grupo. Al desmarcar ambas opciones, el grupo queda pausado y conserva sus registros.</p>
 <?php if(!$settings['enabled']):?><p class="cp-alert">El bot está pausado para todos los grupos. Activa la conexión para reanudarlo.</p><?php endif;?>
 <?php if(!$settings['replies']):?><p class="cp-alert">Las respuestas están apagadas en Preferencias de compras. Actívalas también allí para que funcionen en los grupos seleccionados.</p><?php endif;?>
 <div class="ga-group-list">
 <?php foreach($groups as $g):?><form method="post" action="whatsapp.php#grupos-autorizados" class="ga-group-row">
  <?php ga_csrf_input();?><input type="hidden" name="action" value="group_settings"><input type="hidden" name="group_id" value="<?=cp_h($g['id'])?>">
  <div class="ga-group-identity"><strong><?=cp_h($g['nombre'])?></strong><small><?=cp_h($g['id'])?></small><span class="cp-row-status <?=!$g['captura']&&!$g['respuestas']?'pending':''?>"><?=$g['captura']||$g['respuestas']?'Habilitado':($g['autorizado']?'Pausado · histórico disponible':'Sin autorizar')?></span>
  <?php if($g['ultimo_evento']):?><small>Último mensaje: <?=cp_h(cp_date((int)$g['ultimo_evento'])->format('d/m/Y H:i'))?></small><?php endif;?></div>
  <label><input type="checkbox" name="capture" <?=$g['captura']?'checked':''?> aria-label="Capturar precios en <?=cp_h($g['nombre'])?>"> Capturar precios</label>
  <label><input type="checkbox" name="group_replies" <?=$g['respuestas']?'checked':''?> aria-label="Responder consultas en <?=cp_h($g['nombre'])?>"> Responder consultas</label>
  <button class="btn secondary" type="submit" aria-label="Guardar permisos de <?=cp_h($g['nombre'])?>">Guardar grupo</button>
 </form><?php endforeach;?>
 </div>
 <p class="cp-status-block"><?php if(!empty($groupsSync['updated'])):?>Lista consultada: <?=cp_h(cp_date((int)$groupsSync['updated'])->format('d/m/Y H:i'))?>. <?php endif;?>Actualizar la lista no autoriza grupos automáticamente.</p>
 <?php if(!$evolution):?><p>El plan Developer de Green API permite 3 chats en total, incluidos grupos y conversaciones individuales. <a href="https://green-api.com/en/docs/about-tariffs/" target="_blank" rel="noopener noreferrer">Ver límites del proveedor</a>. La localidad se asigna manualmente a cada cotización en Compras y precios.</p><?php endif;?>
</section>
<?php if($evolution):?>
<section class="cp-panel"><h3>Conexión con Evolution API</h3>
<p>La instancia <strong><?=cp_h($evCfg['instance']??'')?></strong> está configurada en el servidor. Los mensajes llegan directamente al sistema, sin pasar por n8n.</p>
<p>Solo se capturan precios y se responden consultas en los grupos autorizados arriba. Los chats privados se descartan.</p>
<form method="post"><?php ga_csrf_input();?><div class="ga-buttons"><button class="btn secondary" name="action" value="test_evolution">Comprobar conexión</button><button class="btn" name="action" value="activate_evolution">Activar Evolution API</button><button class="btn secondary" name="action" value="pause">Pausar bot</button></div></form>
<?php if(!empty($last['updated'])):?><p class="cp-status-block">Último mensaje de un grupo autorizado: <?=cp_h(cp_date((int)$last['updated'])->format('d/m/Y H:i:s'))?>.</p><?php endif;?>
<p class="cp-status-block">Respuestas pendientes: <?=(int)($outbox['pending']??0)?>. Confirma la llegada de las respuestas e imágenes en WhatsApp.</p>
</section>
<?php else:?>
<div class="cp-admin-grid">
 <section class="cp-panel ga-form"><h3>1. Guarda la conexión</h3><p>Usa los datos de la instancia “Asistente de ventas” en <a href="https://console.green-api.com/instanceList" target="_blank" rel="noopener noreferrer">la consola de Green API</a>.</p>
 <form method="post" autocomplete="off"><?php ga_csrf_input();?><input type="hidden" name="action" value="connection">
 <label>Dirección de la API (apiUrl)<input type="url" name="api_url" value="<?=cp_h($cfg['api_url'])?>" required maxlength="100" spellcheck="false"></label>
 <label>ID de instancia (idInstance)<input type="text" inputmode="numeric" name="instance_id" value="<?=cp_h($cfg['instance_id'])?>" required maxlength="20" pattern="[0-9]{6,20}"></label>
 <label>Token de acceso (apiTokenInstance)<input type="password" name="api_token" value="" autocomplete="new-password" maxlength="256" <?=$cfg['token']===''?'required':''?> placeholder="<?=$cfg['token']===''?'Pega aquí el token de Green API':'Token guardado; deja vacío para conservarlo'?>"><small>Se guarda de forma privada en el servidor. No se muestra al volver a abrir esta pantalla.</small></label>
 <button class="btn" type="submit">Guardar conexión</button></form>
 </section>
 <section class="cp-panel"><h3>2. Comprueba y activa</h3><p>El bot captura precios y responde únicamente en los grupos autorizados arriba, según las casillas de cada grupo. Los mensajes privados se descartan, incluso si su número estaba autorizado anteriormente.</p>
 <p class="ga-note">En Green API, deja vacío <strong>Webhook URL</strong> y activa las notificaciones de mensajes entrantes. Activa también las de mensajes enviados desde el teléfono para registrar tus propias publicaciones.</p>
 <form method="post"><?php ga_csrf_input();?><div class="ga-buttons"><button class="btn secondary" name="action" value="test">Comprobar conexión</button><button class="btn" name="action" value="activate">Activar Green API</button></div></form>
 <p class="cp-status-block">Al activar, el sistema comprueba la conexión y sustituye la entrada anterior. Los precios y las gráficas se conservan.</p>
 <form method="post"><?php ga_csrf_input();?><button class="btn secondary" name="action" value="pause">Pausar bot en todos los grupos</button></form>
 <?php if(!empty($last['updated'])):?><p class="cp-status-block">Última notificación procesada: <?=cp_h(cp_date((int)$last['updated'])->format('d/m/Y H:i:s'))?>.</p><?php endif;?>
 <p class="cp-status-block">Respuestas en espera: <?=(int)($outbox['pending']??0)?>. Una respuesta aceptada por Green API queda en su cola de envío; confirma su llegada en WhatsApp.</p>
 </section>
</div>
<?php endif;?>
<section class="cp-panel"><h3>Así participa el grupo</h3><div class="ga-process"><div><p>Publica uno o varios precios:</p><div class="cp-examples">Oregano 50
Chile ancho 90
Ajo 400</div><p>Se registran en silencio, en <strong>pesos mexicanos por kilogramo</strong>. La localidad se asigna en Compras y precios: Guadalajara, CDMX o Monterrey.</p></div><div><p>Para consultar:</p><div class="cp-examples">Asistente, precio del orégano
/precio chile ancho en CDMX</div><p>El bot muestra el precio reciente y lo compara con el histórico disponible. También acepta producto y precio en dos renglones del mismo mensaje.</p></div></div></section>
<form method="post"><?php ga_csrf_input();?><input type="hidden" name="action" value="settings"><section class="cp-panel"><h3>Preferencias de compras</h3>
<label><input type="checkbox" name="replies" <?=$settings['replies']?'checked':''?>> Permitir respuestas del bot (control general)</label>
<div class="ga-process"><label>Cotizaciones mínimas por período<input type="number" name="minimum" min="3" max="100" value="<?=cp_h($settings['minimum'])?>" required></label><label>Reducción para destacar una posible oportunidad (%)<input type="number" name="discount" min="1" max="50" step="0.5" value="<?=cp_h($settings['discount'])?>" required></label></div>
<p>Cada grupo conserva su propio histórico para las respuestas. Se comparan el mismo producto, localidad y condiciones. Se necesitan precios de al menos dos días diferentes; sin datos suficientes, el bot lo indica.</p><button class="btn" type="submit">Guardar preferencias</button></section></form>
<section class="cp-panel"><h3>Histórico y continuidad</h3><p>Inicio del histórico: <?=cp_h(cp_date((int)$settings['since'])->format('d/m/Y H:i'))?> · Hora de Ciudad de México. El receptor se recupera de interrupciones y evita repetir registros del mismo mensaje. <?=$evolution?'Evolution entrega las notificaciones al sistema. Una interrupción prolongada de WhatsApp o del servidor puede dejar mensajes sin registrar.':'Green API conserva las notificaciones pendientes durante 24 horas; después de una interrupción más larga puede haber mensajes faltantes.'?></p><p>Las fotos, audios y documentos no se interpretan. Los cambios o eliminaciones posteriores en WhatsApp se revisan manualmente en Compras y precios. Los mensajes de texto ambiguos quedan pendientes de revisión.</p>
<details class="ga-history"><summary>Otra conexión disponible</summary><p>Al cambiar de conexión se conserva el histórico y se siguen aplicando los permisos de cada grupo.</p><form method="post"><?php ga_csrf_input();?><button class="btn secondary" name="action" value="<?=$evolution?'activate':'activate_evolution'?>">Usar <?=$evolution?'Green API':'Evolution API'?></button></form></details></section>
</div></main></body></html>
