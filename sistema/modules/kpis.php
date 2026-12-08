<?php
require_once '../auth.php';
require_once dirname(__DIR__).'/includes/documents.php';
verificarSesion();
verificarRol(['admin', 'gerente']);
$nombre = $_SESSION['nombre'];
$rol    = $_SESSION['rol'];
$active_module = 'kpis';

// Same count as Inicio: current, non-archived catalog documents.
$docs_count = count(sg_library_files());

// Service addresses come from the private configuration so the page works after migration.
$config     = sg_config();
$chroma_url = rtrim($config['chroma_url'], '/');
$ollama_url = rtrim($config['ollama_url'], '/');
$n8n_url    = rtrim($config['n8n_url'], '/');
$evolution_url = '';
try { $evolution_url = rtrim((string)(sg_whatsapp_config()['evolution_url'] ?? ''), '/'); } catch (Throwable) {}
function servicePort(string $url): string { $port = parse_url($url, PHP_URL_PORT); return $port ? 'Puerto '.$port : (parse_url($url, PHP_URL_HOST) ?: 'Sin configurar'); }

$chroma_count = 0;
$ch = curl_init($chroma_url.'/api/v2/tenants/default_tenant/databases/default_database/collections/documentos');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
$res = curl_exec($ch); curl_close($ch);
if ($res !== false) {
    $col = json_decode($res, true);
    $col_id = $col['id'] ?? '';
    if ($col_id) {
        $ch2 = curl_init($chroma_url.'/api/v2/tenants/default_tenant/databases/default_database/collections/'.rawurlencode($col_id).'/count');
        curl_setopt_array($ch2, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
        $res2 = curl_exec($ch2); curl_close($ch2);
        if ($res2 !== false) $chroma_count = (int)$res2;
    }
}

function checkService($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>2, CURLOPT_NOBODY=>true]);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code > 0;
}

// Check the response provider through the existing authenticated bridge.
// The 'estado' action lists models; it does not generate an AI response.
require_once dirname(__DIR__).'/documentos/groq_bridge.php';
$groq_state = consultarPuenteGroq(['accion'=>'estado'],10);
$groq_ok = ($groq_state['ok'] ?? false) === true;

// Ollama is retained only for local semantic document search.
$ollama_ok = false; $embedding_ok = false;
$embeddingCheck = curl_init($ollama_url.'/api/tags');
curl_setopt_array($embeddingCheck,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>1,CURLOPT_TIMEOUT=>2]);
$embeddingRaw = curl_exec($embeddingCheck);
$embeddingStatus = curl_getinfo($embeddingCheck,CURLINFO_HTTP_CODE);
curl_close($embeddingCheck);
if(is_string($embeddingRaw)&&$embeddingStatus===200){
    $embeddingData=json_decode($embeddingRaw,true);
    $ollama_ok=is_array($embeddingData['models'] ?? null);
    foreach($embeddingData['models'] ?? [] as $entry){
        $model=(string)($entry['name'] ?? $entry['model'] ?? '');
        if($model==='nomic-embed-text'||str_starts_with($model,'nomic-embed-text:'))$embedding_ok=true;
    }
}

$chroma_ok   = checkService($chroma_url);
$n8n_ok      = checkService($n8n_url);
$whatsapp_ok = $evolution_url !== '' && checkService($evolution_url);

