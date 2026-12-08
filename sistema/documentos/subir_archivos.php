<?php
require_once dirname(__DIR__).'/includes/documents.php';
$SG_USER=sg_user(($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST');
$SG_CSRF=sg_csrf();
if(($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST')sg_require_csrf();
session_write_close();
// ============================================================
//  Configuración
// ============================================================
$MAX_FILE_SIZE   = 20 * 1024 * 1024; // 20 MB
$ALLOWED_TYPES   = [
    'application/pdf',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/msword',
    'image/jpeg',
    'image/png',
    'image/webp',
];
$ALLOWED_EXT = ['pdf','xlsx','xls','docx','jpg','jpeg','png','webp'];

$AREAS = [
    'produccion'    => 'Producción',
    'calidad'       => 'Calidad',
    'logistica'     => 'Logística',
    'mantenimiento' => 'Mantenimiento',
    'rrhh'          => 'Recursos Humanos',
    'sistemas'      => 'Sistemas / TI',
    'gerencia'      => 'Gerencia',
];

// ============================================================
//  Historial simple en JSON
// ============================================================
$HISTORY_FILE = __DIR__ . '/upload_history.json';

function loadHistory($file) {
    if (!file_exists($file)) return [];
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

function saveHistory($file, $history) {
    file_put_contents($file, json_encode($history, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

// ============================================================
//  Manejo del POST
// ============================================================
$response=['ok'=>false,'message'=>''];
if(($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST'){
 try {
  $backupLock=sg_config()['private_root'].'/ops/backup.lock';if(is_file($backupLock)&&filemtime($backupLock)>time()-900)throw new RuntimeException('Se está preparando un respaldo. Espera un momento y vuelve a cargar el archivo.');
  $area=is_string($_POST['area'] ?? null)?$_POST['area']:'';if(!isset($AREAS[$area]))throw new RuntimeException('Selecciona un área válida.');
  $file=$_FILES['archivo'] ?? [];if(($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name'] ?? ''))throw new RuntimeException('No se recibió correctamente el archivo.');
  if($file['size']>$MAX_FILE_SIZE)throw new RuntimeException('El archivo supera 20 MB.');$name=sg_name((string)$file['name']);$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$mime=mime_content_type($file['tmp_name']);
  if(!in_array($ext,$ALLOWED_EXT,true)||!sg_upload_type_valid($name,$file['tmp_name']))throw new RuntimeException('Tipo de archivo no permitido o estructura del archivo no válida.');
  if(in_array($ext,['jpg','jpeg','png','webp'])&&$file['size']>3*1024*1024)throw new RuntimeException('La fotografía supera 3 MB.');
  $send=filter_var($_POST['enviar_correo'] ?? false,FILTER_VALIDATE_BOOLEAN);$recipients=$send?array_values(array_unique(array_filter(array_map('trim',explode(',',(string)($_POST['destinatarios'] ?? '')))))):[];
  if($send&&(!$recipients||count($recipients)>10))throw new RuntimeException('Indica entre 1 y 10 correos válidos.');foreach($recipients as $email)if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Revisa los destinatarios.');
  $job=sg_new_job($file,$name,$AREAS[$area],$SG_USER,$send,$recipients);
  if(!empty($job['duplicate']))$response=['ok'=>true,'message'=>$job['message'],'duplicado'=>true];
  else {sg_dispatch_job($job);$response=['ok'=>true,'message'=>'Archivo recibido. Puedes seguir su procesamiento y confirmar cuándo está disponible en el chat.','job_id'=>$job['id']];
   $history=loadHistory($HISTORY_FILE);$history[]=['nombre'=>$name,'area'=>$AREAS[$area],'tipo'=>strtoupper($ext),'tamano'=>$file['size'],'fecha'=>(new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City')))->format('c'),'http_code'=>202,'destinatarios'=>implode(', ',$recipients),'envio_correo'=>$send,'job_id'=>$job['id']];saveHistory($HISTORY_FILE,array_slice($history,-50));
  }
 }catch(Throwable $e){$response=['ok'=>false,'message'=>$e instanceof RuntimeException||$e instanceof InvalidArgumentException?$e->getMessage():'No se pudo recibir el archivo. Reintenta desde Documentos.'];}
 header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');if(!$response['ok'])http_response_code(422);echo json_encode($response,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;
}

$history = loadHistory($HISTORY_FILE);
if($SG_USER['role']!=='admin')$history=[];

function formatBytes($bytes) {
    if ($bytes < 1024)    return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    return round($bytes / 1048576, 2) . ' MB';
}

function fileIcon($tipo) {
    return match($tipo) {
        'PDF'                    => '📄',
        'XLSX','XLS'             => '📊',
        'DOCX','DOC'             => '📝',
        'JPG','JPEG','PNG','WEBP'=> '🖼️',
        default                  => '📎',
    };
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Portal de Documentos — Sistema de Producción</title>
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  :root {
    --bg:          #0F1117;
    --surface:     #1C1F2B;
    --surface2:    #252938;
    --border:      #2E3347;
    --accent:      #3B82F6;
    --accent-dim:  #1D4ED8;
    --accent-glow: rgba(59,130,246,.15);
    --text:        #E2E8F0;
    --text-muted:  #8892A4;
    --success:     #10B981;
    --error:       #EF4444;
    --radius:      10px;
    --font:        'Inter', system-ui, sans-serif;
  }
  :root[data-theme="light"] {
    --bg:          #F8F9FC;
    --surface:     #FFFFFF;
    --surface2:    #F3F4F6;
    --border:      #E5E7EB;
    --accent:      #2563EB;
    --accent-dim:  #1D4ED8;
    --accent-glow: rgba(37,99,235,.08);
    --text:        #111827;
    --text-muted:  #6B7280;
    --success:     #10B981;
    --error:       #EF4444;
  }
  body { font-family: var(--font); background: var(--bg); color: var(--text); min-height: 100vh; display: flex; flex-direction: column; }
  header { display: flex; align-items: center; gap: 14px; padding: 18px 32px; border-bottom: 1px solid var(--border); background: var(--surface); }
  .logo-mark { width: 36px; height: 36px; background: var(--accent); border-radius: 8px; display: grid; place-items: center; font-size: 18px; flex-shrink: 0; }
  header h1 { font-size: 15px; font-weight: 600; letter-spacing: -.01em; line-height: 1.2; }
  header p  { font-size: 12px; color: var(--text-muted); margin-top: 2px; }
  .status-dot { margin-left: auto; display: flex; align-items: center; gap: 7px; font-size: 12px; color: var(--text-muted); }
  .dot { width: 7px; height: 7px; border-radius: 50%; background: var(--success); box-shadow: 0 0 6px var(--success); animation: pulse 2s ease-in-out infinite; }
  @keyframes pulse { 0%,100%{opacity:1} 50%{opacity:.4} }
  main { flex: 1; display: grid; grid-template-columns: 420px 1fr; max-width: 1200px; width: 100%; margin: 0 auto; padding: 32px 24px; gap: 24px; align-items: start; }
  .card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); padding: 24px; }
  .card-title { font-size: 13px; font-weight: 600; color: var(--text-muted); margin-bottom: 20px; letter-spacing: .03em; }
  .dropzone { border: 2px dashed var(--border); border-radius: var(--radius); padding: 36px 24px; text-align: center; cursor: pointer; transition: border-color .2s, background .2s; position: relative; }
  .dropzone:hover, .dropzone.drag-over { border-color: var(--accent); background: var(--accent-glow); }
  .dropzone input[type="file"] { position: absolute; inset: 0; opacity: 0; cursor: pointer; width: 100%; height: 100%; }
  .dropzone-icon { font-size: 32px; margin-bottom: 10px; display: block; }
  .dropzone h3 { font-size: 14px; font-weight: 500; margin-bottom: 4px; }
  .dropzone p  { font-size: 12px; color: var(--text-muted); }
  .file-preview { display: none; align-items: center; gap: 12px; background: var(--surface2); border-radius: 8px; padding: 12px 14px; margin-top: 12px; text-align: left; }
  .file-preview.show { display: flex; }
  .file-preview .ficon { font-size: 22px; flex-shrink: 0; }
  .file-preview .fname { font-size: 13px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .file-preview .fsize { font-size: 11px; color: var(--text-muted); }
  .remove-file { margin-left: auto; background: none; border: none; color: var(--text-muted); cursor: pointer; font-size: 16px; padding: 4px; border-radius: 4px; transition: color .15s; flex-shrink: 0; }
  .remove-file:hover { color: var(--error); }
  .field { margin-top: 18px; }
  label { display: block; font-size: 12px; font-weight: 500; color: var(--text-muted); margin-bottom: 7px; }
  select { width: 100%; background: var(--surface2); border: 1px solid var(--border); border-radius: 8px; color: var(--text); font-family: var(--font); font-size: 14px; padding: 10px 14px; appearance: none; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%238892A4' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right 12px center; padding-right: 36px; cursor: pointer; transition: border-color .2s; }
  select:focus { outline: none; border-color: var(--accent); }

  /* ── Campo de destinatarios con tags ── */
  .tag-field { background: var(--surface2); border: 1px solid var(--border); border-radius: 8px; padding: 8px 10px; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; min-height: 44px; cursor: text; transition: border-color .2s; }
  .tag-field:focus-within { border-color: var(--accent); }
  .tag { display: flex; align-items: center; gap: 5px; background: var(--accent-glow); border: 1px solid rgba(59,130,246,.35); color: #93C5FD; font-size: 12px; font-weight: 500; padding: 3px 8px; border-radius: 20px; white-space: nowrap; }
  .tag-remove { background: none; border: none; color: #93C5FD; cursor: pointer; font-size: 14px; line-height: 1; padding: 0; opacity: .7; }
  .tag-remove:hover { opacity: 1; }
  .tag-input { background: none; border: none; outline: none; color: var(--text); font-family: var(--font); font-size: 13px; flex: 1; min-width: 160px; padding: 2px 0; }
  .tag-input::placeholder { color: var(--text-muted); }
  .email-choice { display: flex; align-items: flex-start; gap: 10px; cursor: pointer; font-size: 13px; color: var(--text); line-height: 1.5; }
  .email-choice input { margin-top: 3px; accent-color: var(--accent); flex-shrink: 0; }
  #email-fields[hidden] { display: none; }
  .tag-hint { font-size: 11px; color: var(--text-muted); margin-top: 5px; }

  .badges { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 16px; }
  .badge { font-size: 11px; font-weight: 500; padding: 3px 8px; border-radius: 4px; background: var(--surface2); color: var(--text-muted); border: 1px solid var(--border); }
  .btn-submit { width: 100%; margin-top: 20px; padding: 12px; background: var(--accent); color: #fff; font-family: var(--font); font-size: 14px; font-weight: 600; border: none; border-radius: 8px; cursor: pointer; transition: background .2s, transform .1s; display: flex; align-items: center; justify-content: center; gap: 8px; }
  .btn-submit:hover:not(:disabled) { background: var(--accent-dim); }
  .btn-submit:active:not(:disabled) { transform: scale(.98); }
  .btn-submit:disabled { opacity: .5; cursor: not-allowed; }
  .spinner { display: none; width: 16px; height: 16px; border: 2px solid rgba(255,255,255,.3); border-top-color: #fff; border-radius: 50%; animation: spin .7s linear infinite; }
  @keyframes spin { to { transform: rotate(360deg); } }
  .alert { display: none; margin-top: 16px; padding: 12px 14px; border-radius: 8px; font-size: 13px; font-weight: 500; align-items: center; gap: 10px; }
  .alert.show { display: flex; }
  .alert.success { background: rgba(16,185,129,.12); color: #6EE7B7; border: 1px solid rgba(16,185,129,.25); }
  .alert.error   { background: rgba(239,68,68,.12);  color: #FCA5A5; border: 1px solid rgba(239,68,68,.25); }
  .history-list { display: flex; flex-direction: column; gap: 8px; }
  .history-item { display: grid; grid-template-columns: 32px 1fr auto; align-items: center; gap: 12px; background: var(--surface2); border: 1px solid var(--border); border-radius: 8px; padding: 12px 14px; transition: border-color .2s; }
  .history-item:hover { border-color: #3E4560; }
  .h-icon { font-size: 20px; text-align: center; }
  .h-name { font-size: 13px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .h-meta { font-size: 11px; color: var(--text-muted); margin-top: 2px; }
  .h-dest { font-size: 11px; color: var(--text-muted); margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .h-right { text-align: right; flex-shrink: 0; }
  .h-area { font-size: 11px; font-weight: 600; padding: 3px 8px; border-radius: 4px; background: var(--accent-glow); color: #93C5FD; border: 1px solid rgba(59,130,246,.25); white-space: nowrap; }
  .h-date { font-size: 11px; color: var(--text-muted); margin-top: 4px; }
  .empty-state { text-align: center; padding: 48px 0; color: var(--text-muted); font-size: 14px; }
  .empty-state span { display: block; font-size: 32px; margin-bottom: 10px; }
  @media (max-width: 860px) { main { grid-template-columns: 1fr; padding: 20px 16px; } header { padding: 14px 20px; } }
</style>
<link rel="stylesheet" href="/sistema/theme.css?v=20261029t1">
<link rel="stylesheet" href="/sistema/assets/workspace.css?v=20261020r3">
<script src="/sistema/assets/workspace.js?v=20261021correo1" defer></script>
<link rel="stylesheet" href="/sistema/documentos/biblioteca.css?v=20261022m1">
</head>
<body class="upload-page">
<header>
  <div class="logo-mark">⚙️</div>
  <div>
    <h1>Sistema de Documentación</h1>
    <p>Planta de producción · Resúmenes con GroqCloud</p>
  </div>
  <div class="status-dot">
    <span class="dot"></span>
    Portal documental
  </div>
</header>
<div class="sg-documents" id="sg-documentos" data-admin="<?=$SG_USER['role']==='admin'?'1':'0'?>" data-csrf="<?=htmlspecialchars($SG_CSRF,ENT_QUOTES)?>">
<main>
  <section class="portal-intro"><div><h2>Gestión documental</h2><p>Carga, analiza y comparte la información de tu equipo.</p></div><a class="portal-link" href="/sistema/modules/chat.php" target="_top">Consultar documentos <svg class="ui-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><use href="/sistema/assets/icons.svg#arrow"></use></svg></a></section>
  <!-- ── Panel izquierdo: formulario ── -->
  <div class="card">
    <p class="card-title">Nuevo documento</p>

    <?php if (!empty($response['message']) && empty($_SERVER['HTTP_X_REQUESTED_WITH'])): ?>
    <div class="alert <?= $response['ok'] ? 'success' : 'error' ?> show">
      <?= $response['ok'] ? '✓' : '✗' ?> <?= htmlspecialchars($response['message']) ?>
    </div>
    <?php endif; ?>

    <div id="js-alert" class="alert"></div>

    <form id="upload-form" method="post" enctype="multipart/form-data" novalidate>

      <!-- Dropzone -->
      <div class="dropzone" id="dropzone">
        <input type="file" name="archivo" id="file-input"
               accept=".pdf,.xlsx,.xls,.docx,.jpg,.jpeg,.png,.webp">
        <span class="dropzone-icon">📂</span>
        <h3>Arrastra tu archivo aquí</h3>
        <p>o haz clic para seleccionarlo</p>
      </div>

      <div class="file-preview" id="file-preview">
        <span class="ficon" id="preview-icon">📄</span>
        <div style="min-width:0">
          <div class="fname" id="preview-name"></div>
          <div class="fsize" id="preview-size"></div>
        </div>
        <button type="button" class="remove-file" id="remove-file" title="Quitar archivo">✕</button>
      </div>

      <div class="badges">
        <span class="badge">PDF</span>
        <span class="badge">XLSX</span>
        <span class="badge">DOCX</span>
        <span class="badge">JPG · PNG</span>
        <span class="badge">Documentos: máx. 20 MB · Imágenes: máx. 3 MB</span>
        <p class="upload-disclosure">GroqCloud analiza el texto y hasta 3 imágenes principales. Para respetar su límite, la síntesis puede usar fragmentos representativos; el original y el texto extraído completo se conservan.</p><details class="upload-details"><summary>Ver límites de lectura</summary><p class="tag-hint">PDF, Word y Excel XLSX admiten imágenes y páginas visuales principales. Máximo 16 000 caracteres extraídos y 3 MB de imágenes. XLS antiguo: solo celdas. La resolución de las imágenes se adapta al presupuesto de entrada. Las selecciones de texto y lecturas visuales parciales se indican en el resumen.</p></details>
      </div>

      <!-- Área -->
      <div class="field">
        <label for="area">Área / Departamento</label>
        <select name="area" id="area" required>
          <option value="">— Selecciona un área —</option>
          <?php foreach ($AREAS as $val => $label): ?>
          <option value="<?= $val ?>"><?= $label ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field">
        <label class="email-choice" for="enviar-correo">
          <input type="checkbox" id="enviar-correo" name="enviar_correo" value="1" aria-controls="email-fields" aria-describedby="email-help">
          <span>Enviar también el resumen por correo</span>
        </label>
        <p class="tag-hint" id="email-help">Opcional. El documento se guarda para consultarlo en el chat con IA aunque no envíes correo.</p>
      </div>

      <!-- Destinatarios opcionales -->
      <div class="field" id="email-fields" hidden>
        <label for="tag-input">Destinatarios del correo</label>
        <div class="tag-field" id="tag-field" onclick="document.getElementById('tag-input').focus()">
          <input type="text" id="tag-input" class="tag-input" disabled
                 placeholder="correo@empresa.com y presiona Enter o coma">
        </div>
        <p class="tag-hint">Presiona <strong>Enter</strong> o <strong>,</strong> para confirmar cada correo</p>
        <!-- Campo oculto que se envía al servidor -->
        <input type="hidden" name="destinatarios" id="destinatarios-hidden" disabled>
      </div>

      <button type="submit" class="btn-submit" id="submit-btn">
        <span class="spinner" id="spinner"></span>
        <span id="btn-label">Guardar y analizar documento</span>
      </button>

    </form>
  </div>

 <div class="sg-panel"><h3>Procesamiento de archivos</h3><div data-jobs>Cargando estados…</div></div></main>
 <div class="sg-heading"><div><h2>Tu biblioteca, con seguimiento</h2><p>Consulta el estado de las cargas y la versión vigente de cada documento.</p></div><div class="sg-actions"><button type="button" class="sg-button" data-refresh>Actualizar</button><?php if($SG_USER['role']==='admin'):?><button type="button" class="sg-button" data-sync>Sincronizar archivos existentes</button><?php endif;?></div></div>
 <div class="sg-notice" data-notice hidden role="status"></div>
 <div class="sg-panel"><h3>Documentos y versiones</h3><p class="sg-muted">La biblioteca es compartida. El historial del chat es privado por cuenta. Las modificaciones de archivos existentes requieren aprobación de administración.</p><div data-library>Cargando biblioteca…</div></div>
</div>
<?php if($SG_USER['role']==='admin'):?><details class="sg-legacy"><summary>Actividad anterior y envíos de correo</summary>
  <!-- ── Panel derecho: historial ── -->
  <div class="card">
    <p class="card-title">Actividad documental</p><div class="history-search"><svg class="ui-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><use href="/sistema/assets/icons.svg#search"></use></svg><input type="search" id="history-search" placeholder="Buscar archivo o área..." aria-label="Buscar en el historial"></div><p class="history-no-results" id="history-no-results" hidden>No hay documentos que coincidan con tu búsqueda.</p>
    <?php if (empty($history)): ?>
    <div class="empty-state">
      <span>📭</span>
      Aún no se han cargado documentos.<br>Los registros aparecerán aquí.
    </div>
    <?php else: ?>
    <div class="history-list">
      <?php foreach (array_reverse($history) as $item): ?>
      <div class="history-item">
        <div class="h-icon"><?= fileIcon($item['tipo']) ?></div>
        <div style="min-width:0">
          <div class="h-name"><?= htmlspecialchars($item['nombre']) ?></div>
          <div class="h-meta"><?= $item['tipo'] ?> · <?= formatBytes($item['tamano']) ?></div>
          <?php if (!empty($item['destinatarios'])): ?>
          <div class="h-dest">✉️ <?= htmlspecialchars($item['destinatarios']) ?></div>
          <?php else: ?>
          <div class="h-dest">Solo biblioteca · Sin correo</div>
          <?php endif; ?>
        </div>
        <div class="h-right">
          <div class="h-area"><?= htmlspecialchars($item['area']) ?></div>
          <div class="h-date"><?= $item['fecha'] ?></div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

</details><?php endif;?>

<dialog id="sg-versiones" aria-labelledby="sg-version-title"><div class="sg-heading"><h2 id="sg-version-title" data-version-title>Versiones</h2><button type="button" class="sg-button" data-close>Cerrar</button></div><div data-version-list></div></dialog>

<script>
const form        = document.getElementById('upload-form');
const dropzone    = document.getElementById('dropzone');
const fileInput   = document.getElementById('file-input');
const preview     = document.getElementById('file-preview');
const previewIcon = document.getElementById('preview-icon');
const previewName = document.getElementById('preview-name');
const previewSize = document.getElementById('preview-size');
const removeBtn   = document.getElementById('remove-file');
const submitBtn   = document.getElementById('submit-btn');
const spinner     = document.getElementById('spinner');
const btnLabel    = document.getElementById('btn-label');
const alertEl     = document.getElementById('js-alert');
const tagField    = document.getElementById('tag-field');
const tagInput    = document.getElementById('tag-input');
const hiddenDest  = document.getElementById('destinatarios-hidden');
const sendEmail   = document.getElementById('enviar-correo');
const emailFields = document.getElementById('email-fields');

function actualizarEnvioCorreo() {
  emailFields.hidden = !sendEmail.checked;
  tagInput.disabled = !sendEmail.checked;
  hiddenDest.disabled = !sendEmail.checked;
  if (!submitBtn.disabled) btnLabel.textContent = sendEmail.checked ? 'Guardar y enviar resumen' : 'Guardar y analizar documento';
}
sendEmail.addEventListener('change', actualizarEnvioCorreo);
actualizarEnvioCorreo();

const ICONS = { pdf:'📄', xlsx:'📊', xls:'📊', docx:'📝', doc:'📝', jpg:'🖼️', jpeg:'🖼️', png:'🖼️', webp:'🖼️' };
let tags = [];

function formatBytes(b) {
  if (b < 1024)    return b + ' B';
  if (b < 1048576) return (b/1024).toFixed(1) + ' KB';
  return (b/1048576).toFixed(2) + ' MB';
}

// ── Tags de destinatarios ──
function esEmailValido(email) {
  return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim());
}

function agregarTag(valor) {
  const email = valor.trim().replace(/,+$/, '');
  if (!email) return;
  if (!esEmailValido(email)) {
    showAlert('error', '"' + email + '" no es un correo válido.');
    return;
  }
  if (tags.includes(email)) { tagInput.value = ''; return; }
  tags.push(email);
  renderTags();
  tagInput.value = '';
  actualizarHidden();
}

function eliminarTag(email) {
  tags = tags.filter(t => t !== email);
  renderTags();
  actualizarHidden();
}

function renderTags() {
  // Quitar tags existentes del DOM (no el input)
  tagField.querySelectorAll('.tag').forEach(t => t.remove());
  tags.forEach(email => {
    const tag = document.createElement('span');
    tag.className = 'tag';
    tag.innerHTML = email + '<button type="button" class="tag-remove" aria-label="Quitar">×</button>';
    tag.querySelector('.tag-remove').addEventListener('click', () => eliminarTag(email));
    tagField.insertBefore(tag, tagInput);
  });
}

function actualizarHidden() {
  hiddenDest.value = tags.join(',');
}

tagInput.addEventListener('keydown', e => {
  if (e.key === 'Enter') { e.preventDefault(); agregarTag(tagInput.value); }
  if (e.key === 'Backspace' && tagInput.value === '' && tags.length > 0) {
    eliminarTag(tags[tags.length - 1]);
  }
});

tagInput.addEventListener('input', () => {
  if (tagInput.value.endsWith(',')) agregarTag(tagInput.value);
});

tagInput.addEventListener('blur', () => {
  if (tagInput.value.trim()) agregarTag(tagInput.value);
});

// ── Archivo ──
function showFile(file) {
  const ext = file.name.split('.').pop().toLowerCase();
  previewIcon.textContent = ICONS[ext] || '📎';
  previewName.textContent = file.name;
  previewSize.textContent = formatBytes(file.size);
  preview.classList.add('show');
  dropzone.style.display = 'none';
}

function clearFile() {
  fileInput.value = '';
  preview.classList.remove('show');
  dropzone.style.display = '';
}

fileInput.addEventListener('change', () => { if (fileInput.files[0]) showFile(fileInput.files[0]); });
removeBtn.addEventListener('click', clearFile);

['dragenter','dragover'].forEach(e => dropzone.addEventListener(e, ev => { ev.preventDefault(); dropzone.classList.add('drag-over'); }));
['dragleave','drop'].forEach(e => dropzone.addEventListener(e, ev => { ev.preventDefault(); dropzone.classList.remove('drag-over'); }));
dropzone.addEventListener('drop', ev => {
  const file = ev.dataTransfer.files[0];
  if (!file) return;
  const dt = new DataTransfer(); dt.items.add(file);
  fileInput.files = dt.files;
  showFile(file);
});

// ── Submit AJAX ──
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  alertEl.className = 'alert'; alertEl.textContent = '';

  // Confirmar tag si quedó algo escrito sin Enter
  if (sendEmail.checked && tagInput.value.trim()) {
    agregarTag(tagInput.value);
    if (tagInput.value.trim()) return;
  }

  if (!fileInput.files[0]) { showAlert('error', 'Selecciona un archivo primero.'); return; }
  if (!document.getElementById('area').value) { showAlert('error', 'Selecciona el área de destino.'); return; }
  if (sendEmail.checked && tags.length === 0) { showAlert('error', 'Agrega al menos un correo destinatario o desactiva el envío por correo.'); return; }

  submitBtn.disabled = true;
  spinner.style.display = 'block';
  btnLabel.textContent = 'Enviando…';

  try {
    const fd = new FormData(form);
    const res = await fetch('', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': document.getElementById('sg-documentos').dataset.csrf } });
    const data = await res.json();
    showAlert(data.ok ? 'success' : 'error', data.message);
    if (data.ok) {
      clearFile();
      document.getElementById('area').value = '';
      tags = []; renderTags(); actualizarHidden();
      if(window.refrescarDocumentosSistema){await window.refrescarDocumentosSistema();document.querySelector('[data-jobs]').closest('.sg-panel').scrollIntoView({behavior:'smooth',block:'start'});}
    }
  } catch (err) {
    showAlert('error', 'Error de conexión. Verifica que el servidor esté activo.');
  } finally {
    submitBtn.disabled = false;
    spinner.style.display = 'none';
    actualizarEnvioCorreo();
  }
});

function showAlert(type, msg) {
  alertEl.className = 'alert ' + type + ' show';
  alertEl.textContent = (type === 'success' ? '✓ ' : '✗ ') + msg;
}

// ── Sincronización de tema con localStorage (compatible con iframe y standalone) ──
function aplicarTema(theme) {
  document.documentElement.setAttribute('data-theme', theme || 'dark');
}

// ── Aplicar tema desde cookie (funciona en iframe y standalone) ──
(function() {
  const match = document.cookie.match(/(?:^|; )site_theme=([^;]*)/);
  const theme = match ? match[1] : (localStorage.getItem('dashboard_theme') || 'dark');
  document.documentElement.setAttribute('data-theme', theme);
})();

// Escuchar cambios de localStorage (otra pestaña)
window.addEventListener('storage', function(e) {
  if (e.key === 'dashboard_theme') document.documentElement.setAttribute('data-theme', e.newValue || 'dark');
});

// Escuchar postMessage como fallback
window.addEventListener('message', function(e) {
  if (e.data && e.data.type === 'set-theme') document.documentElement.setAttribute('data-theme', e.data.theme);
});
</script>
<script src="/sistema/documentos/biblioteca.js?v=20261022m1" defer></script>
</body>
</html>
