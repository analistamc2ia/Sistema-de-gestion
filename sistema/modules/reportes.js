(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const api = '../api/generar_reporte.php';
  const csrf = document.querySelector('meta[name="reportes-csrf"]').content;
  const fmt = n => n === null || n === undefined ? '—' : new Intl.NumberFormat('es-MX', {maximumFractionDigits: 4}).format(n);
  const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  let report = null, page = 0, busy = false, pending = false;
  function status(text, kind = '') { $('status').hidden = !text; $('status').className = 'report-status ' + kind; $('status').textContent = text; }
  function setBusy(value) {
    busy = value;
    ['generate','apply-chart','send-report','table-select','category-select','measure-select','aggregation-select','unit-select','kind-select'].forEach(id => $(id).disabled = value);
    $('generate').textContent = value ? 'Procesando…' : 'Generar reporte';
    downloads();
  }
  function downloads() {
    ['pdf-link','csv-link'].forEach(id => $(id).setAttribute('aria-disabled', String(busy || pending)));
    $('send-report').disabled = busy || pending;
  }
  async function request(body) {
    const multipart = body instanceof FormData;
    const response = await fetch(api, {method:'POST', headers: multipart ? {'X-CSRF-Token':csrf} : {'Content-Type':'application/json','X-CSRF-Token':csrf}, body: multipart ? body : JSON.stringify(body)});
    let data; try { data = await response.json(); } catch { throw new Error('El servidor no devolvió un reporte válido. Actualiza la página y revisa el archivo.'); }
    if (!response.ok || !data.ok) throw new Error(data.error || 'No se pudo completar la solicitud.');
    return data;
  }
  function options(id, items, value) {
    $(id).replaceChildren(...items.map(([v,label]) => { const o=document.createElement('option');o.value=v;o.textContent=label;return o; }));
    if (value !== null && value !== undefined) $(id).value=String(value);
  }
  function units() {
    const table=report.tables[Number($('table-select').value)];
    const column=table.columns[Number($('measure-select').value)];
    const choices=column?.units || [];
    options('unit-select', choices.length ? [[ '__all__', 'Selecciona una unidad' ], ...choices.map(u=>[u,u || 'Sin unidad explícita'])] : [['__all__','No aplica']], choices.length===1 ? choices[0] : '__all__');
  }
  function changed() { pending=true; $('pending-note').textContent='Hay cambios sin aplicar. Pulsa «Aplicar selección» antes de descargar o enviar.'; downloads(); }
  function render() {
    $('empty-state').hidden=true; $('result').hidden=false;
    $('result-title').textContent=report.filename;
    const rowCount=report.tables.reduce((n,t)=>n+t.rows.length,0);
    $('result-meta').textContent=`${report.created} · ${report.tables.length} ${report.tables.length===1?'tabla':'tablas'} · ${fmt(rowCount)} filas leídas`;
    $('summary-title').textContent=report.summary_kind==='ia' ? 'Síntesis con IA · muestra del documento' : 'Contenido del archivo';
    $('summary').textContent=report.summary;
    $('warnings').replaceChildren(...report.warnings.map(w=>{const d=document.createElement('div');d.textContent=w;return d;}));
    $('warnings').hidden=!report.warnings.length;
    const facts=report.facts || [];
    $('document-facts').innerHTML=facts.map(f=>`<div class="document-fact"><span>${esc(f.label)}</span><strong>${esc(f.value)}</strong></div>`).join('');
    $('document-facts').hidden=!facts.length;
    $('auto-selection-note').textContent=report.selection_note || '';
    $('auto-selection-note').hidden=!report.selection_note;
    const s=report.settings, table=report.tables[s.table];
    options('table-select',report.tables.map((t,i)=>[i,`${t.name} (${t.rows.length} filas)`]),s.table);
    options('category-select',table.headers.map((h,i)=>[i,h]),s.category);
    options('measure-select',[[-1,'Sin medida numérica'],...table.columns.flatMap((c,i)=>c.numeric?[[i,c.name]]:[])],s.measure);
    $('aggregation-select').value=s.aggregation; $('kind-select').value=s.kind;
    units(); if(s.unit !== null) $('unit-select').value=s.unit;
    $('table-source').textContent=table.source;
    const st=report.stats, unit=report.chart.unit;
    const component=table.component_group && /cantidad|peso|quantity/i.test(table.headers[s.measure] || '') && s.aggregation!=='count';
    const cards=component ? [['Componentes comparados',st.valid,''],['Suma de cantidades',st.sum,unit],['Menor cantidad',st.min,unit],['Mayor cantidad',st.max,unit]] : [['Registros comparados',st.valid,''],['Mínimo por registro',st.min,unit],['Máximo por registro',st.max,unit],['Promedio de registros',st.average,unit]];
    $('metrics').innerHTML=cards.map(([label,value,u])=>`<div class="metric"><span>${esc(label)}</span><strong>${esc(fmt(value))}</strong><em>${esc(u)}</em></div>`).join('');
    if(s.aggregation==='count') $('metrics').innerHTML=`<div class="metric"><span>Registros contados</span><strong>${fmt(st.valid)}</strong></div><div class="metric"><span>Categorías</span><strong>${fmt(report.chart.total_points)}</strong></div>`;
    drawChart(); page=0; renderTable();
    $('pdf-link').href=`${api}?accion=pdf&id=${encodeURIComponent(report.id)}`;
    $('csv-link').href=`${api}?accion=csv&id=${encodeURIComponent(report.id)}&tabla=${s.table}`;
    pending=false; $('pending-note').textContent='Los campos vacíos se mantienen sin dato. Puedes ajustar la tabla, las unidades y el tipo de gráfica.'; downloads();
  }
  function drawChart() {
    const c=report.chart; $('chart-title').textContent=c.title+(c.unit && !c.title.includes('('+c.unit+')')?` (${c.unit})`:'');
    const notes=[`Fuente: ${c.source}.`];
    if(c.excluded_totals) notes.push(`${c.excluded_totals} filas de total o subtotal excluidas de la gráfica.`);
    if(c.omitted) notes.push(`${c.omitted} filas sin categoría, sin número comparable o con otra unidad.`);
    if(c.total_points>25) notes.push(`Se muestran las primeras 25 de ${c.total_points} categorías en orden del archivo; consulta la tabla completa.`);
    if(c.kind==='line') notes.push('Líneas en el orden del archivo; no se interpreta como cronología automáticamente.');
    $('chart-note').textContent=notes.join(' ');
    $('chart-data').hidden=!c.available;
    if(!c.available) { $('chart').innerHTML=`<div class="chart-empty">${esc(c.reason)}</div>`; return; }
    const pts=c.points, low=Math.min(0,...pts.map(p=>p.value)), high=Math.max(0,...pts.map(p=>p.value)), span=high-low || 1;
    let svg='';
    if(c.kind==='bar') {
      const zero=(-low)/span*100;
      svg=`<div class="bar-series" role="list" aria-label="${esc(c.title)}">`;
      for(const p of pts) {
        const end=(p.value-low)/span*100, left=Math.min(zero,end), width=Math.abs(end-zero);
        svg+=`<div class="bar-row" role="listitem" title="${esc(p.label)}: ${esc(fmt(p.value))} ${esc(c.unit)}"><span class="bar-label">${esc(p.label)}</span><span class="bar-track" aria-hidden="true"><i class="bar-zero" style="left:${zero}%"></i><i class="bar-fill" style="left:${left}%;width:${width}%"></i></span><strong class="bar-value">${esc(fmt(p.value))}</strong></div>`;
      }
      svg+=`<div class="bar-scale" aria-hidden="true"><span></span><span class="bar-range"><span>${esc(fmt(low))}</span><span>${esc(fmt(high))}</span></span><span></span></div></div>`;
    } else {
      const x=i=>75+i/(pts.length-1)*755, y=n=>260-(n-low)/span*225;
      svg=`<svg viewBox="0 0 900 350" role="img" aria-label="${esc(c.title)}">`;
      for(let i=0;i<=4;i++){const v=low+span*i/4;svg+=`<line x1="75" y1="${y(v)}" x2="830" y2="${y(v)}" stroke="currentColor" opacity=".12"/><text x="65" y="${y(v)+4}" text-anchor="end" font-size="11" fill="currentColor">${esc(fmt(v))}</text>`;}
      svg+=`<polyline points="${pts.map((p,i)=>`${x(i)},${y(p.value)}`).join(' ')}" fill="none" stroke="#3b82f6" stroke-width="3"/>`;
      pts.forEach((p,i)=>{svg+=`<g><title>${esc(p.label)}: ${esc(fmt(p.value))} ${esc(c.unit)}</title><circle cx="${x(i)}" cy="${y(p.value)}" r="4" fill="#3b82f6"/><text transform="translate(${x(i)},280) rotate(30)" font-size="10" fill="currentColor">${esc(p.label.slice(0,15))}</text></g>`;});svg+='</svg>';
    }
    $('chart').innerHTML=svg;
    $('chart-table').innerHTML='<thead><tr><th>Categoría</th><th>Valor '+esc(c.unit)+'</th><th>Origen de los datos</th></tr></thead><tbody>'+pts.map(p=>`<tr><td>${esc(p.label)}</td><td class="numeric">${esc(fmt(p.value))}</td><td>${esc(p.rows.join('; '))}</td></tr>`).join('')+'</tbody>';
  }
  function renderTable() {
    const t=report.tables[report.settings.table], start=page*20, rows=t.rows.slice(start,start+20);
    $('data-table').innerHTML='<thead><tr><th>'+ (t.pages ? 'Origen' : 'Fila') +'</th>'+t.headers.map(h=>`<th>${esc(h)}</th>`).join('')+'</tr></thead><tbody>'+rows.map((r,i)=>`<tr class="${r.some(c=>/^(total|subtotal)(\s|:|$)/i.test(c.text))?'total-row':''}"><td>${esc(t.source_rows[start+i])}</td>${r.map(c=>`<td class="${c.number!==null?'numeric':''}">${esc(c.text)}</td>`).join('')}</tr>`).join('')+'</tbody>';
    $('row-count').textContent=`${fmt(t.rows.length)} filas · ${t.headers.length} columnas`;
    $('page-label').textContent=`${start+1}–${Math.min(start+20,t.rows.length)} de ${fmt(t.rows.length)}`;
    $('prev-page').disabled=page===0; $('next-page').disabled=start+20>=t.rows.length;
  }
  $('archivo').addEventListener('change',()=>{if($('archivo').files.length) $('doc-select').value='';});
  $('doc-select').addEventListener('change',()=>{if($('doc-select').value) $('archivo').value='';});
  $('report-form').addEventListener('submit',async e=>{
    e.preventDefault(); if(busy) return;
    if(!$('archivo').files.length && !$('doc-select').value) {status('Carga un archivo o selecciona un documento disponible.','error');return;}
    if($('archivo').files[0]?.size>20*1024*1024){status('El archivo supera 20 MB. Divide el documento.','error');return;}
    const fd=new FormData(e.target);fd.set('usar_ia',$('usar-ia').checked?'true':'false');fd.set('accion','generar');
    setBusy(true);status('Leyendo el documento y preparando el reporte…');
    try{const data=await request(fd);report=data.reporte;render();$('email-status').hidden=true;status('Reporte generado. Revisa la tabla y elige qué valores comparar.','success');$('chart-options').open=false;$('result').scrollIntoView({behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth',block:'start'});}catch(err){status(err.message,'error');}finally{setBusy(false);}
  });
  $('table-select').addEventListener('change',async()=>{
    if(busy || !report)return;setBusy(true);
    try{const data=await request({accion:'configurar',id:report.id,configuracion:{table:Number($('table-select').value)}});report=data.reporte;render();status('Tabla seleccionada.','success');}catch(err){status(err.message,'error');render();}finally{setBusy(false);}
  });
  ['category-select','aggregation-select','unit-select','kind-select'].forEach(id=>$(id).addEventListener('change',changed));
  $('measure-select').addEventListener('change',()=>{units();changed();});
  $('apply-chart').addEventListener('click',async()=>{
    if(busy || !report)return;const unit=$('unit-select').value;
    const settings={table:Number($('table-select').value),category:Number($('category-select').value),measure:Number($('measure-select').value),aggregation:$('aggregation-select').value,kind:$('kind-select').value,unit:unit==='__all__'?null:unit};
    setBusy(true);
    try{const data=await request({accion:'configurar',id:report.id,configuracion:settings});report=data.reporte;render();status('Gráfica actualizada.','success');}catch(err){status(err.message,'error');}finally{setBusy(false);}
  });
  $('prev-page').addEventListener('click',()=>{page--;renderTable();});$('next-page').addEventListener('click',()=>{page++;renderTable();});
  $('send-report').addEventListener('click',async()=>{
    if(busy || pending || !report)return;const dest=$('recipients').value.trim();const box=$('email-status');box.hidden=false;box.className='email-status';
    if(!dest){box.textContent='Escribe al menos un destinatario.';return;}
    setBusy(true);box.textContent='Enviando el PDF a través de n8n…';
    try{const data=await request({accion:'enviar',id:report.id,destinatarios:dest});box.textContent=data.mensaje;box.className='email-status success';}catch(err){box.textContent=err.message;box.className='email-status error';}finally{setBusy(false);}
  });
})();
