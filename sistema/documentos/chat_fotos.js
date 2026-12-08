const MAX_FOTOS_CHAT = 2;
const MAX_BYTES_FOTO_CHAT = 3 * 1024 * 1024;
let fotosActuales = [];
let fotosURLs = [];
// Compatibility with document/history controls that only need a yes/no state.
let fotoActual = null;
let fotoURL = '';
let fotosCargando = false;
let versionFoto = 0;
let pausaGroqHasta = 0;
let relojCuotaGroq = null;
try { if (typeof sessionStorage !== 'undefined') pausaGroqHasta = Number(sessionStorage.getItem('sg-groq-pausa') || 0); } catch (_) {}

function actualizarPausaGroqChat() {
  const seconds = Math.max(0, Math.ceil((pausaGroqHasta - Date.now()) / 1000));
  document.getElementById('estado-cuota').hidden = seconds === 0;
  document.getElementById('cuota-contador').textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
  if (!seconds && relojCuotaGroq !== null) { clearInterval(relojCuotaGroq); relojCuotaGroq = null; }
  actualizarEntradaChat();
}
function pausarEnviosGroqChat(seconds) {
  const value = Number(seconds);
  if (!Number.isFinite(value) || value <= 0) return;
  pausaGroqHasta = Math.max(pausaGroqHasta, Date.now() + Math.min(86400, Math.ceil(value)) * 1000);
  try { if (typeof sessionStorage !== 'undefined') sessionStorage.setItem('sg-groq-pausa', String(pausaGroqHasta)); } catch (_) {}
  actualizarPausaGroqChat();
  if (relojCuotaGroq === null) relojCuotaGroq = setInterval(actualizarPausaGroqChat, 1000);
}
if (pausaGroqHasta > Date.now()) {
  window.addEventListener('DOMContentLoaded', () => {
    relojCuotaGroq = setInterval(actualizarPausaGroqChat, 1000);
    actualizarPausaGroqChat();
  }, { once: true });
}
const urlsFotosChat = new Set();

function sincronizarFotosChat() {
  fotoActual = fotosActuales[0] || null;
  fotoURL = fotosURLs[0] || '';
}

function actualizarEntradaChat() {
  const habilitado = iaLista && !esperando && !fotosCargando;
  document.getElementById('input-msg').disabled = !habilitado;
  document.getElementById('btn-send').disabled = !habilitado || Date.now() < pausaGroqHasta;
  document.getElementById('btn-adjuntar-foto').disabled = esperando || fotosCargando;
  document.getElementById('foto-input').disabled = esperando || fotosCargando;
  document.getElementById('quitar-foto').disabled = esperando || fotosCargando;
  document.querySelectorAll('[data-quitar-foto]').forEach(button => { button.disabled = esperando || fotosCargando; });
  const resumen = document.getElementById('btn-resumen');
  resumen.disabled = Date.now() < pausaGroqHasta || !iaLista || esperando || fotosCargando || !documentoActual || !!fotoActual || !!documentoComparar;
  resumen.style.display = modoGlobal || fotoActual || !documentoActual || documentoComparar ? 'none' : '';
  if (!esperando) resumen.textContent = '✨ Generar resumen';
  if (typeof actualizarHerramientasChat === 'function') actualizarHerramientasChat();
}

function pintarFotografiaChat() {
  const panel = document.getElementById('foto-preview');
  panel.hidden = fotosActuales.length === 0;
  const lista = document.getElementById('foto-preview-lista');
  lista.replaceChildren();
  fotosActuales.forEach((file, index) => {
    const card = document.createElement('div'); card.className = 'foto-preview-item';
    const image = document.createElement('img'); image.src = fotosURLs[index]; image.alt = 'Vista previa de la foto ' + (index + 1);
    const data = document.createElement('div'); data.className = 'foto-preview-datos';
    const name = document.createElement('div'); name.className = 'foto-preview-nombre'; name.textContent = 'Foto ' + (index + 1) + ': ' + file.name;
    const size = document.createElement('div'); size.className = 'foto-preview-info'; size.textContent = (file.size / 1024).toFixed(0) + ' KB';
    const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'foto-quitar-individual';
    remove.dataset.quitarFoto = String(index); remove.setAttribute('aria-label', 'Quitar foto ' + (index + 1)); remove.title = 'Quitar foto ' + (index + 1); remove.textContent = '×';
    remove.addEventListener('click', () => quitarFotografiaChat(index));
    data.append(name, size); card.append(image, data, remove); lista.appendChild(card);
  });
  const count = fotosActuales.length;
  const bytes = fotosActuales.reduce((sum, file) => sum + file.size, 0);
  document.getElementById('foto-preview-resumen').textContent = count + (count === 1 ? ' foto adjunta' : ' fotos adjuntas') + ' · ' + (bytes / 1024 / 1024).toFixed(1) + ' MB';
  document.getElementById('quitar-foto').textContent = count > 1 ? 'Quitar todas' : 'Quitar';
  document.getElementById('foto-preview-aviso').textContent = (documentoActual && count === 2 ? 'El documento seleccionado aporta su texto como referencia. ' : '') + 'Las fotos se envían con cada pregunta y no se guardan en el historial.';
  if (count) {
    document.getElementById('doc-header').classList.add('show');
    document.getElementById('doc-header-icon').textContent = '🖼️';
    const label = count === 1 ? 'fotografía' : count + ' fotografías';
    document.getElementById('doc-header-name').textContent = documentoActual ? documentoActual.replace(/\.txt$/i, '') + ' + ' + label : 'Análisis de ' + label;
    document.getElementById('badge-rag').style.display = 'none';
    document.getElementById('badge-global').style.display = 'none';
    document.getElementById('badge-hist').style.display = '';
    document.getElementById('input-msg').placeholder = count === 1 ? '¿Qué quieres saber de la foto? Puedes enviar sin escribir.' : 'Pregunta por las dos fotos o pide compararlas...';
  } else {
    if (documentoActual) {
      document.getElementById('doc-header-name').textContent = documentoActual.replace(/\.txt$/i, '');
      document.getElementById('doc-header-icon').textContent = /\.xlsx?\.txt$/i.test(documentoActual) ? '📊' : /\.docx?\.txt$/i.test(documentoActual) ? '📝' : /\.(png|jpg|jpeg|webp)\.txt$/i.test(documentoActual) ? '🖼️' : '📄';
      document.getElementById('badge-rag').style.display = '';
    } else if (!modoGlobal) document.getElementById('doc-header-name').textContent = 'Chat con fotografías';
    document.getElementById('input-msg').placeholder = modoGlobal ? 'Pregunta sobre los documentos indexados...' : documentoActual ? 'Haz una pregunta sobre el documento...' : 'Escribe tu pregunta o adjunta fotografías...';
  }
  actualizarEntradaChat();
}

