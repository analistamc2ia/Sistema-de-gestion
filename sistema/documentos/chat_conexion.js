let conexionIAPendiente = false;

async function precalentarIA() {
  if (conexionIAPendiente) return;
  conexionIAPendiente = true;
  const dot = document.getElementById('ia-dot');
  const status = document.getElementById('ia-status-text');
  const notice = document.getElementById('estado-conexion');
  const message = document.getElementById('conexion-mensaje');
  const retry = document.getElementById('btn-reintentar-conexion');
  iaLista = false;
  dot.className = 'ia-dot cargando';
  status.textContent = 'Verificando conexión...';
  status.title = '';
  notice.hidden = true;
  retry.disabled = true;
  retry.textContent = 'Reintentar conexión';
  retry.onclick = precalentarIA;
  actualizarEntradaChat();

  let connected = false;
  let reason = 'No se pudo verificar la conexión con el servicio de IA.';
  let sessionInvalid = false;
  let wait = 0;
  try {
    for (let attempt = 0; attempt < 2; attempt++) {
      try {
        const response = await chatFetch({
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: new URLSearchParams({ accion: 'precalentar' })
        });
        sessionInvalid = response.status === 401 || response.status === 403;
        const data = await leerRespuestaChat(response);
        const seconds = Number(data.retry_after);
        wait = Number.isFinite(seconds) && seconds > 0 ? Math.min(86400, Math.ceil(seconds)) : 0;
        if (response.ok && data.ok === true) { connected = true; break; }
        reason = typeof data.error === 'string' && data.error.trim() ? data.error : reason;
      } catch (error) {
        reason = typeof error.message === 'string' && error.message ? error.message : reason;
      }
      // Session errors and the provider's pause must not trigger another request.
      if (sessionInvalid || wait > 0) break;
      if (attempt === 0) {
        status.textContent = 'Reintentando conexión...';
        await new Promise(resolve => setTimeout(resolve, 900));
      }
    }
  } finally {
    conexionIAPendiente = false;
  }

  iaLista = connected;
  dot.className = connected ? 'ia-dot listo' : 'ia-dot error';
  status.textContent = connected ? 'GroqCloud listo' : sessionInvalid ? 'Sesión no válida' : 'Conexión pendiente';
  status.title = connected ? '' : reason;
  notice.hidden = connected;
  if (!connected) {
    message.textContent = reason + (wait ? ' Respeta la espera indicada antes de reintentar. ' : ' ');
    retry.disabled = wait > 0;
    if (sessionInvalid) {
      retry.textContent = 'Actualizar página';
      retry.onclick = () => location.reload();
    }
    if (wait > 0) {
      pausarEnviosGroqChat(wait);
      setTimeout(() => { if (!notice.hidden && !conexionIAPendiente) retry.disabled = false; }, wait * 1000);
    }
  }
  // Interface failures are not reported as a Groq or n8n connection error.
  actualizarEntradaChat();
}
