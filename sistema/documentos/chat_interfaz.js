const CHAT_API = '/sistema/documentos/chat.php';
const USUARIO = window.SISTEMA_SESION.cuenta;

let documentoActual  = '';
let documentoComparar = '';
let modoGlobal       = false;
let historial        = [];   // historial en memoria para GroqCloud
let esperando        = false;
let iaLista          = false;
let pendienteEliminar = null;
let convActualId     = null;  // ID de conversación activa en DB

// ── Tabs ──
function cambiarTab(tab) {
  document.querySelectorAll('.sidebar-tab').forEach(t => t.classList.remove('active'));
  document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
  document.getElementById('tab-' + tab).classList.add('active');
  document.getElementById('panel-' + tab).classList.add('active');
  if (tab === 'hist') cargarHistorial();
  if (tab === 'gest') cargarGestion();
}

// ============================================================
//  HISTORIAL DE CONVERSACIONES
// ============================================================
function cargarHistorial() {
  const lista = document.getElementById('hist-list');
  lista.innerHTML = '<div class="hist-empty">Cargando...</div>';
  chatFetch({
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ accion: 'listar_conversaciones', usuario: USUARIO })
  })
  .then(r => r.json())
  .then(data => {
    if (!data.ok || data.conversaciones.length === 0) {
      lista.innerHTML = '<div class="hist-empty">No hay conversaciones guardadas.<br>Inicia una conversación para empezar.</div>';
      return;
    }
    lista.innerHTML = '';
    data.conversaciones.forEach(conv => {
      const item = document.createElement('div');
      item.className = 'hist-item' + (conv.id == convActualId ? ' active' : '');
      item.dataset.id = conv.id;
      item.dataset.anterior = String(Number(conv.anterior || 0));

      const fecha = new Date(conv.actualizado).toLocaleDateString('es-MX', { day:'2-digit', month:'short', hour:'2-digit', minute:'2-digit' });

      item.innerHTML = `
        <span class="hist-icon">💬</span>
        <div class="hist-info">
          <div class="hist-title">${escHtml(conv.titulo)}</div>
          <div class="hist-date">${fecha}</div>
        </div>
        <button class="hist-del" title="Eliminar conversación">🗑️</button>
      `;

      item.querySelector('.hist-del').addEventListener('click', function(e) {
        e.stopPropagation();
        confirmarEliminarConv(conv.id, conv.titulo);
      });

      item.addEventListener('click', function() {
        cargarConversacion(conv.id);
      });

      lista.appendChild(item);
    });
  })
  .catch(() => {
    lista.innerHTML = '<div class="hist-empty">Error al cargar el historial.</div>';
  });
}

function nuevaConversacion() {
  if (esperando || mensajesGuardando>0) { mostrarToast('warn', 'Espera a que termine y se guarde la consulta actual.'); return; }
  limpiarFotografiaChat(true);
  // Una conversación puede empezar sin documentos ni fotografías.
  restablecerBusquedaPublicaChat();
  convActualId    = null;
  documentoActual = '';
  documentoComparar = '';
  document.getElementById('opciones-consulta').open=false;
  modoGlobal      = false;
  historial       = [];
  document.querySelectorAll('.doc-item').forEach(d => d.classList.remove('active'));
  document.querySelectorAll('.hist-item').forEach(d => d.classList.remove('active'));
  document.getElementById('btn-global').classList.remove('active');
  document.getElementById('doc-header').classList.remove('show');
  document.getElementById('messages').innerHTML = '';
  const ec = document.createElement('div');
  ec.id = 'empty-chat'; ec.className = 'empty-chat';
  ec.innerHTML = '<span aria-hidden="true"><svg class="ui-icon" width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="/sistema/assets/icons.svg#spark"></use></svg></span><h2>Nueva conversación</h2><p>Escribe una pregunta, busca información pública o añade documentos y fotografías cuando los necesites.</p>';
  document.getElementById('messages').appendChild(ec);
  document.getElementById('input-msg').value = '';
  document.getElementById('input-msg').placeholder = 'Escribe tu pregunta o adjunta fotografías...';
  actualizarEntradaChat();
  cambiarTab('docs');
}

