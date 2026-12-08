(() => {
 const key='dashboard_theme',root=document.documentElement;
 const reducedMotion=window.matchMedia('(prefers-reduced-motion: reduce)');
 let transition=null,requestedTheme=null,changeId=0;
 const icon=name=>`<svg class="ui-icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="/sistema/assets/icons.svg#${name}"></use></svg>`;
 function syncIcon(){const b=document.getElementById('theme-icon');if(b){const dark=document.documentElement.dataset.theme==='dark';b.innerHTML=icon(dark?'sun':'moon');b.setAttribute('aria-label',dark?'Activar tema claro':'Activar tema oscuro');b.title=dark?'Activar tema claro':'Activar tema oscuro';}}
 function notify(){document.querySelectorAll('iframe').forEach(frame=>{try{frame.contentWindow.postMessage({type:'set-theme',theme:document.documentElement.dataset.theme},location.origin);}catch{}});}
 function apply(theme){theme=theme==='dark'?'dark':'light';document.documentElement.dataset.theme=theme;try{localStorage.setItem(key,theme);}catch{}document.cookie='site_theme='+theme+'; path=/; max-age=31536000; SameSite=Lax';syncIcon();notify();}
 let saved;try{saved=localStorage.getItem(key);}catch{}saved ||= document.cookie.match(/(?:^|; )site_theme=([^;]*)/)?.[1] || 'light';
 function clearReveal(){
  root.classList.remove('theme-switching');
  for(const name of ['--theme-reveal-x','--theme-reveal-y','--theme-reveal-radius'])root.style.removeProperty(name);
 }
 function stopReveal(){
  ++changeId;
  if(transition)transition.skipTransition();
  transition=null;requestedTheme=null;clearReveal();
 }
 function toggle(){
  const theme=(requestedTheme||root.dataset.theme)==='dark'?'light':'dark';
  stopReveal();
  if(reducedMotion.matches||typeof document.startViewTransition!=='function'||document.visibilityState==='hidden'){
   apply(theme);return;
  }
  const id=changeId,button=document.getElementById('theme-icon'),rect=button?.getBoundingClientRect();
  const width=window.innerWidth,height=window.innerHeight;
  const x=Math.max(0,Math.min(width,rect?rect.left+rect.width/2:width/2));
  const y=Math.max(0,Math.min(height,rect?rect.top+rect.height/2:height/2));
  const radius=Math.hypot(Math.max(x,width-x),Math.max(y,height-y))+2;
  root.style.setProperty('--theme-reveal-x',x+'px');root.style.setProperty('--theme-reveal-y',y+'px');
  root.style.setProperty('--theme-reveal-radius',radius+'px');root.classList.add('theme-switching');
  requestedTheme=theme;
  try{
   // The browser keeps the old page visible while the new theme is revealed.
   transition=document.startViewTransition(()=>{
    if(id!==changeId)return;
    apply(theme);
   });
   transition.ready.catch(()=>{if(id===changeId)apply(theme);});
   transition.finished.catch(()=>{}).finally(()=>{
    if(id===changeId){transition=null;requestedTheme=null;clearReveal();}
   });
  }catch{
   transition=null;requestedTheme=null;clearReveal();apply(theme);
  }
 }
 apply(saved);window.toggleTheme=toggle;
 function ready(){syncIcon();document.querySelectorAll('iframe').forEach(f=>f.addEventListener('load',notify));notify();}
 if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',ready);else ready();
 window.addEventListener('storage',e=>{if(e.key===key){stopReveal();root.dataset.theme=e.newValue==='dark'?'dark':'light';syncIcon();notify();}});
 reducedMotion.addEventListener('change',()=>{if(reducedMotion.matches&&requestedTheme){const theme=requestedTheme;stopReveal();apply(theme);}});
})();
