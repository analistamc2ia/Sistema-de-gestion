(() => {
 const root=document.getElementById('sg-documentos');if(!root)return;
 const admin=root.dataset.admin==='1',csrf=root.dataset.csrf,endpoint='/sistema/api/documentos.php';
 const jobs=root.querySelector('[data-jobs]'),library=root.querySelector('[data-library]'),notice=root.querySelector('[data-notice]'),dialog=document.getElementById('sg-versiones');
 const states=['recibido','extrayendo','analizando','guardando','indexando','listo'];
 const names={recibido:'Recibido',extrayendo:'Extrayendo contenido',analizando:'Analizando con IA',guardando:'Conservando versión',indexando:'Preparando para el chat',listo:'Disponible en el chat',revision_pendiente:'Pendiente de aprobación',error:'No se completó'};
 let timer,versionDocument='';
 const el=(tag,text,className)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;if(className)e.className=className;return e;};
 const button=(text,action)=>{const b=el('button',text,'sg-button');b.type='button';b.addEventListener('click',action);return b;};
 const link=(text,url)=>{const a=el('a',text,'sg-button');a.href=url;a.target='_blank';a.rel='noopener';return a;};
 async function request(action,body){
  const response=await fetch(endpoint+(body?'':'?accion='+encodeURIComponent(action)),body?{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({accion:action,...body})}:{});
  const data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'No se pudo completar la operación.');return data;
 }
 function error(e){notice.hidden=false;notice.textContent=e.message||String(e);}
 async function busy(b,callback){const text=b.textContent;b.disabled=true;b.textContent='Espera…';try{await callback();}catch(e){error(e);}finally{b.disabled=false;b.textContent=text;}}
 async function renderJobs(){
  const data=await request('trabajos');jobs.replaceChildren();let active=false;
  if(!data.trabajos.length)jobs.append(el('p','Los archivos que cargues aparecerán aquí con su estado real.','sg-muted'));
  for(const job of data.trabajos){
   const row=el('article',undefined,'sg-job');const top=el('div',undefined,'sg-row');top.append(el('strong',job.name),el('span',names[job.status]||job.status,'sg-status '+job.status));row.append(top);
   const terminal=['listo','error','revision_pendiente'].includes(job.status);active ||= !terminal;
   const bar=el('div',undefined,'sg-progress');bar.setAttribute('role','progressbar');bar.setAttribute('aria-label',names[job.status]||job.status);const pct=terminal?100:Math.round((states.indexOf(job.status)+1)/6*100);bar.setAttribute('aria-valuenow',pct);bar.setAttribute('aria-valuemin','0');bar.setAttribute('aria-valuemax','100');const fill=el('i');fill.style.width=pct+'%';bar.append(fill);row.append(bar);
   const details=el('div',undefined,'sg-row sg-muted');details.append(el('span',new Date(job.created).toLocaleString('es-MX')+(job.attempt>1?' · Intento '+job.attempt:'')));
   if(job.status==='error'){row.append(el('p',job.error,'sg-error'));const retry=button('Reintentar',()=>busy(retry,async()=>{await request('reintentar',{id:job.id});await refresh();}));details.append(retry);}
   if(job.status==='listo')details.append(link('Abrir versión','/sistema/modules/fuente.php?version='+job.version_id));
   if(job.status==='revision_pendiente')row.append(el('p','Se conservó la nueva versión. Un administrador debe aprobarla para sustituir la vigente.','sg-muted'));
   if(job.notice)row.append(el('p',job.notice,'sg-muted'));row.append(details);jobs.append(row);
  }return active;
 }
 async function renderLibrary(){
  const data=await request('listar');library.replaceChildren();
  if(!data.documentos.length)library.append(el('p','Todavía no hay documentos disponibles.','sg-muted'));
  for(const doc of data.documentos){
   const row=el('article',undefined,'sg-library-item');const info=el('div',undefined,'sg-library-info');info.append(el('strong',doc.name));
   info.append(el('span',doc.archived?'Archivado':`Versión ${doc.sequence} vigente${doc.revision?' · Revisión '+doc.revision:''}`,'sg-muted'));row.append(info);
   const actions=el('div',undefined,'sg-actions');if(doc.version_id)actions.append(link('Ver fuente','/sistema/modules/fuente.php?version='+doc.version_id));
   actions.append(button('Versiones',()=>versions(doc.id)));if(admin){const archive=button(doc.archived?'Restaurar':'Archivar',()=>{if(!doc.archived&&!confirm('¿Archivar este documento? Sus versiones se conservarán y dejará de aparecer en las consultas.'))return;busy(archive,async()=>{await request('archivar',{documento:doc.id,archivado:!doc.archived});await renderLibrary();});});actions.append(archive);}row.append(actions);library.append(row);
  }
 }
 async function versions(id){
  try{
   const data=await fetch(endpoint+'?accion=versiones&documento='+encodeURIComponent(id)).then(r=>r.json());if(!data.ok)throw Error(data.error||'No se pudieron cargar las versiones.');versionDocument=id;
   dialog.querySelector('[data-version-title]').textContent=data.documento.nombre;const list=dialog.querySelector('[data-version-list]');list.replaceChildren();
   for(const v of data.versiones){const row=el('article',undefined,'sg-version');row.append(el('strong',`Versión ${v.sequence} · ${v.vigente?'Vigente':v.approved?'Anterior':'Pendiente de aprobación'}`));row.append(el('p',new Date(v.created).toLocaleString('es-MX'),'sg-muted'));const actions=el('div',undefined,'sg-actions');actions.append(link('Consultar fuente',v.url));
    if(admin){const label=el('input');label.type='text';label.maxLength=60;label.value=v.revision;label.placeholder='Ej. Revisión 02';label.setAttribute('aria-label','Revisión de la versión '+v.sequence);actions.append(label);const save=button('Guardar revisión',()=>busy(save,async()=>{await request('revision',{version:v.id,revision:label.value});await renderLibrary();}));actions.append(save);
     if(!v.vigente){const publish=button('Marcar vigente',()=>{if(!confirm('¿Usar esta versión como vigente? El chat y las consultas utilizarán su contenido.'))return;busy(publish,async()=>{await request('vigente',{version:v.id});await refresh();await versions(id);});});actions.append(publish);}
    }else if(v.revision)actions.append(el('span','Revisión '+v.revision));row.append(actions);list.append(row);
   }if(!dialog.open)dialog.showModal();
  }catch(e){error(e);}
 }
 async function refresh(){clearTimeout(timer);notice.hidden=true;try{const active=await renderJobs();await renderLibrary();timer=setTimeout(refresh,active?2500:15000);}catch(e){error(e);timer=setTimeout(refresh,15000);}}
 root.querySelector('[data-refresh]').addEventListener('click',refresh);dialog.querySelector('[data-close]').addEventListener('click',()=>dialog.close());
 const sync=root.querySelector('[data-sync]');sync?.addEventListener('click',()=>busy(sync,async()=>{await request('sincronizar',{});await refresh();}));
 document.addEventListener('visibilitychange',()=>{if(document.hidden)clearTimeout(timer);else refresh();});window.refrescarDocumentosSistema=refresh;refresh();
})();
