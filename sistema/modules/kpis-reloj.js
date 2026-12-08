(() => {
  const reloj = document.getElementById('kpi-hora');
  const fecha = document.getElementById('kpi-fecha');
  if (!reloj || !fecha) return;

  const instanteServidor = Number(reloj.dataset.servidorMs);
  if (!Number.isFinite(instanteServidor) || instanteServidor <= 0) return;
  const inicio = performance.now();
  const zona = reloj.dataset.zona;
  const formatoHora = new Intl.DateTimeFormat('es-MX', {
    timeZone: zona, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
  });
  const formatoFecha = new Intl.DateTimeFormat('es-MX', {
    timeZone: zona, day: '2-digit', month: '2-digit', year: 'numeric'
  });

  function actualizarReloj() {
    const ahora = new Date(instanteServidor + performance.now() - inicio);
    reloj.textContent = formatoHora.format(ahora);
    fecha.textContent = formatoFecha.format(ahora);
  }

  actualizarReloj();
  setInterval(actualizarReloj, 1000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) actualizarReloj();
  });
})();