function cargarConversacion(id) {
  if (esperando || mensajesGuardando>0) { mostrarToast('warn', 'Espera a que termine y se guarde la consulta actual.'); return; }
  limpiarFotografiaChat(true);
  restablecerBusquedaPublicaChat();
  chatFetch({
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ accion: 'cargar_mensajes', id: id })
  })
  .then(r => r.json())
  .then(data => {
    if (!data.ok) return;
    convActualId    = id;
    historial       = [];
    modoGlobal      = false;

    const conv = data.conversacion;
    documentoActual = conv.documento || '';
    documentoComparar = conv.documento_comparar || '';

    // Reconstruir header
    document.getElementById('doc-header').classList.add('show');
    document.getElementById('badge-global').style.display = 'none';
    document.getElementById('badge-hist').style.display   = '';
    document.getElementById('btn-resumen').style.display  = documentoActual ? '' : 'none';

    if (documentoActual) {
      const esExcel = documentoActual.includes('.xlsx') || documentoActual.includes('.xls');
      const esWord  = documentoActual.includes('.docx') || documentoActual.includes('.doc');
      document.getElementById('doc-header-icon').textContent = esExcel ? '📊' : (esWord ? '📝' : '📄');
      document.getElementById('doc-header-name').textContent = documentoActual.replace('.txt','');
      document.getElementById('badge-rag').style.display = '';
    } else {
      document.getElementById('doc-header-icon').textContent = '💬';
      document.getElementById('doc-header-name').textContent = conv.titulo;
      document.getElementById('badge-rag').style.display = 'none';
    }

    // Renderizar mensajes guardados
    document.getElementById('messages').innerHTML = '';
    data.mensajes.forEach(msg => {
      agregarReferenciasChat(agregarMensaje(msg.rol === 'user' ? 'user' : 'ai', msg.contenido),msg.referencias);
      historial.push({ role: msg.rol, content: msg.contenido });
    });

    actualizarEntradaChat();
    document.getElementById('opciones-consulta').open=false;
    if (data.mensajes.some(msg => /^\[Fotograf[ií]as? adjuntas?:/u.test(msg.contenido))) agregarMensaje('ai', 'Las fotografías no se guardan en el historial. Vuelve a adjuntar la foto para continuar con su análisis.');

    // Marcar activo en historial
    document.querySelectorAll('.hist-item').forEach(el => {
      el.classList.toggle('active', el.dataset.id == id);
    });
  });
}

// Crea la conversación en DB si aún no existe, luego guarda el mensaje
let mensajesGuardando=0;
let creandoConversacion=null;
let colaMensajes=Promise.resolve();
function guardarMensaje(rol,contenido,referencias=[]){
 mensajesGuardando++;
 colaMensajes=colaMensajes.then(async()=>{
  if(!convActualId){
   if(!creandoConversacion)creandoConversacion=chatFetch({method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({accion:'nueva_conversacion',titulo:documentoActual?documentoActual.replace(/\.txt$/i,''):'Consulta',documento:documentoActual,documento_comparar:documentoComparar})}).then(r=>r.json()).then(d=>{if(!d.ok)throw Error(d.error||'No se pudo crear la conversación.');convActualId=d.id;return d.id;}).finally(()=>{creandoConversacion=null;});
   await creandoConversacion;
  }
  const r=await chatFetch({method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({accion:'guardar_mensaje',conv_id:convActualId,rol,contenido,referencias:JSON.stringify(referencias)})});
  const data=await r.json();if(!data.ok)throw Error(data.error||'No se pudo guardar el mensaje.');cargarHistorial();
 }).catch(e=>mostrarToast('error',e.message)).finally(()=>{mensajesGuardando--;});return colaMensajes;
}

function actualizarTituloConv(titulo, intentos = 0) {
  if (!convActualId) {
    // Esperar a que se cree la conversación (puede estar en vuelo)
    if (intentos < 10) setTimeout(() => actualizarTituloConv(titulo, intentos + 1), 300);
    return;
  }
  chatFetch({
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ accion: 'actualizar_titulo', id: convActualId, titulo: titulo })
  }).then(() => cargarHistorial());
}

function confirmarEliminarConv(id, titulo) {
  pendienteEliminar = { tipo: 'conv', id: id };
  document.getElementById('modal-titulo').textContent = '🗑️ Eliminar conversación';
  document.getElementById('modal-msg').textContent = `¿Eliminar la conversación "${titulo}"? Se borrarán todos sus mensajes. Esta acción no se puede deshacer.`;
  document.getElementById('modal-overlay').classList.add('show');
  document.getElementById('btn-confirm-eliminar').onclick = ejecutarEliminar;
}

