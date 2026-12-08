<?php
require_once 'auth.php'; verificarSesion();
require_once __DIR__ . '/includes/ui.php';
$rol=$_SESSION['rol']; $nombre=$_SESSION['nombre']; $active_module='home';
require_once __DIR__.'/includes/documents.php';
$files=sg_library_files();
$historyFile=__DIR__.'/documentos/upload_history.json';
$history=is_file($historyFile)?json_decode(file_get_contents($historyFile),true):[];
$history=is_array($history)?$history:[];
$recent=array_slice(array_reverse($history),0,4);
$areas=array_unique(array_filter(array_column($history,'area')));
$months=['ene','feb','mar','abr','may','jun','jul','ago','sep','oct','nov','dic'];
$now=new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City'));
$dateLabel=$now->format('d').' '.$months[(int)$now->format('n')-1].' '.$now->format('Y');
$tools=[['chat','Asistente IA','Consulta tus documentos o analiza una fotografía.','/sistema/modules/chat.php','Explorar conocimiento','navy']];
if(tieneAcceso(['admin','gerente']))$tools[]=['chart','Compras y precios','Consulta cotizaciones, históricos y oportunidades de compra.','/sistema/modules/compras.php','Revisar precios','teal'];
if(tieneAcceso(['admin','gerente']))array_unshift($tools,['file','Documentos','Carga archivos y obtén resúmenes con la información esencial.','/sistema/modules/documentos.php','Cargar y organizar','teal']);
if(tieneAcceso(['admin','gerente'])){ $tools[]=['chart','Reportes','Convierte tus datos en tablas, gráficas y reportes.','/sistema/modules/reportes.php','Generar un reporte','amber']; $tools[]=['activity','Indicadores','Revisa las métricas y los servicios de tu sistema.','/sistema/modules/kpis.php','Consultar indicadores','slate']; }
?>
<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Inicio — Sistema de Gestión</title><link rel="stylesheet" href="theme.css?v=20261029t1"><link rel="stylesheet" href="design-system.css?v=20261022m1"><link rel="stylesheet" href="assets/home.css?v=20261020r3"><script src="theme.js?v=20261029t1" defer></script><script src="assets/shell.js?v=20261020r3" defer></script></head>
<body><?php require __DIR__.'/modules/sidebar.php'; ?>
<main class="main">
 <header class="topbar"><h1><?= ui_icon('home') ?> Inicio <span class="header-separator">/</span><span class="header-page-label">Panel general</span></h1><div class="topbar-right"><span class="header-date"><?= ui_icon('calendar',15) ?><?= $dateLabel ?></span><button class="theme-btn" onclick="toggleTheme()" id="theme-icon" title="Cambiar tema" aria-label="Cambiar tema"><?= ui_icon('moon',17) ?></button><span class="header-avatar" aria-label="<?= htmlspecialchars($nombre,ENT_QUOTES) ?>"><?= htmlspecialchars(mb_strtoupper(mb_substr($nombre,0,1))) ?></span></div></header>
 <div class="content dashboard-content">
  <section class="dashboard-intro"><div><div class="eyebrow">VISTA GENERAL</div><h1>Bienvenido, <?= htmlspecialchars($nombre) ?><span class="greeting-dot">.</span></h1><p>Tu documentación y las herramientas de tu operación, en un mismo espacio.</p></div><?php if(tieneAcceso(['admin','gerente'])):?><a href="modules/documentos.php" class="btn"><?= ui_icon('plus',17) ?> Subir documento</a><?php else:?><a href="modules/chat.php" class="btn"><?= ui_icon('spark',17) ?> Consultar con IA</a><?php endif;?></section>
  <section class="overview-metrics" aria-label="Resumen de actividad">
   <article class="overview-metric"><div class="metric-top"><span>Documentos disponibles</span><span class="metric-symbol"><?= ui_icon('file',18) ?></span></div><strong><?= count($files) ?></strong><p>En tu biblioteca de conocimiento</p></article>
   <article class="overview-metric"><div class="metric-top"><span>Cargas registradas</span><span class="metric-symbol slate"><?= ui_icon('upload',18) ?></span></div><strong><?= count($history) ?></strong><p>En el historial del portal</p></article>
   <article class="overview-metric"><div class="metric-top"><span>Áreas con actividad</span><span class="metric-symbol amber"><?= ui_icon('layers',18) ?></span></div><strong><?= count($areas) ?></strong><p>Departamentos que han cargado archivos</p></article>
  </section>
  <div class="dashboard-grid">
   <section class="tools-section"><div class="section-heading"><h2>Herramientas de trabajo</h2><span>Elige cómo empezar</span></div><div class="tool-grid"><?php foreach($tools as [$icon,$title,$description,$url,$action,$color]): ?><a class="tool-card" href="<?= $url ?>"><div class="tool-top"><span class="tool-icon <?= $color ?>"><?= ui_icon($icon,22) ?></span><?= ui_icon('diagonal',17) ?></div><h3><?= $title ?></h3><p><?= $description ?></p><span class="tool-action"><?= $action ?> <?= ui_icon('arrow',15) ?></span></a><?php endforeach; ?></div></section>
   <aside class="recent-panel"><div class="section-heading"><h2>Actividad reciente</h2><span class="count-pill"><?= count($recent) ?></span></div><div class="activity-list"><?php if(!$recent): ?><p class="activity-empty">Las cargas de documentos aparecerán aquí.</p><?php endif; ?><?php foreach($recent as $item): ?><div class="activity-row"><span class="activity-icon"><?= ui_icon('file',17) ?></span><div class="activity-info"><strong title="<?= htmlspecialchars($item['nombre'],ENT_QUOTES) ?>"><?= htmlspecialchars($item['nombre']) ?></strong><span><?= htmlspecialchars($item['area'] ?? '') ?></span><time><?= htmlspecialchars(substr($item['fecha'] ?? '',0,10)) ?></time></div></div><?php endforeach; ?></div><?php if(tieneAcceso(['admin','gerente'])):?><a class="activity-link" href="modules/documentos.php">Ver historial de documentos <?= ui_icon('arrow',15) ?></a><?php else:?><a class="activity-link" href="modules/chat.php">Explorar biblioteca <?= ui_icon('arrow',15) ?></a><?php endif;?><div class="knowledge-note"><span class="knowledge-icon"><?= ui_icon('spark',21) ?></span><h3>Consulta más que texto</h3><p>Analiza fotografías y documentos con imágenes para comprender su contenido.</p><a href="modules/chat.php">Abrir el asistente <?= ui_icon('arrow',15) ?></a></div></aside>
  </div>
  <section class="library-panel"><div class="section-heading"><div><h2>Tu biblioteca</h2><p>Archivos disponibles para consultar con el asistente.</p></div><a href="modules/chat.php">Ver documentos <?= ui_icon('arrow',15) ?></a></div><div class="library-table-wrap"><table class="library-table"><thead><tr><th>Documento</th><th>Formato</th><th>Disponibilidad</th><th><span class="sr-only">Acción</span></th></tr></thead><tbody><?php foreach(array_slice($files,0,5) as $file): $base=basename($file);$display=basename($base,'.txt');$extension=strtoupper(pathinfo($display,PATHINFO_EXTENSION)) ?: 'TXT'; ?><tr><td><span class="library-file"><?= ui_icon('file',18) ?><span><?= htmlspecialchars($display) ?></span></span></td><td><span class="format-pill"><?= htmlspecialchars($extension) ?></span></td><td><span class="availability"><i></i> Listo para consulta</span></td><td><a class="row-action" href="modules/chat.php?documento=<?= rawurlencode($base) ?>" aria-label="Consultar <?= htmlspecialchars($display,ENT_QUOTES) ?>"><?= ui_icon('arrow',17) ?></a></td></tr><?php endforeach; ?><?php if(!$files): ?><tr><td colspan="4">Sube tu primer documento para empezar a construir la biblioteca.</td></tr><?php endif; ?></tbody></table></div></section>
  <footer class="dashboard-footer"><span>Sistema de Gestión <span> / </span> Planta de producción</span><span>Tu información, conectada.</span></footer>
 </div>
</main></body></html>
