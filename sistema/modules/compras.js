(() => {
 'use strict';
 const $=id=>document.getElementById(id), csrf=document.querySelector('meta[name="csrf-token"]').content;
 const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const money=v=>v===null||v===undefined?'—':new Intl.NumberFormat('es-MX',{style:'currency',currency:'MXN',maximumFractionDigits:4}).format(Number(v));
 const day=s=>new Date(s+'T12:00:00Z').toLocaleDateString('es-MX',{day:'2-digit',month:'short',year:'numeric',timeZone:'UTC'});
 const locality=v=>v==='Sin especificar'?'Por asignar':v;
 const markets=['Sin especificar','Guadalajara','CDMX','Monterrey'];
 const marketSelect=r=>'<select data-location="'+r.id+'" data-original="'+esc(r.mercado)+'" aria-label="Localidad de '+esc(r.producto)+' del '+esc(r.date)+'">'+markets.map(m=>'<option value="'+esc(m)+'"'+(m===r.mercado?' selected':'')+'>'+esc(locality(m))+'</option>').join('')+'</select>';
 let state=null,page=1,selected='',requestId=0;
 const today=$('to').value;
 async function api(params={},body=null){
  if(body&&body.action!=='preview')body={...body,group:state?.group||$('group').value};
  if(!body&&params.action==='detail')params={...params,group:state?.group||$('group').value};
  const response=await fetch('../api/compras.php'+(body?'':'?'+new URLSearchParams(params)),{
   method:body?'POST':'GET',credentials:'same-origin',headers:body?{'Content-Type':'application/json','X-CSRF-Token':csrf}:{},
   ...(body?{body:JSON.stringify(body)}:{})
  });
  let result;
  try{result=await response.json();}catch{throw new Error('La sesión o el servicio no están disponibles. Actualiza la página.');}
  if(!response.ok||!result.ok)throw new Error(result.error||'No se pudo completar la operación.');
  return result;
 }
 function showError(error){$('cp-error').hidden=!error;$('cp-error').textContent=error?error.message:'';}
 async function load(){
  const request=++requestId;$('refresh').disabled=true;
  try{
   const params={action:'dashboard',from:$('from').value,to:$('to').value,unit:$('unit').value,pending:$('only-pending').checked?'1':'0',unassigned:$('only-unassigned').checked?'1':'0',page:String(page)};
   if($('group').value)params.group=$('group').value;
   if(selected)params.series=selected;
   const data=await api(params);if(request!==requestId)return;
   state=data;selected=data.series;render();showError(null);
  }catch(error){if(request===requestId)showError(error);}
  finally{if(request===requestId)$('refresh').disabled=false;}
 }
 function render(){
  const d=state,c=d.counts;
  $('group').innerHTML='<option value="all">Todos los grupos autorizados</option>'+d.groups.map(g=>'<option value="'+esc(g.id)+'">'+esc(g.nombre+(!g.captura&&!g.respuestas?' · pausado':''))+'</option>').join('');
  $('group').value=d.group;
  $('capture-state').textContent=d.capture.enabled?(d.group==='all'?'Captura: '+d.capture.active_groups+' de '+d.capture.total_groups+' grupos':'Captura activa'):'Captura pausada';
  $('capture-state').classList.toggle('paused',!d.capture.enabled);
  $('capture-group').textContent=d.capture.group||'Grupo pendiente de configurar';
  $('capture-last').textContent=d.capture.last_event?'Último mensaje recibido: '+d.capture.last_event:'Esperando mensajes del grupo';
  $('metric-products').textContent=c.productos||0;$('metric-quotes').textContent=c.validos||0;$('metric-location').textContent=c.sin_localidad||0;$('pending-count').textContent='('+(c.pendientes||0)+')';
  $('product').innerHTML=d.catalog.length?d.catalog.map(p=>'<option value="'+esc(p.key)+'">'+esc(p.producto+' · '+locality(p.mercado)+(p.condiciones?' · '+p.condiciones:'')+(d.group==='all'?' · '+p.group_name:''))+'</option>').join(''):'<option value="">Todavía no hay productos registrados</option>';
  $('product').value=selected;$('product').disabled=!d.catalog.length;
  $('chart-source').textContent=d.chart_group?'Origen de la gráfica y comparación: '+d.chart_group:'';
  $('chart-count').textContent=d.history.count+' cotizaciones en el período';chart(d.history.points);
  $('chart-values').innerHTML=d.history.points.filter(p=>p.count).map(p=>'<tr><td>'+day(p.date)+'</td><td>'+money(p.median)+'</td><td>'+money(p.min)+'</td><td>'+money(p.max)+'</td><td>'+p.count+'</td></tr>').join('')||'<tr><td colspan="5" class="cp-table-empty">No hay valores en este período.</td></tr>';
  $('minimum').textContent=d.rules.minimum;
  const comparison=d.comparison;
  $('signal').textContent=comparison.signal||'Esperando la primera cotización';
  $('latest-detail').textContent=comparison.latest?'Última cotización: '+money(comparison.latest.precio)+' MXN/kg · '+new Date(comparison.latest.publicado*1000).toLocaleString('es-MX',{timeZone:'America/Mexico_City'})+'. Umbral para destacar oportunidades: '+d.rules.discount+' %.':'Publica una cotización de texto en el grupo autorizado para comenzar.';
  for(const period of ['week','month']){
   const r=comparison[period],value=$(period+'-change'),detail=$(period+'-detail');value.className='';
   if(!r||!r.sufficient){value.textContent='Sin referencia';detail.textContent=r?r.count+' cotizaciones en '+r.days+' días. Se necesitan más datos.':'El histórico se irá construyendo con las publicaciones.';continue;}
   value.textContent=(r.change>0?'+':'')+r.change.toLocaleString('es-MX',{maximumFractionDigits:1})+' %';
   value.className=r.change<0?'lower':r.change>0?'higher':'';
   detail.textContent=money(r.median)+' de referencia · '+r.count+' cotizaciones / '+r.days+' días. '+day(r.from)+' – '+day(r.to)+'.';
  }
  const pending=$('only-pending').checked,unassigned=$('only-unassigned').checked;
  $('table-heading').textContent=pending?(unassigned?'Por revisar y sin localidad':'Mensajes pendientes de revisión'):(unassigned?'Cotizaciones sin localidad':'Cotizaciones del período');
  $('quotes').innerHTML=d.rows.length?d.rows.map(r=>'<tr><td>'+esc(r.date)+'</td><td>'+esc(r.producto)+'</td><td>'+esc(r.group_name)+'</td><td>'+money(r.precio)+'</td><td>'+marketSelect(r)+'</td><td><span class="cp-row-status '+(r.estado==='pendiente'?'pending':'')+'">'+(r.estado==='pendiente'?'Por revisar':'Válida')+'</span></td><td><button class="cp-link" data-detail="'+r.id+'">Ver mensaje →</button></td></tr>').join(''):'<tr><td colspan="7" class="cp-table-empty">'+(pending?'No hay cotizaciones pendientes.':unassigned?'Todas las cotizaciones tienen localidad.':'Todavía no hay cotizaciones para esta selección.')+'</td></tr>';
  $('page-info').textContent=d.total?((page-1)*30+1)+'–'+Math.min(page*30,d.total)+' de '+d.total+' cotizaciones':'0 cotizaciones';
  $('previous').disabled=page<=1;$('next').disabled=page*30>=d.total;
 }
 function chart(points){
  const values=points.filter(p=>p.median!==null);
  if(!values.length){$('chart').innerHTML='<div class="cp-empty"><strong>El histórico comienza con la primera cotización.</strong><p>Publica, por ejemplo, “Oregano 50” en el grupo autorizado. Se guardará automáticamente como $50 MXN por kg y podrás asignar su localidad aquí.</p></div>';return;}
  const W=960,H=290,L=74,R=24,T=25,B=43,w=W-L-R,h=H-T-B;
  const prices=values.map(p=>p.median),minimum=Math.min(...prices),maximum=Math.max(...prices);
  const pad=Math.max((maximum-minimum)*.15,maximum*.04,.1),lo=Math.max(0,minimum-pad),hi=maximum+pad;
  const x=i=>L+(points.length===1?w/2:i*w/(points.length-1)),y=v=>T+h-(v-lo)/(hi-lo)*h;
  let svg='<svg viewBox="0 0 '+W+' '+H+'" role="img" aria-label="Evolución del precio mediano por kilogramo. La línea une las medianas registradas, incluso entre períodos sin cotizaciones. Los valores también están disponibles en la tabla." xmlns="http://www.w3.org/2000/svg">';
  for(let i=0;i<=4;i++){const price=lo+(hi-lo)*i/4,yy=y(price);svg+='<line x1="'+L+'" y1="'+yy+'" x2="'+(W-R)+'" y2="'+yy+'" stroke="var(--border)" stroke-dasharray="3 4"/><text x="'+(L-10)+'" y="'+(yy+4)+'" text-anchor="end" fill="var(--muted)" font-size="11">'+esc(money(Number(price.toFixed(2))))+'</text>';}
  let segment=[];
  function finish(){if(segment.length>1)svg+='<polyline points="'+segment.join(' ')+'" fill="none" stroke="var(--accent)" stroke-width="2.5" stroke-linejoin="round"/>';segment=[];}
  // Keep every date on the time axis, but connect only observed medians across empty periods.
  points.forEach((p,i)=>{if(p.median===null)return;segment.push(x(i)+','+y(p.median));});finish();
  points.forEach((p,i)=>{if(p.median!==null)svg+='<circle cx="'+x(i)+'" cy="'+y(p.median)+'" r="3.6" fill="var(--accent)" stroke="var(--surface)" stroke-width="1.5"><title>'+esc(day(p.date)+' · '+money(p.median)+' MXN/kg · '+p.count+' cotizaciones · mín. '+money(p.min)+' / máx. '+money(p.max))+'</title></circle>';});
  const marks=new Set([0,points.length-1]);for(let i=1;i<5;i++)marks.add(Math.round((points.length-1)*i/5));
  for(const i of marks)svg+='<text x="'+x(i)+'" y="'+(H-13)+'" text-anchor="'+(i===0?'start':i===points.length-1?'end':'middle')+'" fill="var(--muted)" font-size="10">'+esc(day(points[i].date))+'</text>';
  $('chart').innerHTML=svg+'</svg>';
 }
 $('filters').addEventListener('submit',event=>{event.preventDefault();selected=$('product').value;page=1;document.querySelectorAll('[data-days]').forEach(b=>b.classList.remove('selected'));load();});
 $('group').addEventListener('change',()=>{selected='';page=1;load();});
 $('product').addEventListener('change',()=>{selected=$('product').value;page=1;load();});
 $('only-pending').addEventListener('change',()=>{page=1;load();});$('refresh').addEventListener('click',load);
 $('only-unassigned').addEventListener('change',()=>{page=1;load();});
 $('location-link').addEventListener('click',()=>{$('only-unassigned').checked=true;$('only-pending').checked=false;page=1;load();$('table-heading').scrollIntoView({behavior:'smooth',block:'center'});});
 $('previous').addEventListener('click',()=>{page--;load();});$('next').addEventListener('click',()=>{page++;load();});
 document.querySelectorAll('[data-days]').forEach(button=>button.addEventListener('click',()=>{
  const days=button.dataset.days;let start=new Date(today+'T12:00:00Z');
  if(days==='all'){start=new Date((state?.earliest_date||today)+'T12:00:00Z');$('unit').value='year';}
  else{start.setUTCDate(start.getUTCDate()-Number(days)+1);$('unit').value=Number(days)>=365?'month':Number(days)>=90?'week':'day';}
  $('from').value=start.toISOString().slice(0,10);$('to').value=today;page=1;
  document.querySelectorAll('[data-days]').forEach(b=>b.classList.toggle('selected',b===button));load();
 }));
 document.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',()=>$(button.dataset.close).close()));
 $('quotes').addEventListener('click',async event=>{
  const button=event.target.closest('[data-detail]');if(!button)return;
  try{
   const {row}=await api({action:'detail',id:button.dataset.detail});
   $('review-id').value=row.id;$('detail-meta').textContent=row.date+' · '+row.group_name+' · '+(row.nombre||row.autor.replace(/@.*$/,''))+' · '+locality(row.mercado);
   $('original-message').textContent=row.texto;$('review-reason').textContent=row.motivo||'Cotización registrada. Revisa los datos contra el mensaje original.';
   $('detail-assumptions').textContent=row.suposiciones||'';
   $('review-product').value=row.producto==='Por identificar'?'':row.producto;$('review-price').value=row.precio??'';
   $('review-market').value=row.mercado;$('review-conditions').value=row.condiciones;$('review-error').hidden=true;$('detail-dialog').showModal();
  }catch(error){showError(error);}
 });
 $('quotes').addEventListener('change',async event=>{
  const select=event.target.closest('[data-location]');if(!select)return;
  select.disabled=true;++requestId;
  try{
   await api({}, {action:'location',id:Number(select.dataset.location),market:select.value});
   page=1;await load();
  }catch(error){select.value=select.dataset.original;showError(error);}
  finally{select.disabled=false;}
 });
 async function review(action){
  const buttons=$('review-form').querySelectorAll('button');buttons.forEach(b=>b.disabled=true);
  try{
   await api({}, {action,id:Number($('review-id').value),product:$('review-product').value,price:$('review-price').value,market:$('review-market').value,conditions:$('review-conditions').value});
   $('detail-dialog').close();page=1;await load();
  }catch(error){$('review-error').textContent=error.message;$('review-error').hidden=false;}
  finally{buttons.forEach(b=>b.disabled=false);}
 }
 $('review-form').addEventListener('submit',event=>{event.preventDefault();review('review');});$('discard').addEventListener('click',()=>review('discard'));
 $('preview-open').addEventListener('click',()=>{$('preview-dialog').showModal();$('preview-text').focus();});
 $('preview-form').addEventListener('submit',async event=>{
  event.preventDefault();const button=event.submitter;button.disabled=true;
  try{
   const data=await api({}, {action:'preview',text:$('preview-text').value});
   $('preview-result').innerHTML=data.rows.length?data.rows.map(r=>'<div class="cp-preview-row"><strong>'+esc(r.producto)+'</strong><span>'+money(r.precio)+(r.precio!==null?' MXN/kg':'')+' · '+(r.estado==='valido'?'Captura automática':'Pendiente de revisión')+'</span><p>'+esc(r.motivo||r.suposiciones||'Producto, precio y unidad identificados.')+'</p><small>Localidad: por asignar</small></div>').join(''):'<p>No se identificaron cotizaciones. Escribe el producto y su precio; por ejemplo: Oregano 50.</p>';
  }catch(error){$('preview-result').textContent=error.message;}
  finally{button.disabled=false;}
 });
 load();
 setInterval(()=>{
  if(!document.hidden&&!document.querySelector('dialog[open]')&&!document.activeElement?.matches('input,select,textarea'))load();
 },30000);
})();