// ── Gestión de documentos ChromaDB ──
function cargarGestion() {
  const lista = document.getElementById('gestion-list');
  lista.innerHTML = '<div class="gestion-loading">Cargando...</div>';
  chatFetch({
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ accion: 'listar_indexados' })
  })
  .then(r => r.json())
  .then(data => {
    if (!data.ok || data.documentos.length === 0) {
      lista.innerHTML = '<div class="gestion-empty">No hay documentos indexados en ChromaDB.</div>';
      return;
    }
    lista.innerHTML = '';
    data.documentos.forEach(doc => {
      const item = document.createElement('div');
      item.className = 'gestion-item';
      const header = document.createElement('div');
      header.className = 'gestion-item-header';
      const nombre = document.createElement('span');
      nombre.className = 'gestion-nombre';
      nombre.title = doc.nombre;
      nombre.textContent = doc.nombre;
      const btnEl = document.createElement('button');
      btnEl.className = 'btn-eliminar';
      btnEl.textContent = '🗑️ Borrar';
      btnEl.addEventListener('click', function() { confirmarEliminarDoc(doc.nombre, doc.ids); });
      header.appendChild(nombre);
      header.appendChild(btnEl);
      const meta = document.createElement('div');
      meta.className = 'gestion-meta';
      meta.innerHTML = `<span class="gestion-area">📁 ${doc.area || 'Sin área'}</span><span class="gestion-chunks">🧩 ${doc.chunks} chunks</span>`;
      item.appendChild(header);
      item.appendChild(meta);
      lista.appendChild(item);
    });
  })
  .catch(() => { lista.innerHTML = '<div class="gestion-empty">Error al conectar con ChromaDB.</div>'; });
}

function confirmarEliminarDoc(nombre, ids) {
  pendienteEliminar = { tipo: 'doc', nombre: nombre, ids: ids };
  document.getElementById('modal-titulo').textContent = '🗑️ Archivar documento';
  document.getElementById('modal-msg').textContent =
    `¿Eliminar "${nombre}" de ChromaDB? Se borrarán ${ids.length} chunks indexados. Esta acción no se puede deshacer.`;
  document.getElementById('modal-overlay').classList.add('show');
  document.getElementById('btn-confirm-eliminar').onclick = ejecutarEliminar;
}

function cerrarModal() {
  document.getElementById('modal-overlay').classList.remove('show');
}

function ejecutarEliminar() {
  var datos = pendienteEliminar;
  pendienteEliminar = null;
  document.getElementById('modal-overlay').classList.remove('show');
  document.getElementById('btn-confirm-eliminar').onclick = null;
  if (!datos) return;

  if (datos.tipo === 'conv') {
    chatFetch({
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ accion: 'eliminar_conversacion', id: datos.id })
    })
    .then(r => r.json())
    .then(d => {
      if (d.ok) {
        mostrarToast('success', '✓ Conversación eliminada.');
        if (convActualId == datos.id) nuevaConversacion();
        cargarHistorial();
      }
    });
    return;
  }

  // Eliminar documento ChromaDB
  chatFetch({
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ accion: 'eliminar_doc', nombre: datos.nombre, ids: JSON.stringify(datos.ids) })
  })
  .then(r => r.json())
  .then(data => {
    if (!data.ok) { mostrarToast('error', '✗ Error: ' + (data.error || 'No se pudo eliminar.')); return; }
    if (data.borrado) {
      mostrarToast('success', '✓ "' + datos.nombre + '" eliminado correctamente.');
    } else if (!data.existe) {
      mostrarToast('success', '✓ "' + datos.nombre + '" eliminado de ChromaDB. (El archivo .txt no fue encontrado en disco)');
    } else {
      mostrarToast('warn', '⚠️ Eliminado de ChromaDB, pero no se pudo borrar el .txt — revisa permisos de XAMPP.');
      console.warn('[eliminar_doc] Diagnóstico:', data);
    }
    cargarGestion();
  })
  .catch(() => mostrarToast('error', '✗ Error de conexión.'));
}

function mostrarToast(tipo, msg) {
  const t = document.getElementById('toast');
  t.className = 'toast show ' + tipo;
  t.textContent = msg;
  setTimeout(() => t.classList.remove('show'), 5000);
}