function limpiarFotografiaChat(liberarTodas = false) {
  versionFoto++; fotosCargando = false;
  fotosActuales = []; fotosURLs = []; sincronizarFotosChat();
  document.getElementById('foto-input').value = '';
  if (liberarTodas) { for (const url of urlsFotosChat) URL.revokeObjectURL(url); urlsFotosChat.clear(); }
  pintarFotografiaChat();
}

function quitarFotografiaChat(index = null) {
  if (esperando || fotosCargando) return;
  if (index === null) { limpiarFotografiaChat(); return; }
  if (!Number.isInteger(index) || index < 0 || index >= fotosActuales.length) return;
  versionFoto++; fotosActuales.splice(index, 1); fotosURLs.splice(index, 1); sincronizarFotosChat(); pintarFotografiaChat();
}

function cargarVistaFotoChat(file) {
  const url = URL.createObjectURL(file);
  return new Promise((resolve, reject) => {
    const image = new Image();
    image.onerror = () => { URL.revokeObjectURL(url); reject(new Error('No se pudo abrir ' + file.name + '. Selecciona una imagen válida.')); };
    image.onload = () => {
      if (image.naturalWidth > 10000 || image.naturalHeight > 10000 || image.naturalWidth * image.naturalHeight > 25000000) {
        URL.revokeObjectURL(url); reject(new Error(file.name + ' tiene demasiada resolución. Redúcela antes de adjuntarla.')); return;
      }
      resolve({ file, url });
    };
    image.src = url;
  });
}

async function seleccionarFotografiasChat(files) {
  if (esperando || fotosCargando) return;
  const incoming = Array.from(files || []);
  document.getElementById('foto-input').value = '';
  if (!incoming.length) return;
  if (fotosActuales.length + incoming.length > MAX_FOTOS_CHAT) { mostrarToast('error', 'Puedes adjuntar hasta 2 fotos por mensaje. Quita alguna antes de agregar otra.'); return; }
  for (const file of incoming) {
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) { mostrarToast('error', 'Selecciona fotografías JPG, PNG o WebP.'); return; }
    if (!file.size || file.size > MAX_BYTES_FOTO_CHAT) { mostrarToast('error', 'Cada foto debe pesar como máximo 3 MB. Revisa ' + file.name + '.'); return; }
  }
  const version = ++versionFoto;
  fotosCargando = true; actualizarEntradaChat();
  const loaded = await Promise.allSettled(incoming.map(cargarVistaFotoChat));
  const successful = loaded.filter(item => item.status === 'fulfilled').map(item => item.value);
  if (version !== versionFoto || esperando) { successful.forEach(item => URL.revokeObjectURL(item.url)); return; }
  const failure = loaded.find(item => item.status === 'rejected');
  fotosCargando = false;
  if (failure) { successful.forEach(item => URL.revokeObjectURL(item.url)); mostrarToast('error', failure.reason.message); actualizarEntradaChat(); return; }
  if (modoGlobal) nuevaConversacion();
  if (documentoComparar) { documentoComparar = ''; historial = []; convActualId = null; document.getElementById('messages').innerHTML = ''; document.getElementById('documento-comparar').value = ''; mostrarToast('warn', 'Las fotos se consultarán junto al documento principal en una conversación nueva.'); }
  for (const item of successful) { fotosActuales.push(item.file); fotosURLs.push(item.url); urlsFotosChat.add(item.url); }
  sincronizarFotosChat();
  document.getElementById('foto-preview-detalle').open = true;
  pintarFotografiaChat();
  if (iaLista) document.getElementById('input-msg').focus();
}

function seleccionarFotografiaChat(file) { return seleccionarFotografiasChat(file ? [file] : []); }

function agregarFotografiaMensaje(bubble, nombre, url, number = 1) {
  let gallery = bubble.querySelector('.fotos-mensaje');
  if (!gallery) { gallery = document.createElement('div'); gallery.className = 'fotos-mensaje'; bubble.prepend(gallery); }
  const figure = document.createElement('figure'); figure.className = 'foto-mensaje';
  const image = document.createElement('img'); image.src = url; image.alt = 'Foto ' + number + ' adjunta';
  const caption = document.createElement('figcaption'); caption.textContent = 'Foto ' + number + ': ' + nombre;
  figure.append(image, caption); gallery.appendChild(figure);
  const messages = document.getElementById('messages'); image.onload = () => { messages.scrollTop = messages.scrollHeight; };
}

document.getElementById('foto-input').addEventListener('change', event => seleccionarFotografiasChat(event.target.files));
window.addEventListener('beforeunload', () => { for (const url of urlsFotosChat) URL.revokeObjectURL(url); });