// Fecha y hora de la planta, independientes de la zona predeterminada de PHP.
$hora_indicadores = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>KPIs — Sistema de Gestión</title>
<link rel="stylesheet" href="../theme.css?v=20261029t1">
<link rel="stylesheet" href="shared_styles.css">
<style>
  .kpis { display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:16px; margin-bottom:32px; }
  .kpi-card { background:var(--surface); border:1px solid var(--border); border-radius:12px; padding:20px 24px; box-shadow:var(--card-shadow); }
  .kpi-icon  { font-size:24px; margin-bottom:12px; }
  .kpi-value { font-size:32px; font-weight:600; line-height:1; }
  .kpi-label { font-size:12px; color:var(--muted); margin-top:4px; }
  .services  { display:grid; grid-template-columns:repeat(6,minmax(0,1fr)); gap:16px; }
  .services .service-card { grid-column:span 2; }
  .services .service-card:nth-last-child(-n+2) { grid-column:span 3; }
  .service-note { color:var(--muted);font-size:12px;line-height:1.7;margin:14px 0 0; }
  @media(max-width:1050px){.services{grid-template-columns:repeat(2,minmax(0,1fr))}.services .service-card,.services .service-card:nth-last-child(-n+2){grid-column:auto}.services .service-card:last-child{grid-column:1/-1}}
  @media(max-width:650px){.services{grid-template-columns:1fr}.services .service-card,.services .service-card:nth-last-child(-n+2),.services .service-card:last-child{grid-column:auto}}
  .service-card { background:var(--surface); border:1px solid var(--border); border-radius:12px; padding:16px 20px; display:flex; align-items:center; gap:14px; box-shadow:var(--card-shadow); }
  .service-dot { width:10px;height:10px; border-radius:50%; flex-shrink:0; }
  .service-dot.ok  { background:#10B981; box-shadow:0 0 6px #10B981; }
  .service-dot.err { background:#EF4444; box-shadow:0 0 6px #EF4444; }
  .service-name   { font-size:13px; font-weight:500; }
  .service-status { font-size:11px; color:var(--muted); margin-top:2px; }
  .service-icon,.service-local-icon { font-size:22px; margin-left:auto; }
  .refresh-btn { font-size:12px; color:var(--accent); background:none; border:1px solid var(--accent); border-radius:6px; padding:5px 12px; cursor:pointer; font-family:var(--font); transition:background .2s; }
  .refresh-btn:hover { background:var(--accent); color:#fff; }
</style>
<link rel="stylesheet" href="/sistema/design-system.css?v=20261022m1">
<link rel="stylesheet" href="/sistema/modules/kpis-ia.css?v=20261026q1">
<script src="/sistema/assets/shell.js?v=20261020r3" defer></script>
</head>
<body>
<script src="../theme.js?v=20261029t1"></script>
<?php require_once 'sidebar.php'; ?>
<div class="main">
  <div class="topbar">
    <h1>📈 KPIs y Métricas</h1>
    <div class="topbar-right">
      <button class="refresh-btn" onclick="location.reload()">↻ Actualizar</button>
      <div class="breadcrumb"><a href="../home.php">Inicio</a> / KPIs</div>
      <button class="theme-btn" onclick="toggleTheme()" id="theme-icon" title="Cambiar tema">🌙</button>
    </div>
  </div>
  <div class="content">

    <div class="section-title">Indicadores del sistema</div>
    <div class="kpis">
      <div class="kpi-card"><div class="kpi-icon">📄</div><div class="kpi-value"><?= $docs_count ?></div><div class="kpi-label">Documentos indexados</div></div>
      <div class="kpi-card"><div class="kpi-icon">🧠</div><div class="kpi-value"><?= $chroma_count ?></div><div class="kpi-label">Fragmentos RAG</div></div>
      <div class="kpi-card"><div class="kpi-icon">📅</div><div class="kpi-value" id="kpi-fecha"><?= $hora_indicadores->format('d/m/Y') ?></div><div class="kpi-label">Fecha actual</div></div>
      <div class="kpi-card"><div class="kpi-icon">⏱️</div><div class="kpi-value" id="kpi-hora" data-servidor-ms="<?= $hora_indicadores->format('Uv') ?>" data-zona="America/Mexico_City" style="font-variant-numeric:tabular-nums"><?= $hora_indicadores->format('H:i:s') ?></div><div class="kpi-label">Hora del servidor · Guadalajara</div><div class="kpi-label">UTC<?= $hora_indicadores->format('P') ?></div></div>
    </div>

    <?php require __DIR__.'/kpis-ia.php'; ?>

    <div class="section-title">Estado de servicios</div>
    <div class="services">
      <div class="service-card">
        <div class="service-dot <?= $groq_ok ? 'ok' : 'err' ?>"></div>
        <div><div class="service-name">Asistente IA · GroqCloud</div><div class="service-status"><?= $groq_ok ? 'Conexión verificada · Modelo disponible' : 'No se pudo verificar la conexión' ?></div></div>
        <div class="service-icon">🤖</div>
      </div>
      <div class="service-card">
        <div class="service-dot <?= $embedding_ok ? 'ok' : 'err' ?>"></div>
        <div><div class="service-name">Búsqueda documental local</div><div class="service-status"><?= $embedding_ok ? 'Disponible · nomic-embed-text' : ($ollama_ok ? 'Modelo de búsqueda no disponible' : 'Servicio local no disponible') ?></div><div class="service-status">Ollama · Vectores de búsqueda</div></div>
        <div class="service-local-icon" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/></svg></div>
      </div>
      <div class="service-card">
        <div class="service-dot <?= $chroma_ok ? 'ok' : 'err' ?>"></div>
        <div><div class="service-name">ChromaDB</div><div class="service-status"><?= $chroma_ok ? 'En línea · '.htmlspecialchars(servicePort($chroma_url)) : 'Fuera de línea' ?></div></div>
        <div class="service-icon">🗄️</div>
      </div>
      <div class="service-card">
        <div class="service-dot <?= $n8n_ok ? 'ok' : 'err' ?>"></div>
        <div><div class="service-name">n8n</div><div class="service-status"><?= $n8n_ok ? 'En línea · '.htmlspecialchars(servicePort($n8n_url)) : 'Fuera de línea' ?></div></div>
        <div class="service-icon">⚡</div>
      </div>
      <div class="service-card">
        <div class="service-dot <?= $whatsapp_ok ? 'ok' : 'err' ?>"></div>
        <div><div class="service-name">WhatsApp API</div><div class="service-status"><?= $whatsapp_ok ? 'En línea · '.htmlspecialchars(servicePort($evolution_url)) : 'Fuera de línea' ?></div></div>
        <div class="service-icon">💬</div>
      </div>
    </div>
    <p class="service-note">GroqCloud genera las respuestas del asistente. Ollama y ChromaDB apoyan la búsqueda dentro de tus documentos. Las comprobaciones de conexión no generan respuestas de IA.</p>

  </div>
</div>
<script src="/sistema/modules/kpis-reloj.js?v=20261026h1" defer></script>
<script src="/sistema/modules/kpis-ia.js?v=20261026q1" defer></script>
</body>
</html>
