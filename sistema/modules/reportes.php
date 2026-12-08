<?php
require_once '../auth.php';
if (!isset($_SESSION['usuario'])) { header('Location: /sistema/index.php'); exit; }
if (!in_array($_SESSION['rol'] ?? '', ['admin','gerente'], true)) { header('Location: /sistema/home.php'); exit; }
$nombre = $_SESSION['nombre']; $rol = $_SESSION['rol']; $active_module = 'reportes';
$_SESSION['reportes_csrf'] ??= bin2hex(random_bytes(32));
require_once dirname(__DIR__).'/includes/documents.php';
$documentos=array_column(array_values(array_filter(sg_documents(),fn($d)=>!$d['archived']&&$d['version_id'])),'name');
sort($documentos, SORT_NATURAL | SORT_FLAG_CASE);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="reportes-csrf" content="<?= htmlspecialchars($_SESSION['reportes_csrf'], ENT_QUOTES) ?>">
<title>Reportes — Sistema de Gestión</title>
<link rel="stylesheet" href="../theme.css?v=20261029t1"><link rel="stylesheet" href="shared_styles.css"><link rel="stylesheet" href="reportes.css?v=20261021d">
<link rel="stylesheet" href="/sistema/design-system.css?v=20261022m1">
<script src="/sistema/assets/shell.js?v=20261020r3" defer></script>
</head>
<body>
<script src="../theme.js?v=20261029t1"></script>
<?php require_once 'sidebar.php'; ?>
<main class="main">
  <div class="topbar"><h1>📊 Reportes</h1><div class="topbar-right"><div class="breadcrumb"><a href="../home.php">Inicio</a> / Reportes</div><button class="theme-btn" onclick="toggleTheme()" id="theme-icon" title="Cambiar tema">🌙</button></div></div>
  <div class="content reports-content">
    <div class="report-intro"><div><h2>Tablas y gráficas de tus documentos</h2><p>Carga el archivo original. Organizamos sus tablas y seleccionamos los datos comparables.</p></div><span class="intro-label">PDF · Word · Excel · CSV</span></div>
    <section class="card source-card" aria-labelledby="source-title">
      <h2 id="source-title">1. Elige el documento</h2>
      <form id="report-form">
        <div class="source-grid">
          <div class="field"><label for="archivo">Cargar archivo</label><input id="archivo" name="archivo" type="file" accept=".pdf,.docx,.xlsx,.csv,.txt"><small>PDF con texto, DOCX, XLSX, CSV o TXT. Máximo 20 MB.</small></div>
          <div class="field"><label for="doc-select">O usar un documento disponible</label><select id="doc-select" name="documento"><option value="">Selecciona un documento</option><?php foreach ($documentos as $doc): ?><option value="<?= htmlspecialchars($doc, ENT_QUOTES) ?>"><?= htmlspecialchars($doc) ?></option><?php endforeach; ?></select><small>Se utiliza el original cuando está disponible.</small></div>
        </div>
        <div class="generate-row"><label class="check-label"><input type="checkbox" id="usar-ia" name="usar_ia" checked> Añadir síntesis breve con IA</label><button type="submit" class="btn" id="generate">Generar reporte</button></div>
        <small class="cloud-note">La síntesis envía a GroqCloud una muestra de texto y, si el Excel las contiene, sus imágenes compatibles. Los cálculos y las gráficas se realizan en este servidor.</small>
      </form>
    </section>
    <div id="status" class="report-status" role="status" aria-live="polite" hidden></div>
    <div id="empty-state" class="empty-report"><div class="empty-icon">▥</div><h3>El reporte aparecerá aquí</h3><p>Los registros permiten comparar cantidades. Las fichas conservan parámetros, valores y unidades.</p></div>
    <section id="result" hidden aria-labelledby="result-title">
      <div class="result-heading"><div><div class="eyebrow">REPORTE GENERADO</div><h2 id="result-title"></h2><p id="result-meta"></p></div><div class="export-actions"><a id="pdf-link" class="btn" href="#">Descargar PDF</a><a id="csv-link" class="btn secondary" href="#">Tabla completa CSV</a></div></div>
      <div id="warnings" class="report-warnings" hidden></div>
      <div id="document-facts" class="document-facts" aria-label="Datos identificados en el documento" hidden></div>
      <section class="card summary-card"><h3 id="summary-title">Síntesis</h3><p id="summary"></p></section>
      <section class="card analysis-card" aria-labelledby="analysis-title">
        <div class="card-heading"><h3 id="analysis-title">2. Explora los datos</h3><span id="table-source" class="muted"></span></div>
        <p id="auto-selection-note" class="auto-selection-note" hidden></p>
        <div id="metrics" class="metrics"></div>
        <h3 id="chart-title" class="chart-title"></h3><div id="chart" class="chart" aria-live="polite"></div><p id="chart-note" class="chart-note"></p>
        <details id="chart-data"><summary>Ver valores utilizados en la gráfica</summary><div class="table-wrap"><table id="chart-table"></table></div></details>
        <details id="chart-options" class="chart-options"><summary>Cambiar tabla o configuración de la gráfica</summary>
        <div class="settings-grid">
          <div class="field"><label for="table-select">Tabla u hoja</label><select id="table-select"></select></div>
          <div class="field"><label for="category-select">Categorías</label><select id="category-select"></select></div>
          <div class="field"><label for="measure-select">Valor a comparar</label><select id="measure-select"></select></div>
          <div class="field"><label for="aggregation-select">Cálculo</label><select id="aggregation-select"><option value="rows">Valores por fila</option><option value="sum">Suma por categoría</option><option value="average">Promedio por categoría</option><option value="count">Conteo por categoría</option></select></div>
          <div class="field"><label for="unit-select">Unidad</label><select id="unit-select"></select></div>
          <div class="field"><label for="kind-select">Gráfica</label><select id="kind-select"><option value="bar">Barras</option><option value="line">Líneas (orden del archivo)</option></select></div>
        </div>
        <div class="apply-row"><small id="pending-note">Los campos vacíos se mantienen sin dato. Puedes ajustar la tabla, las unidades y el tipo de gráfica.</small><button type="button" class="btn secondary" id="apply-chart">Aplicar selección</button></div>
        </details>
      </section>
      <section class="card data-card"><div class="card-heading"><h3>Tabla del documento</h3><span id="row-count" class="muted"></span></div><div class="table-wrap"><table id="data-table"></table></div><div class="pagination"><button type="button" class="btn secondary" id="prev-page">Anterior</button><span id="page-label"></span><button type="button" class="btn secondary" id="next-page">Siguiente</button></div><small>El PDF incluye hasta 150 filas por tabla. El CSV incluye todas las filas de la tabla seleccionada.</small></section>
      <section class="card email-card"><h3>3. Compartir por correo (opcional)</h3><p>Envía el PDF con las tablas y la gráfica que acabas de revisar.</p><div class="email-row"><div><label for="recipients">Destinatarios</label><input type="text" id="recipients" placeholder="correo@empresa.com, otro@empresa.com" maxlength="1000"><small>Hasta 10 correos, separados por coma.</small></div><button type="button" class="btn secondary" id="send-report">Enviar PDF</button></div><div id="email-status" role="status" aria-live="polite" hidden></div></section>
      <p class="expiry-note">Las descargas de este reporte están disponibles para tu cuenta durante 24 horas.</p>
    </section>
  </div>
</main>
<script src="reportes.js?v=20261021d"></script>
</body></html>
