function actualizarHerramientasChat(){
 const select=document.getElementById('documento-comparar');
 document.getElementById('comparar-control').hidden=!documentoActual||modoGlobal||!!fotoActual;
 select.disabled=esperando||!!fotoActual||!documentoActual;
 for(const option of select.options)option.disabled=option.value===documentoActual;
 select.value=documentoComparar;
 document.getElementById('usar-web').disabled=esperando;
 document.getElementById('consulta-publica').disabled=esperando||!document.getElementById('usar-web').checked;
 document.getElementById('extension-respuesta').disabled=esperando;
 document.getElementById('badge-vision').style.display=documentoActual||fotoActual?'':'none';
 document.getElementById('tema-web').disabled=esperando||!document.getElementById('usar-web').checked;
 document.getElementById('estado-fuentes').textContent=(documentoComparar?'2 documentos · ':'')+(document.getElementById('usar-web').checked?'Internet disponible':'Sin búsqueda web');
 if(documentoComparar&&!fotoActual){
  document.getElementById('doc-header-name').textContent=documentoActual.replace(/\.txt$/i,'')+' + '+documentoComparar.replace(/\.txt$/i,'');
  document.getElementById('badge-rag').textContent='Comparación de 2 archivos';
  document.getElementById('input-msg').placeholder='Pregunta por relaciones, diferencias o continuidad entre ambos archivos...';
 }else document.getElementById('badge-rag').textContent='Consulta documental';
}
function cambiarComparacionChat(){
 if(esperando)return;
 const value=document.getElementById('documento-comparar').value;
 documentoComparar=value&&value!==documentoActual?value:'';
 historial=[];convActualId=null;
 document.getElementById('messages').innerHTML='';
 document.getElementById('doc-header-name').textContent=documentoActual.replace(/\.txt$/i,'');
 agregarMensaje('ai',documentoComparar?'Consultaré **ambos documentos y sus imágenes originales** en cada pregunta. Distinguiré lo confirmado, las relaciones probables y lo que falte por verificar.':'Consultaré el documento principal.');
 if(documentoComparar&&!document.getElementById('input-msg').value.trim())document.getElementById('input-msg').value='¿Qué relación hay entre estos dos diagramas? Distingue las conexiones documentadas de las inferencias.';
 actualizarEntradaChat();
}
document.getElementById('documento-comparar').addEventListener('change',cambiarComparacionChat);
document.getElementById('usar-web').addEventListener('change',actualizarHerramientasChat);
actualizarHerramientasChat();

function restablecerBusquedaPublicaChat(){
 document.getElementById('consulta-publica').value='';
 document.getElementById('extension-respuesta').value='auto';
}
function agregarEstadoWebChat(bubble,data){
 if(typeof data.web_aviso==='string'&&data.web_aviso){
  const aviso=document.createElement('div');aviso.className='web-notice';aviso.setAttribute('role','status');aviso.textContent=data.web_aviso;bubble.appendChild(aviso);
 }
 if(data.web_usada&&typeof data.consulta_publica==='string'){
  const detalle=document.createElement('details');detalle.className='public-query-used';
  const titulo=document.createElement('summary');titulo.textContent='Búsqueda pública realizada';
  const consulta=document.createElement('p');consulta.textContent=data.consulta_publica;detalle.append(titulo,consulta);bubble.appendChild(detalle);
 }
}
