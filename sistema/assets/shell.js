(() => {
 const icon = name => `<svg class="ui-icon" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="/sistema/assets/icons.svg#${name}"></use></svg>`;
 function closeNav(){document.body.classList.remove('nav-open');document.querySelector('.mobile-toggle')?.setAttribute('aria-expanded','false');document.querySelector('.mobile-toggle')?.setAttribute('aria-label','Abrir navegación');}
 const topbar=document.querySelector('.topbar');
 if(topbar && document.querySelector('#workspace-navigation')){
  const button=document.createElement('button');button.type='button';button.className='mobile-toggle';button.setAttribute('aria-label','Abrir navegación');button.setAttribute('aria-controls','workspace-navigation');button.setAttribute('aria-expanded','false');button.innerHTML=icon('menu');
  button.addEventListener('click',()=>{const open=document.body.classList.toggle('nav-open');button.setAttribute('aria-expanded',String(open));button.setAttribute('aria-label',open?'Cerrar navegación':'Abrir navegación');});topbar.prepend(button);
 }
 document.querySelector('.nav-backdrop')?.addEventListener('click',closeNav);document.addEventListener('keydown',e=>{if(e.key==='Escape')closeNav();});
 document.querySelectorAll('.nav-item').forEach(a=>a.addEventListener('click',closeNav));
 const h=topbar?.querySelector('h1');if(h && !h.querySelector('svg')){const text=h.textContent.replace(/^[^\p{L}\p{N}]+/u,'').trim();const name=location.pathname.includes('reportes')?'chart':location.pathname.includes('usuarios')?'users':location.pathname.includes('kpis')?'activity':location.pathname.includes('chat')?'chat':'file';h.innerHTML=icon(name)+`<span>${text}</span>`;}
 document.querySelectorAll('.kpi-icon').forEach((e,i)=>e.innerHTML=icon(['file','layers','calendar','clock'][i] || 'activity'));
 document.querySelectorAll('.service-icon').forEach((e,i)=>e.innerHTML=icon(['spark','layers','activity','chat'][i] || 'activity'));
})();
