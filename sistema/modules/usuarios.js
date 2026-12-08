(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const csrf = document.querySelector('meta[name="sistema-csrf"]').content;
  let users = [], deleted = [], current = '', trashView = false, serverOffset = 0;
  const nowServer = () => Date.now() + serverOffset;
  const roles = {admin: 'Admin', gerente: 'Gerente', usuario: 'Usuario normal'};
  const descriptions = {
    admin: 'Acceso completo, incluida administración y WhatsApp.',
    gerente: 'Inicio, Documentos, Asistente IA, Reportes e Indicadores.',
    usuario: 'Inicio y Asistente IA, con consulta de la biblioteca compartida.'
  };

  function notice(message, kind = 'success') {
    const box = $('users-notice');
    box.textContent = message; box.dataset.kind = kind; box.hidden = false;
  }
  async function request(body) {
    const response = await fetch('/sistema/api/usuarios.php', body ? {
      method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
      body: JSON.stringify(body)
    } : {cache: 'no-store'});
    if (response.status === 401) {
      location.href = '/sistema/index.php?error=sesion';
      throw Error('Tu sesión terminó.');
    }
    const data = await response.json();
    if (!response.ok || !data.ok) throw Error(data.error || 'No se pudo completar la operación.');
    return data;
  }
  function node(tag, text, className) {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = text;
    if (className) element.className = className;
    return element;
  }
  function button(text, callback, className = 'users-secondary') {
    const element = node('button', text, className);
    element.type = 'button'; element.addEventListener('click', callback); return element;
  }
  function dateText(value) {
    return value ? new Date(value).toLocaleString('es-MX', {dateStyle: 'short', timeStyle: 'short', timeZone: 'America/Mexico_City'}) : 'Sin registro';
  }
  function render() {
    const filter = $('user-search').value.trim().toLocaleLowerCase();
    const pool = trashView ? deleted : users;
    const visible = pool.filter(user => (user.nombre + ' ' + user.username).toLocaleLowerCase().includes(filter));
    const activeAdmins = users.filter(user => user.activo && user.rol === 'admin').length;
    $('user-list').replaceChildren();
    $('user-count').textContent = trashView ? `${deleted.length} cuentas en la papelera` : `${users.length} cuentas · ${users.filter(user => user.activo).length} activas`;
    $('trash-count').textContent = deleted.length;
    $('view-users').setAttribute('aria-pressed', String(!trashView));
    $('view-trash').setAttribute('aria-pressed', String(trashView));
    $('user-date-label').textContent = trashView ? 'Eliminación y vencimiento' : 'Último acceso';
    $('users-list-help').textContent = trashView
      ? 'Puedes restaurar la cuenta y su historial durante 30 días. Después se eliminan automáticamente. La limpieza se revisa cada hora y al iniciar el sistema cuando el equipo está disponible.'
      : 'La cuenta y su historial privado pueden recuperarse desde Papelera durante 30 días. Después se eliminan automáticamente. Los documentos compartidos se conservan.';

    for (const user of visible) {
      const row = node('tr'), name = node('td'), display = node('strong', user.nombre);
      if (user.id === current) display.append(node('span', 'Tu cuenta', 'users-you'));
      name.append(display, node('span', user.username, 'users-username'));
      const role = node('td');
      role.append(node('span', roles[user.rol] || user.rol, 'users-role users-role-' + user.rol));
      const status = node('td'), badge = node('span', trashView ? 'En papelera' : user.activo ? 'Activa' : 'Inactiva', 'users-status');
      badge.dataset.active = user.activo ? '1' : '0'; badge.dataset.deleted = trashView ? '1' : '0'; status.append(badge);
      const last = node('td', dateText(trashView ? user.eliminado_en : user.ultimo_acceso));
      const remaining = user.vence_en ? Math.max(0, Math.ceil((Date.parse(user.vence_en) - nowServer()) / 86400000)) : 0;
      if (trashView) {
        last.append(node('span', 'Vence: ' + dateText(user.vence_en), 'users-expiry'));
        badge.append(node('span', remaining ? remaining + (remaining === 1 ? ' día restante' : ' días restantes') : 'Plazo vencido', 'users-expiry'));
      }
      const actions = node('td'), buttons = node('div', undefined, 'users-actions');
      if (trashView) {
        const restoreButton = button('Restaurar', () => restore(user, restoreButton));
        restoreButton.setAttribute('aria-label', 'Restaurar usuario ' + user.username);
        restoreButton.disabled = !user.restaurable || !remaining;
        if (restoreButton.disabled) restoreButton.title = 'El plazo de recuperación terminó. La limpieza está pendiente de su siguiente ejecución.';
        buttons.append(restoreButton);
      } else {
        const remove = button('Eliminar', () => removeUser(user), 'users-secondary users-danger');
        remove.setAttribute('aria-label', 'Eliminar usuario ' + user.username);
        remove.disabled = user.id === current || (user.rol === 'admin' && user.activo && activeAdmins < 2);
        if (remove.disabled) remove.title = user.id === current ? 'No puedes eliminar tu propia cuenta.' : 'Debe conservarse un administrador activo.';
        buttons.append(button('Editar acceso', () => edit(user)), button('Contraseña', () => password(user)), remove);
      }
      actions.append(buttons); row.append(name, role, status, last, actions); $('user-list').append(row);
    }
    if (!visible.length) {
      const row = node('tr'), cell = node('td', filter ? 'No hay cuentas que coincidan con la búsqueda.' : trashView ? 'La papelera está vacía.' : 'No hay cuentas disponibles.');
      cell.colSpan = 5; row.append(cell); $('user-list').append(row);
    }
  }
  async function load() {
    const data = await request(); if (Number.isFinite(Date.parse(data.hora_servidor))) serverOffset = Date.parse(data.hora_servidor) - Date.now(); users = data.usuarios; deleted = data.eliminados || []; current = data.actual; render();
  }
  function dialogError(dialog, message) {
    const error = dialog.querySelector('.users-dialog-error'); error.textContent = message || ''; error.hidden = !message;
  }
  function edit(user) {
    const dialog = $('edit-user'), form = $('edit-form'); form.reset();
    form.elements.id.value = user.id; form.elements.nombre.value = user.nombre;
    form.elements.rol.value = user.rol; form.elements.activo.checked = user.activo;
    const self = user.id === current;
    form.elements.rol.disabled = self; form.elements.activo.disabled = self; $('edit-self').hidden = !self;
    $('edit-username').textContent = 'Usuario: ' + user.username + ' · El nombre de usuario se conserva.';
    dialogError(dialog, ''); dialog.showModal();
  }
  function password(user) {
    const dialog = $('password-user'), form = $('password-form'); form.reset(); form.elements.id.value = user.id;
    $('password-account').textContent = user.nombre + ' · ' + user.username; dialogError(dialog, ''); dialog.showModal();
  }
  function removeUser(user) {
    if (user.id === current) return;
    const dialog = $('delete-user'), form = $('delete-form'); form.reset();
    form.elements.id.value = user.id; form.elements.confirmacion.value = user.username;
    $('delete-account').textContent = user.nombre + ' · ' + user.username;
    dialogError(dialog, ''); dialog.showModal();
  }
  async function restore(user, control) {
    if (!user.restaurable || Date.parse(user.vence_en) <= nowServer()) {
      notice('El plazo de 30 días terminó. Esta cuenta ya no puede restaurarse.', 'error');
      await load(); return;
    }
    control.disabled = true; control.textContent = 'Restaurando…';
    try {
      const data = await request({accion: 'restaurar', id: user.id}); notice(data.message); await load();
    } catch (error) { notice(error.message, 'error'); }
    finally { control.disabled = false; control.textContent = 'Restaurar'; }
  }
  function passwordsMatch(form) {
    const password = form.elements.password, confirmation = form.elements.confirmacion;
    confirmation.setCustomValidity(password.value === confirmation.value ? '' : 'Las contraseñas no coinciden.');
    return form.reportValidity();
  }
  for (const id of ['create-user', 'password-form']) {
    const form = $(id);
    form.elements.confirmacion.addEventListener('input', () => form.elements.confirmacion.setCustomValidity(''));
    form.elements.password.addEventListener('input', () => form.elements.confirmacion.setCustomValidity(''));
  }
  async function submit(form, operation, onError, saving = 'Guardando…') {
    const control = form.querySelector('button[type="submit"]'), text = control.textContent;
    control.disabled = true; control.textContent = saving;
    try { await operation(); } catch (error) { onError(error.message); }
    finally { control.disabled = false; control.textContent = text; }
  }
  $('create-user').addEventListener('submit', event => {
    event.preventDefault(); const form = event.currentTarget; if (!passwordsMatch(form)) return;
    submit(form, async () => {
      const data = await request({accion: 'crear', nombre: form.elements.nombre.value, username: form.elements.username.value,
        rol: form.elements.rol.value, password: form.elements.password.value, confirmacion: form.elements.confirmacion.value, activo: true});
      form.reset(); $('new-role-help').textContent = descriptions.usuario; notice(data.message); trashView = false; await load();
    }, message => notice(message, 'error'));
  });
  $('edit-form').addEventListener('submit', event => {
    event.preventDefault(); const form = event.currentTarget;
    submit(form, async () => {
      const data = await request({accion: 'editar', id: form.elements.id.value, nombre: form.elements.nombre.value,
        rol: form.elements.rol.value, activo: form.elements.activo.checked});
      $('edit-user').close(); notice(data.message); await load();
    }, message => dialogError($('edit-user'), message));
  });
  $('password-form').addEventListener('submit', event => {
    event.preventDefault(); const form = event.currentTarget; if (!passwordsMatch(form)) return;
    submit(form, async () => {
      const data = await request({accion: 'password', id: form.elements.id.value, password: form.elements.password.value,
        confirmacion: form.elements.confirmacion.value});
      form.reset(); $('password-user').close(); notice(data.message);
      if (data.volver_login) { setTimeout(() => location.assign('/sistema/index.php?error=password_actualizada'), 1600); return; }
      await load();
    }, message => dialogError($('password-user'), message));
  });
  $('delete-form').addEventListener('submit', event => {
    event.preventDefault(); const form = event.currentTarget;
    submit(form, async () => {
      const data = await request({accion: 'eliminar', id: form.elements.id.value, confirmacion: form.elements.confirmacion.value});
      $('delete-user').close(); notice(data.message); await load(); $('view-trash').focus();
    }, message => dialogError($('delete-user'), message), 'Eliminando…');
  });
  for (const dialog of document.querySelectorAll('dialog')) {
    dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => { dialog.querySelector('form').reset(); dialogError(dialog, ''); });
  }
  $('view-users').addEventListener('click', () => { trashView = false; render(); });
  $('view-trash').addEventListener('click', () => { trashView = true; render(); });
  $('new-role').addEventListener('change', event => $('new-role-help').textContent = descriptions[event.target.value] || '');
  $('user-search').addEventListener('input', render);
  setInterval(() => { if (trashView && !document.querySelector('dialog[open]')) render(); }, 60000);
  load().catch(error => notice(error.message, 'error'));
})();
