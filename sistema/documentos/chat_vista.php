<?php
if (!isset($documentos)) { http_response_code(404); exit; }
?>
<script>window.SISTEMA_SESION=<?=json_encode(['cuenta'=>$SG_USER['id'],'rol'=>$SG_USER['role'],'csrf'=>$SG_CSRF],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script>
<style>.document-references{border-top:1px solid var(--border);margin-top:16px;padding-top:12px;font-size:11px;display:flex;flex-direction:column;gap:7px}.document-references a{line-height:1.6}.hist-item[data-anterior="1"] .hist-title:before{content:'Anterior · ';color:var(--muted)}</style>
<div class="main-layout">
  <!-- Sidebar -->
  <aside class="chat-library" aria-label="Biblioteca e historial">
    <div class="chat-new-wrap"><button type="button" class="btn-nueva-conv" onclick="nuevaConversacion()">✏️ Nueva conversación</button></div>
    <div class="sidebar-tabs">
      <button class="sidebar-tab active" onclick="cambiarTab('docs')"  id="tab-docs">📁 Documentos</button>
      <button class="sidebar-tab"        onclick="cambiarTab('hist')"  id="tab-hist">💬 Historial</button>
      <?php if($SG_USER['role']==='admin'):?><button class="sidebar-tab" onclick="cambiarTab('gest')" id="tab-gest">Gestión</button><?php endif;?>
    </div>

    <!-- Panel Documentos -->
    <div class="tab-panel active" id="panel-docs">
      <div class="sidebar-title">Biblioteca de documentos</div><div class="doc-search-wrap"><input id="doc-search" type="search" placeholder="Buscar un documento..." aria-label="Buscar documento"></div>
      <div class="doc-list">
        <?php if (empty($documentos)): ?>
          <div style="padding:24px 16px;text-align:center;font-size:12px;color:var(--text-muted)">No hay documentos aún.</div>
        <?php else: ?>
          <?php foreach ($documentos as $doc): ?>
            <?php
              $esExcel = strpos($doc, '.xlsx') !== false || strpos($doc, '.xls') !== false;
              $esWord  = strpos($doc, '.docx') !== false || strpos($doc, '.doc') !== false;
              $esImg   = preg_match('/\.(jpg|jpeg|png|webp)\.txt$/i', $doc);
              $icono   = $esExcel ? '📊' : ($esWord ? '📝' : ($esImg ? '🖼️' : '📄'));
            ?>
            <div class="doc-item" data-documento="<?= htmlspecialchars($doc, ENT_QUOTES) ?>" onclick="seleccionarDoc(this.dataset.documento, this)">
              <span class="doc-icon"><?= $icono ?></span>
              <span class="doc-name"><?= htmlspecialchars(str_replace('.txt', '', $doc)) ?></span>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
      <div class="sidebar-global">
        <button class="btn-global" id="btn-global" onclick="activarBusquedaGlobal()">
          🔍 Buscar en todos los documentos
        </button>
      </div>
    </div>

    <!-- Panel Historial -->
    <div class="tab-panel" id="panel-hist">
      <div class="hist-toolbar">
        <button class="btn-nueva-conv" onclick="nuevaConversacion()">✏️ Nueva conversación</button>
      </div>
      <div class="hist-list" id="hist-list">
        <div class="hist-empty">Cargando historial...</div>
      </div>
    </div>

    <!-- Panel Gestión -->
    <div class="tab-panel" id="panel-gest">
      <div class="sidebar-title">⚙️ Documentos indexados</div>
      <div class="gestion-list" id="gestion-list">
        <div class="gestion-loading">Cargando...</div>
      </div>
      <button class="btn-refresh" onclick="cargarGestion()">↻ Actualizar lista</button>
    </div>
  </aside>

  <!-- Área de chat -->
  <div class="chat-area">
    <div class="doc-header" id="doc-header">
      <span style="font-size:20px" id="doc-header-icon">📄</span>
      <div>
        <div class="doc-header-name" id="doc-header-name"></div>
        <div class="doc-header-badges">
          <span class="badge badge-vision" id="badge-vision">Lectura visual</span>
          <span class="badge badge-rag"    id="badge-rag">Consulta documental</span>
          <span class="badge badge-global" id="badge-global" style="display:none">🌐 Búsqueda global</span>
          <span class="badge badge-hist"   id="badge-hist"   style="display:none">Historial activo</span>
        </div>
      </div>
      <button class="btn-resumen" id="btn-resumen" onclick="generarResumen()" disabled>⏳ Cargando IA...</button>
    </div>
    <div class="messages" id="messages">
      <div class="empty-chat" id="empty-chat">
        <span aria-hidden="true"><svg class="ui-icon" width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="/sistema/assets/icons.svg#spark"></use></svg></span>
        <h2>¿En qué puedo ayudarte?</h2>
        <p>Pregunta, redacta, compara o busca información para tu trabajo. Puedes añadir documentos y hasta dos fotografías como contexto.</p>
      </div>
    </div>
    <div class="input-area">
      <div id="estado-conexion" class="chat-quota-notice" role="status" hidden><span id="conexion-mensaje"></span><button id="btn-reintentar-conexion" type="button" class="btn-cancel" onclick="precalentarIA()">Reintentar conexión</button></div>
      <div id="estado-cuota" class="chat-quota-notice" role="status" hidden>Podrás volver a enviar en <span id="cuota-contador" aria-live="off"></span>. Puedes preparar tu mensaje mientras esperas.</div>
      <div class="foto-preview" id="foto-preview" hidden>
        <div class="foto-preview-toolbar">
          <details id="foto-preview-detalle" open>
            <summary id="foto-preview-resumen">Fotografías adjuntas</summary>
            <div id="foto-preview-lista" class="foto-preview-lista"></div>
            <div class="foto-aviso" id="foto-preview-aviso">Las fotos se envían con cada pregunta y no se guardan en el historial.</div>
          </details>
          <button type="button" class="foto-quitar" id="quitar-foto" onclick="quitarFotografiaChat()">Quitar todas</button>
        </div>
      </div>
      <input type="file" id="foto-input" accept="image/jpeg,image/png,image/webp" multiple hidden>
      <details class="chat-options" id="opciones-consulta">
      <summary>Fuentes y opciones <span id="estado-fuentes">Internet activado</span></summary>
      <div class="chat-tools">
        <label class="context-control" id="comparar-control" hidden>Comparar con otro documento
          <select id="documento-comparar" aria-label="Comparar con otro documento"><option value="">Solo el documento seleccionado</option>
            <?php foreach ($documentos as $doc): ?><option value="<?= htmlspecialchars($doc,ENT_QUOTES) ?>"><?= htmlspecialchars(substr($doc,0,-4),ENT_QUOTES) ?></option><?php endforeach; ?>
          </select>
        </label>
        <div class="context-control">
          <label class="web-check"><input type="checkbox" id="usar-web" checked> Complementar con internet</label>
          <select id="tema-web" aria-label="Tema general para internet"><option value="auto">Tema general automático</option><option value="productos">Productos, ingredientes y materias primas</option><option value="historia">Origen e historia de los ingredientes</option><option value="inocuidad">Inocuidad alimentaria</option><option value="empaque">Envases y conservación</option><option value="normas">Sistemas de gestión y buenas prácticas</option><option value="seguridad">Seguridad industrial</option><option value="diagramas">Diagramas y relación entre procesos</option><option value="almacenamiento">Almacenamiento y trazabilidad</option><option value="molienda">Molienda y granulometría</option><option value="calidad">Control de calidad</option><option value="mantenimiento">Mantenimiento</option><option value="procesos">Gestión de procesos</option></select>
          <label class="public-query-label" for="consulta-publica">Términos públicos (opcional, para esta pregunta)</label>
          <input id="consulta-publica" maxlength="160" type="text" placeholder="Ej. proveedores de tarimas industriales Guadalajara" autocomplete="off">
          <span class="web-privacy">Solo producto, concepto y ciudad; sin datos internos, nombres de personas, cifras ni códigos.</span>
          <span class="web-privacy">Busca conceptos y opciones de trabajo, incluidos proveedores. El buscador recibe términos públicos; no recibe archivos, fotografías ni el texto de tu conversación. Las búsquedas consumen cuota adicional de Groq.</span>
        </div>
        <label class="context-control">Extensión de respuesta<select id="extension-respuesta" aria-label="Extensión de respuesta"><option value="auto">Automática</option><option value="breve">Breve</option><option value="detallada">Más detalle</option></select></label>
      </div>
      </details>
      <div class="input-row">
        <button type="button" class="btn-adjuntar" id="btn-adjuntar-foto" onclick="document.getElementById('foto-input').click()" title="Adjuntar hasta 2 fotografías" aria-label="Adjuntar fotografías"><span aria-hidden="true">📷</span><span class="btn-adjuntar-label">Fotos</span></button>
        <textarea id="input-msg" placeholder="Escribe tu pregunta o adjunta fotografías..." rows="1" disabled onkeydown="handleKey(event)" oninput="autoResize(this)"></textarea>
        <button class="btn-send" id="btn-send" onclick="enviarMensaje()" disabled title="Enviar" aria-label="Enviar mensaje">➤</button>
      </div>
      <div class="input-hint">Hasta 2 fotos · JPG, PNG o WebP · 3 MB por foto · Enter para enviar · Se procesan en GroqCloud</div>
    </div>
  </div>
</div>

<!-- Modal de confirmación -->
<div class="modal-overlay" id="modal-overlay">
  <div class="modal">
    <h3 id="modal-titulo">🗑️ Eliminar</h3>
    <p id="modal-msg">¿Estás seguro?</p>
    <div class="modal-btns">
      <button class="btn-cancel" onclick="cerrarModal()">Cancelar</button>
      <button class="btn-confirm" id="btn-confirm-eliminar">Eliminar</button>
    </div>
  </div>
</div>

<!-- Toast -->
<div class="toast" id="toast"></div>


<script src="/sistema/documentos/chat_fuentes.js?v=20261027r1"></script>
<script src="/sistema/documentos/chat_conexion.js?v=20261027c1"></script>
<script src="/sistema/documentos/chat_fotos.js?v=20261026g2"></script>
<script src="/sistema/documentos/chat_interfaz.js?v=20261105r6"></script>
<script src="/sistema/documentos/chat_analisis.js?v=20261026g2"></script>
