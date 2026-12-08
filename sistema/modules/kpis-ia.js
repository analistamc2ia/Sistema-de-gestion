(() => {
  const container = document.getElementById('ia-usage-models');
  const feedback = document.getElementById('ia-usage-feedback');
  const refresh = document.getElementById('ia-usage-refresh');
  if (!container || !feedback || !refresh) return;
  const number = new Intl.NumberFormat('es-MX');
  const timestamp = new Intl.DateTimeFormat('es-MX', { timeZone: 'America/Mexico_City', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
  let reading = null;
  let serverTime = 0;
  let started = 0;
  let busy = false;
  let sessionEnded = false;
  const make = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const now = () => serverTime + (performance.now() - started) / 1000;
  function metric(label, value) {
    const box = make('div', 'ia-quota-metric');
    box.append(make('div', 'ia-quota-metric-label', label));
    if (!value || !Number.isInteger(value.limite) || !Number.isInteger(value.restante) || value.limite <= 0 || value.restante < 0 || value.restante > value.limite) {
      box.append(make('div', 'ia-quota-empty', 'Sin lectura disponible'));
      return box;
    }
    const amount = make('div', 'ia-quota-amount');
    amount.append(make('span', 'ia-quota-number', number.format(value.restante)), make('span', 'ia-quota-total', `de ${number.format(value.limite)} · saldo observado`));
    const bar = make('progress');
    bar.max = value.limite;
    bar.value = value.restante;
    bar.setAttribute('aria-label', `${label}: ${number.format(value.restante)} de ${number.format(value.limite)}, última lectura`);
    box.dataset.low = String(value.restante / value.limite < 0.2);
    box.append(amount, bar);
    return box;
  }
  function waitText(model) {
    const seconds = Math.max(0, Math.ceil((model.esperar_hasta || 0) - now()));
    if (seconds) {
      const minutes = Math.floor(seconds / 60);
      return `Espera indicada por Groq: ${minutes}:${String(seconds % 60).padStart(2, '0')}`;
    }
    if (model.esperar_hasta) return 'La espera terminó; pendiente de una nueva lectura.';
    return model.estado === 'incidencia' ? 'La última consulta registró una limitación o incidencia.' : 'Sin espera registrada.';
  }
  function updateTimers() {
    if (!reading) return;
    for (const model of reading.modelos) {
      const card = Array.from(container.children).find(node => node.dataset.model === model.id);
      if (!card) continue;
      const wait = card.querySelector('.ia-quota-wait');
      const active = Number(model.esperar_hasta) > now();
      wait.textContent = waitText(model);
      wait.dataset.waiting = String(active);
      const badge = card.querySelector('.ia-quota-badge');
      if (model.estado === 'pausa' && !active) {
        badge.textContent = 'Pendiente de lectura';
        badge.dataset.state = 'sin_lectura';
      }
    }
  }
  function render(data) {
    reading = data;
    serverTime = data.servidor_ahora;
    started = performance.now();
    container.replaceChildren();
    for (const model of data.modelos) {
      const card = make('article', 'ia-quota-card');
      card.dataset.model = model.id;
      const heading = make('div', 'ia-quota-heading');
      const title = make('div');
      title.append(make('h3', '', model.nombre), make('div', 'ia-quota-model', model.modelo_corto));
      const labels = { sin_lectura: 'Sin lectura reciente', pausa: 'Espera de Groq', incidencia: 'Revisar última lectura', observado: model.lectura_antigua ? 'Lectura anterior' : 'Lectura registrada' };
      const badge = make('span', 'ia-quota-badge', labels[model.estado] || 'Sin lectura');
      badge.dataset.state = model.estado;
      heading.append(title, badge);
      const date = make('div', 'ia-quota-updated');
      if (model.observado_en) {
        const at = new Date(model.observado_en * 1000);
        const time = make('time', '', timestamp.format(at));
        time.dateTime = at.toISOString();
        date.append(make('span', '', 'Última lectura: '), time, make('span', '', ' · hora de Guadalajara'));
      } else date.textContent = 'Aún no hay respuestas de este modelo registradas. Se actualizará al utilizarlo.';
      card.append(heading, make('p', 'ia-quota-description', model.descripcion), metric('Solicitudes restantes por día · RPD', model.rpd), metric('Tokens restantes por minuto · TPM', model.tpm), make('div', 'ia-quota-wait'), date);
      container.append(card);
    }
    updateTimers();
  }
  async function load() {
    if (busy || sessionEnded) return;
    busy = true;
    refresh.disabled = true;
    try {
      const response = await fetch('/sistema/api/ia_uso.php', { credentials: 'same-origin', cache: 'no-store' });
      if (response.status === 401 || response.status === 403) {
        sessionEnded = true;
        throw new Error(response.status === 401 ? 'Tu sesión terminó. Inicia sesión de nuevo para consultar la cuota.' : 'Tu cuenta no tiene permiso para consultar estos indicadores.');
      }
      const data = await response.json();
      if (!response.ok || data.ok !== true || !Array.isArray(data.modelos) || !Number.isFinite(data.servidor_ahora)) throw new Error('No se pudieron actualizar las lecturas. Puedes intentarlo de nuevo.');
      render(data);
      feedback.textContent = data.registro_disponible ? 'Las lecturas guardadas se consultan automáticamente cada 30 segundos.' : 'El registro de cuota no está disponible temporalmente. No se mostrarán saldos estimados.';
    } catch (error) {
      feedback.textContent = error.message || 'No se pudieron consultar las lecturas.';
    } finally {
      busy = false;
      refresh.disabled = sessionEnded;
    }
  }
  refresh.addEventListener('click', load);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });
  setInterval(() => { if (!document.hidden) load(); }, 30000);
  setInterval(updateTimers, 1000);
  load();
})();
