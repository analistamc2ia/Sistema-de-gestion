<?php
require_once dirname(__DIR__).'/auth.php';verificarRol(['admin','gerente']);
require_once dirname(__DIR__).'/includes/ui.php';
$nombre=$_SESSION['nombre'];$rol=$_SESSION['rol'];$active_module='compras';
$today=new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City'));
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="<?=htmlspecialchars(sg_csrf(),ENT_QUOTES)?>">
<title>Compras y precios — Sistema de Gestión</title>
<link rel="stylesheet" href="../theme.css?v=20261029t1"><link rel="stylesheet" href="../design-system.css?v=20261022m1"><link rel="stylesheet" href="compras.css?v=20261029g2">
<script src="../theme.js?v=20261029t1" defer></script><script src="../assets/shell.js?v=20261020r3" defer></script><script src="compras.js?v=20261208g1" defer></script></head>
<body><?php require __DIR__.'/sidebar.php';?>
<main class="main"><header class="topbar"><h1><?=ui_icon('chart')?> Compras y precios</h1><div class="topbar-right"><span class="header-date">Cotizaciones de materias primas</span><button type="button" class="theme-btn" onclick="toggleTheme()" id="theme-icon" aria-label="Cambiar tema"><?=ui_icon('moon',17)?></button></div></header>
<div class="content cp-content">
 <section class="cp-intro"><div><p class="cp-eyebrow">INTELIGENCIA DE COMPRAS</p><h2>El precio de hoy, con perspectiva.</h2><p>Sigue cada producto, compara su histórico y revisa las oportunidades de compra.</p></div><div class="cp-actions"><button class="btn secondary" id="preview-open">Probar un mensaje</button><?php if(tieneAcceso(['admin'])):?><a class="btn" href="whatsapp.php">Configurar captura <?=ui_icon('arrow',16)?></a><?php endif;?></div></section>
 <div class="cp-capture"><span class="cp-status" id="capture-state">Comprobando captura…</span><span id="capture-group"></span><span id="capture-last"></span><button type="button" id="refresh" class="cp-link">Actualizar</button></div>
 <p id="cp-error" role="alert" class="cp-alert" hidden></p>
 <section class="cp-metrics" aria-label="Resumen del histórico">
  <article><span>Productos registrados</span><strong id="metric-products">—</strong><small>Con cotizaciones válidas</small></article>
  <article><span>Cotizaciones válidas</span><strong id="metric-quotes">—</strong><small>Precios publicados · MXN/kg</small></article>
  <article><span>Sin localidad</span><strong id="metric-location">—</strong><button class="cp-link" id="location-link">Asignar localidad →</button></article>
 </section>
 <section class="cp-panel">
  <div class="cp-panel-heading"><div><h3>Histórico por producto</h3><p>Cada gráfica corresponde a un grupo, producto, localidad y condiciones. Los totales reúnen los grupos seleccionados.</p></div><span class="cp-pill">MXN por kilogramo</span></div>
  <form id="filters" class="cp-filters">
   <label class="cp-group-field">Grupo de origen<select id="group" name="group"><option value="">Cargando grupos</option></select></label>
   <label class="cp-product-field">Producto y condiciones<select id="product" name="series"><option value="">Esperando cotizaciones</option></select></label>
   <label>Desde<input type="date" id="from" value="<?=$today->modify('-29 days')->format('Y-m-d')?>" required></label>
   <label>Hasta<input type="date" id="to" value="<?=$today->format('Y-m-d')?>" required></label>
   <label>Agrupar por<select id="unit"><option value="day">Día</option><option value="week">Semana</option><option value="month">Mes</option><option value="year">Año</option></select></label>
   <button type="submit" class="btn">Aplicar</button>
  </form>
  <div class="cp-range"><span>Ver:</span><button data-days="7">7 días</button><button data-days="30" class="selected">30 días</button><button data-days="90">3 meses</button><button data-days="365">1 año</button><button data-days="all">Todo el histórico</button><span id="chart-count"></span></div>
  <p id="chart-source" class="cp-chart-source"></p>
  <div id="chart" class="cp-chart" aria-live="polite"></div>
  <div class="cp-chart-footer"><span><i></i> Mediana por período</span><span>La línea une las medianas registradas; es una guía visual, no representa precios en los períodos sin datos.</span></div>
  <details class="cp-method"><summary>Ver valores de la gráfica</summary><div class="cp-table-scroll"><table><thead><tr><th>Inicio del período</th><th>Mediana</th><th>Mínimo</th><th>Máximo</th><th>Cotizaciones</th></tr></thead><tbody id="chart-values"></tbody></table></div></details>
 </section>
 <section class="cp-panel cp-insight" aria-live="polite">
  <div><p class="cp-eyebrow">LECTURA DEL ÚLTIMO PRECIO</p><h3 id="signal">Esperando la primera cotización</h3><p id="latest-detail">El análisis aparecerá cuando haya precios registrados.</p></div>
  <div class="cp-comparisons"><article><span>Semana anterior</span><strong id="week-change">—</strong><p id="week-detail"></p></article><article><span>Mes anterior</span><strong id="month-change">—</strong><p id="month-detail"></p></article></div>
  <p class="cp-insight-note">Las referencias corresponden a períodos completos anteriores a la fecha de la última cotización. Se usa la mediana de las medianas diarias, con al menos <span id="minimum">3</span> cotizaciones en dos días distintos. Confirma calidad, disponibilidad y flete antes de comprar.</p>
 </section>
 <section class="cp-panel">
  <div class="cp-panel-heading"><div><h3 id="table-heading">Cotizaciones del período</h3><p>Producto y precio se guardan automáticamente. Selecciona la localidad directamente en cada fila.</p></div><div><label class="cp-switch"><input type="checkbox" id="only-unassigned"> Sin localidad</label><label class="cp-switch"><input type="checkbox" id="only-pending"> Solo por revisar <span id="pending-count"></span></label></div></div>
  <div class="cp-table-scroll"><table><thead><tr><th>Fecha · Ciudad de México</th><th>Producto</th><th>Grupo de origen</th><th>Precio por kg</th><th>Localidad</th><th>Estado</th><th>Detalle</th></tr></thead><tbody id="quotes"></tbody></table></div>
  <div class="cp-pagination"><span id="page-info"></span><button class="btn secondary" id="previous">Anterior</button><button class="btn secondary" id="next">Siguiente</button></div>
 </section>
 <p class="cp-footnote">Los importes se interpretan en pesos mexicanos y, si no se indica unidad, por kilogramo. La localidad se asigna manualmente; mientras tanto aparece como «Por asignar». Se conservan las cotizaciones desde la habilitación de cada grupo. Las ediciones o eliminaciones posteriores en WhatsApp deben corregirse aquí.</p>
