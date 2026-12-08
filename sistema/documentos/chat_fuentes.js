function agregarReferenciasChat(bubble, referencias){
 if(!bubble||!Array.isArray(referencias)||!referencias.length)return;
 const box=document.createElement('div');box.className='document-references';
 const title=document.createElement('strong');title.textContent='Fuentes del análisis';box.appendChild(title);
 for(const ref of referencias.slice(0,8)){
  if(typeof ref.url!=='string'||!/^\/sistema\/modules\/fuente\.php\?version=[a-f0-9]{32}&seccion=s\d+$/.test(ref.url))continue;
  const a=document.createElement('a');a.href=ref.url;a.target='_blank';a.rel='noopener';a.textContent=`[${ref.id}] ${ref.name} · v${ref.version_number} · ${ref.label}`;box.appendChild(a);
 }bubble.appendChild(box);
}
async function leerRespuestaChat(response){
 let data;
 try { data = await response.json(); }
 catch (_) { throw new Error('El servidor no devolvió una respuesta válida. Actualiza la página y vuelve a intentarlo.'); }
 if(!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('El servidor no pudo completar la consulta.');
 if(!response.ok && typeof data.error !== 'string') throw new Error('El servidor no pudo completar la consulta.');
 return data;
}
async function chatFetch(options){
 const headers=new Headers(options.headers||{});headers.set('X-CSRF-Token',window.SISTEMA_SESION.csrf);
 const response=await fetch(CHAT_API,{...options,headers});
 if(response.status===401){mostrarToast('error','Tu sesión terminó. Inicia sesión de nuevo.');document.getElementById('input-msg').disabled=true;setTimeout(()=>location.assign('/sistema/'),1200);}
 if(response.status===403)mostrarToast('error','Tu cuenta no tiene permiso para realizar esta operación.');
 return response;
}
