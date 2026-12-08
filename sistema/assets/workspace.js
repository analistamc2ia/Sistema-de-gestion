(() => {
 const icon=(name,size=18)=>`<svg class="ui-icon" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="/sistema/assets/icons.svg#${name}"></use></svg>`;
 if(window.self!==window.top)document.documentElement.classList.add('embedded');
 document.querySelectorAll('.logo-mark').forEach(e=>e.innerHTML=icon(document.querySelector('.chat-page')?'chat':'layers',20));
 if(document.body.classList.contains('upload-page')){
  document.querySelector('.dropzone-icon').innerHTML=icon('upload',23);
  document.querySelectorAll('.h-icon').forEach(e=>e.innerHTML=icon('file',17));
  document.querySelectorAll('.h-date').forEach(e=>{const source=e.textContent.trim();if(/^\d{4}-\d{2}-\d{2}/.test(source)){e.title=source;e.textContent=new Date(source.slice(0,10)+'T12:00:00').toLocaleDateString('es-MX',{day:'2-digit',month:'short',year:'numeric'});}});
  const search=document.getElementById('history-search');
  search?.addEventListener('input',()=>{const value=search.value.toLocaleLowerCase();let count=0;document.querySelectorAll('.history-item').forEach(row=>{row.hidden=!row.textContent.toLocaleLowerCase().includes(value);if(!row.hidden)count++;});document.getElementById('history-no-results').hidden=count>0;});

 }
 if(document.querySelector('.chat-page')){
  const buttons=[['tab-docs','folder','Documentos'],['tab-hist','clock','Historial'],['tab-gest','layers','Gestión']];
  for(const[id,name,text]of buttons){const e=document.getElementById(id);if(e)e.innerHTML=icon(name,14)+text;}
  document.querySelectorAll('.doc-icon').forEach(e=>e.innerHTML=icon('file',18));
  document.querySelectorAll('.doc-item').forEach(e=>{e.setAttribute('role','button');e.setAttribute('tabindex','0');e.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();e.click();}});});
  const empty=document.querySelector('.empty-chat>span');if(empty)empty.innerHTML=icon('spark',30);
  const send=document.getElementById('btn-send');if(send)send.innerHTML=icon('arrow',19);
  const attach=document.querySelector('#btn-adjuntar-foto>span:first-child');if(attach)attach.innerHTML=icon('camera',18);
  const global=document.getElementById('btn-global');if(global)global.innerHTML=icon('search',15)+'Buscar en toda la biblioteca';
  const search=document.getElementById('doc-search');search?.addEventListener('input',()=>{const value=search.value.toLocaleLowerCase();document.querySelectorAll('.doc-item').forEach(e=>e.hidden=!e.textContent.toLocaleLowerCase().includes(value));});
  const doc=new URLSearchParams(location.search).get('documento');if(doc){const match=[...document.querySelectorAll('.doc-item')].find(e=>e.dataset.documento===doc);if(match)match.click();}
 }
})();