function escHtml(str) {
  return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// ── Chat ──
function convertirTablaChat(state, line, index, lines) {
  if (state.skip > 0) { state.skip--; return state; }
  const cells = value => value.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map(cell => cell.trim());
  const header = cells(line);
  const next = lines[index + 1];
  if (header.length >= 2 && header.length <= 8 && next && cells(next).length === header.length && cells(next).every(cell => /^:?-{3,}:?$/.test(cell))) {
    let rows = [], cursor = index + 2;
    while (cursor < lines.length && rows.length < 25 && lines[cursor].includes('|') && cells(lines[cursor]).length === header.length) { rows.push(cells(lines[cursor])); cursor++; }
    const table = '<div class="chat-table-wrap"><table><thead><tr>' + header.map(cell => '<th>' + cell + '</th>').join('') + '</tr></thead><tbody>' + rows.map(row => '<tr>' + row.map(cell => '<td>' + cell + '</td>').join('') + '</tr>').join('') + '</tbody></table></div>';
    state.lines.push(table); state.skip = cursor - index - 1;
  } else state.lines.push(line);
  return state;
}

function mdToHtml(txt) {
  return txt
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/\[([^\[\]\r\n]{1,160})\]\((https:\/\/[^\s)"<>]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>')
    .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
    .replace(/^#{1,4} (.+)$/gm, '<strong>$1</strong>')
    .replace(/`([^`]+)`/g, '<code style="background:var(--surface2);padding:1px 4px;border-radius:3px;font-size:12px">$1</code>')
    .replace(/^[*-] (.+)$/gm, '• $1')
    .split('\n').reduce(convertirTablaChat, {lines:[],skip:0,source:null}).lines.join('\n').replace(/\n/g, '<br>');
}

// La conexión y sus reintentos se gestionan en chat_conexion.js.

precalentarIA();

function habilitarChat() {
  actualizarEntradaChat();
}

function deshabilitarChat() {
  document.getElementById('input-msg').disabled = true;
  document.getElementById('btn-send').disabled = true;
}

function seleccionarDoc(nombre, el) {
  if (esperando || mensajesGuardando>0) { mostrarToast('warn', 'Espera a que termine y se guarde la consulta actual.'); return; }
  limpiarFotografiaChat(true);
  restablecerBusquedaPublicaChat();
  document.querySelectorAll('.doc-item').forEach(d => d.classList.remove('active'));
  document.querySelectorAll('.hist-item').forEach(d => d.classList.remove('active'));
  document.getElementById('btn-global').classList.remove('active');
  el.classList.add('active');
  documentoActual = nombre;
  documentoComparar = '';
  document.getElementById('opciones-consulta').open=true;
  const titulo = nombre.replace(/\.txt$/i, '');
  modoGlobal = false;
  historial  = [];

  // La conversación se crea en DB sólo cuando el usuario envíe el primer mensaje
  convActualId = null;

  document.getElementById('doc-header').classList.add('show');
  document.getElementById('doc-header-name').textContent = titulo;
  const esExcel = nombre.includes('.xlsx') || nombre.includes('.xls');
  const esWord  = nombre.includes('.docx') || nombre.includes('.doc');
  const esImg   = /\.(jpg|jpeg|png|webp)\.txt$/i.test(nombre);
  document.getElementById('doc-header-icon').textContent = esExcel ? '📊' : (esWord ? '📝' : (esImg ? '🖼️' : '📄'));
  document.getElementById('badge-rag').style.display    = '';
  document.getElementById('badge-global').style.display = 'none';
  document.getElementById('badge-hist').style.display   = '';
  document.getElementById('btn-resumen').style.display  = '';
  document.getElementById('messages').innerHTML = '';
  document.getElementById('input-msg').placeholder = 'Haz una pregunta sobre el documento...';
  if (iaLista) habilitarChat();
  else { document.getElementById('btn-resumen').disabled = true; document.getElementById('btn-resumen').textContent = '⏳ Cargando IA...'; }
  agregarMensaje('ai', '**' + titulo + '** está listo para consultar.\n\nHaz una pregunta o elige **Generar resumen** para revisar su contenido principal.\n\nLa conversación se guardará en tu historial.');
}

function activarBusquedaGlobal() {
  if (esperando || mensajesGuardando>0) { mostrarToast('warn', 'Espera a que termine y se guarde la consulta actual.'); return; }
  limpiarFotografiaChat(true);
  restablecerBusquedaPublicaChat();
  document.querySelectorAll('.doc-item').forEach(d => d.classList.remove('active'));
  document.querySelectorAll('.hist-item').forEach(d => d.classList.remove('active'));
  document.getElementById('btn-global').classList.add('active');
  documentoActual = '';
  documentoComparar = '';
  modoGlobal = true;
  historial  = [];
  convActualId = null;

  document.getElementById('doc-header').classList.add('show');
  document.getElementById('doc-header-name').textContent = 'Búsqueda en todos los documentos';
  document.getElementById('doc-header-icon').textContent = '🌐';
  document.getElementById('badge-rag').style.display    = 'none';
  document.getElementById('badge-global').style.display = '';
  document.getElementById('badge-hist').style.display   = 'none';
  document.getElementById('btn-resumen').style.display  = 'none';
  document.getElementById('messages').innerHTML = '';
  document.getElementById('input-msg').placeholder = 'Pregunta sobre cualquier documento indexado...';
  if (iaLista) habilitarChat();
  agregarMensaje('ai', '🌐 **Modo búsqueda global activado**\n\nPuedes hacer preguntas que cruzarán información de **todos tus documentos indexados**.\n\nEjemplos:\n- ¿Cuál es la humedad máxima de todos los productos?\n- ¿Qué documentos mencionan tiempos de vida útil?\n- Resume los procesos de mejora continua documentados.');
}

function generarResumen() {
  if (!documentoActual || esperando || !iaLista || fotoActual || Date.now() < pausaGroqHasta) return;
  const btn = document.getElementById('btn-resumen');
  btn.disabled = true; btn.textContent = '⏳ Analizando...';
  esperando = true;
  actualizarEntradaChat();
  const preguntaResumen = document.getElementById('extension-respuesta').value === 'detallada' ? 'Genera un resumen detallado del documento.' : 'Genera un resumen estructurado del documento.';
  agregarMensaje('user', preguntaResumen);
  guardarMensaje('user', preguntaResumen);
  mostrarTyping();
  chatFetch({
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({ accion: 'resumen', documento: documentoActual, extension: document.getElementById('extension-respuesta').value })   // 05/11/2026: el resumen respeta la extensión
  })
  .then(leerRespuestaChat)
  .then(data => {
    quitarTyping();
    if (data.error) { if (data.retry_after > 0) pausarEnviosGroqChat(data.retry_after); agregarMensaje('ai', '❌ Error: ' + data.error); }
    else {
      if (typeof data.respuesta !== 'string' || !data.respuesta.trim()) throw new Error('No se recibió el resumen completo. Vuelve a intentarlo.');
      agregarReferenciasChat(agregarMensaje('ai', data.respuesta),data.referencias);
      guardarMensaje('assistant', data.respuesta,data.referencias);
      historial.push({ role: 'user', content: preguntaResumen });
      historial.push({ role: 'assistant', content: data.respuesta });
      // Actualizar título con primeras palabras del resumen
      const tituloAuto = data.respuesta.substring(0,50).replace(/[\n\r]/g,' ').trim() + '…';
      actualizarTituloConv(tituloAuto);
    }
  })
  .catch(err => { quitarTyping(); agregarMensaje('ai', '❌ Error de conexión: ' + err.message); })
  .finally(() => { esperando = false; btn.textContent = '✨ Generar resumen'; actualizarEntradaChat(); });
}

async function enviarMensaje() {
  if (esperando || fotosCargando || !iaLista || Date.now() < pausaGroqHasta) return;
  const input = document.getElementById('input-msg');
  const fotos = fotosActuales.slice();
  const urls = fotosURLs.slice();
  const tieneFotos = fotos.length > 0;
  const pregunta = input.value.trim() || (tieneFotos ? (fotos.length === 2 ? 'Analiza las dos fotografías y compara sus datos y detalles esenciales, identificando Foto 1 y Foto 2.' : 'Analiza la fotografía y resume los datos y detalles esenciales.') : '');
  if (!pregunta) return;
  const textoHistorial = tieneFotos ? '[Fotografías adjuntas: ' + fotos.map((foto, i) => 'Foto ' + (i + 1) + ': ' + foto.name).join('; ') + ']\n' + pregunta : pregunta;
  const contextoGlobal = modoGlobal;
  const busquedaPublica = document.getElementById('consulta-publica').value.trim();
  const extension = document.getElementById('extension-respuesta').value;
  input.value = ''; autoResize(input);
  esperando = true;
  document.getElementById('opciones-consulta').open = false;
  document.getElementById('foto-preview-detalle').open = false;
  actualizarEntradaChat();
  const bubble = agregarMensaje('user', pregunta);
  fotos.forEach((foto, i) => agregarFotografiaMensaje(bubble, foto.name, urls[i], i + 1));
  guardarMensaje('user', textoHistorial);
  mostrarTyping();
  let body, headers;
  if (tieneFotos) {
    body = new FormData();
    body.append('accion', 'analizar_foto');
    fotos.forEach(foto => body.append('fotos[]', foto, foto.name));
    body.append('pregunta', pregunta);
    body.append('documento', documentoActual);
    body.append('historial', JSON.stringify(historial));
  } else {
    headers = { 'Content-Type': 'application/x-www-form-urlencoded' };
    body = contextoGlobal
      ? new URLSearchParams({ accion:'buscar_global', pregunta })
      : new URLSearchParams({ accion:'chat', documento:documentoActual, pregunta, historial:JSON.stringify(historial), usar_rag:'true' });
    body.append('documento_comparar', documentoComparar);
  }
  body.append('usar_web', String(document.getElementById('usar-web').checked));
  body.append('tema_web', document.getElementById('tema-web').value);
  body.append('consulta_publica', document.getElementById('usar-web').checked ? busquedaPublica : '');
  body.append('extension', extension);
  document.getElementById('consulta-publica').value = '';
  if (!documentoActual && !tieneFotos && !contextoGlobal) {
    document.getElementById('doc-header').classList.add('show');
    document.getElementById('doc-header-icon').textContent = '💬';
    document.getElementById('doc-header-name').textContent = 'Conversación';
    document.getElementById('badge-rag').style.display = 'none';
    document.getElementById('badge-hist').style.display = '';
  }
  try {
    const response = await chatFetch({ method:'POST', body, ...(headers ? { headers } : {}) });
    const data = await leerRespuestaChat(response);
    quitarTyping();
    if (data.error) { if (data.retry_after > 0) pausarEnviosGroqChat(data.retry_after); agregarMensaje('ai', '❌ Error: ' + data.error); return; }
    if (!response.ok || typeof data.respuesta !== 'string') throw new Error('El servidor no pudo completar la consulta.');
    if (tieneFotos && Number(data.fotos_analizadas) !== fotos.length) throw new Error('No se confirmó el análisis de todas las fotos. Vuelve a intentarlo.');
    const respuesta = agregarMensaje('ai', data.respuesta, data.rag_usado, data.web_usada);
    agregarReferenciasChat(respuesta, data.referencias);
    agregarEstadoWebChat(respuesta, data);
    guardarMensaje('assistant', data.respuesta, data.referencias);
    if (!contextoGlobal) {
      historial.push({ role:'user', content:textoHistorial });
      historial.push({ role:'assistant', content:data.respuesta });
      if (historial.length === 2) actualizarTituloConv((tieneFotos ? 'Fotos (' + fotos.length + '): ' : '') + pregunta.substring(0,50));
    }
  } catch (error) {
    quitarTyping();
    agregarMensaje('ai', '❌ Error de conexión: ' + error.message);
  } finally {
    esperando = false;
    actualizarEntradaChat();
    if (!input.disabled) input.focus();
  }
}

function agregarMensaje(rol, texto, ragUsado = false, webUsada = false) {
  const empty = document.getElementById('empty-chat');
  if (empty) empty.remove();
  const msgs  = document.getElementById('messages');
  const wrap  = document.createElement('div');
  wrap.className = 'bubble-wrap ' + rol;
  const label = document.createElement('div');
  label.className = 'bubble-label';
  label.innerHTML = rol === 'user' ? 'TÚ' : ('IA' + (ragUsado ? ' <span class="rag-tag">RAG</span>' : '') + (webUsada ? ' <span class="web-tag">Web</span>' : ''));
  const bubble = document.createElement('div');
  bubble.className = 'bubble ' + rol + (ragUsado ? ' rag' : '');
  bubble.innerHTML = mdToHtml(texto);
  wrap.appendChild(label); wrap.appendChild(bubble); msgs.appendChild(wrap);
  msgs.scrollTop = msgs.scrollHeight;
  return bubble;
}

function mostrarTyping() {
  const msgs = document.getElementById('messages');
  const div  = document.createElement('div');
  div.id = 'typing-indicator'; div.className = 'bubble-wrap ai';
  div.innerHTML = '<div class="bubble-label">IA</div><div class="typing"><span></span><span></span><span></span></div>';
  msgs.appendChild(div); msgs.scrollTop = msgs.scrollHeight;
}

function quitarTyping() { const t = document.getElementById('typing-indicator'); if (t) t.remove(); }
function handleKey(e)   { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); enviarMensaje(); } }
function autoResize(el) { el.style.height = 'auto'; el.style.height = Math.min(el.scrollHeight, 120) + 'px'; }