</div></main>
<dialog id="detail-dialog" class="cp-dialog"><form id="review-form">
 <div class="cp-dialog-heading"><h2>Revisar cotización</h2><button type="button" class="cp-close" data-close="detail-dialog" aria-label="Cerrar">×</button></div>
 <p id="detail-meta"></p><blockquote id="original-message"></blockquote><p id="review-reason" class="cp-alert"></p><p id="detail-assumptions"></p>
 <input type="hidden" id="review-id"><label>Producto y variedad<input id="review-product" maxlength="120" required></label>
 <div class="cp-form-grid"><label>Precio en MXN por kg<input id="review-price" type="text" inputmode="decimal" required placeholder="20.00"></label><label>Localidad<select id="review-market"><option value="Sin especificar">Por asignar</option><option>Guadalajara</option><option>CDMX</option><option>Monterrey</option></select></label></div>
 <label>Calidad, entrega u otras condiciones<input id="review-conditions" maxlength="300" placeholder="Solo condiciones confirmadas"></label>
 <p>La corrección queda registrada y conserva el mensaje original.</p><p id="review-error" class="cp-alert" role="alert" hidden></p>
 <div class="cp-dialog-actions"><button type="button" class="btn secondary" id="discard">Descartar cotización</button><button type="submit" class="btn">Guardar revisión</button></div>
</form></dialog>
<dialog id="preview-dialog" class="cp-dialog"><div class="cp-dialog-heading"><h2>Probar un mensaje</h2><button type="button" class="cp-close" data-close="preview-dialog" aria-label="Cerrar">×</button></div>
 <p>Basta con producto e importe: se interpreta en MXN por kilogramo. También puedes poner el precio en el siguiente renglón del mismo mensaje. Esta prueba no guarda cotizaciones ni envía mensajes.</p>
 <form id="preview-form"><label>Mensaje<textarea id="preview-text" rows="5" maxlength="16000" required placeholder="Oregano 50&#10;Chile ancho 90&#10;Ajo 400"></textarea></label><button type="submit" class="btn">Interpretar mensaje</button></form>
 <div id="preview-result" aria-live="polite"></div>
</dialog></body></html>
