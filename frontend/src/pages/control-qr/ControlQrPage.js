import { QrQueue } from '../../utils/qrQueue.js';
import { QrClock } from '../../utils/qrClock.js';
import { enableAttendanceSound,playAttendanceSound,stopAttendanceSound,attendanceAudioState,observeAttendanceAudio } from '../../utils/attendanceSound.js';
import { formatearFecha } from '../../utils/formatDate.js';
import { institutionLogo } from '../../utils/institution.js';
import { qrService } from '../../services/qrService.js';
import { authService } from '../../services/authService.js';
import { escapeHtml as esc } from '../../utils/escapeHtml.js';

export async function renderControlQrPage(){
  await authService.station();
  const user=authService.getCurrentUser(),page=document.createElement('main');page.className='qr-workspace min-h-dvh bg-[#f5f6fa] p-3 sm:p-4';
  let disposed=false,running=false,controls=null,starting=false,processing=false,status=null,statusVersion=0,cameraVersion=0,recentToken='',recentAt=0,sessionDisabled=false,searchVersion=0,offline=false;let queue=null,storageError='';try{queue=new QrQueue(user.id);}catch(error){storageError=error.message;}
  let releaseStation=null;
  if(navigator.locks)await new Promise(resolve=>{
    navigator.locks.request(`sigae:qr-station:${user.id}`,{ifAvailable:true},async lock=>{
      if(!lock){storageError='El escáner ya está abierto en otra pestaña de este navegador. Continúa en esa pestaña para conservar su cola.';resolve();return;}
      await new Promise(release=>{releaseStation=release;resolve();});
    }).catch(error=>{storageError=error.message;resolve();});
  });
  const svg=paths=>`<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;
  const speaker=muted=>svg('<path d="M11 5 6 9H3v6h3l5 4z"/>'+(muted?'<path d="m16 9 5 6m0-6-5 6"/>':'<path d="M15 8a6 6 0 0 1 0 8m3-11a10 10 0 0 1 0 14"/>'));
  page.innerHTML=`<header class="qr-header flex flex-wrap justify-between gap-3 items-center max-w-7xl mx-auto pb-4"><div class="flex items-center gap-3">${institutionLogo('institution-logo sidebar-logo')}<div><b class="text-lg">Control de ingreso</b><p class="text-xs text-slate-500 mt-1">I. E. Juan María Rejas · 42036</p></div></div><div class="qr-header-actions flex gap-2 items-center"><button id="qr-audio" type="button" class="student-secondary qr-icon" aria-label="Activar sonido" title="Activar sonido" aria-pressed="false">${speaker(true)}</button><button id="qr-incidents-toggle" type="button" class="student-secondary qr-icon relative" aria-label="Incidencias: 0" title="Incidencias" aria-haspopup="dialog" aria-expanded="false" aria-controls="qr-drawer">${svg('<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-11 12a2 2 0 0 0 4 0"/>')}<span id="qr-incidents-count" hidden class="qr-badge"></span></button><a class="student-secondary" href="#/dashboard">Volver al panel</a></div></header>
  <div class="qr-grid max-w-7xl mx-auto grid md:grid-cols-[1fr_1fr] gap-4">
    <section class="rounded-2xl bg-white border border-slate-200 p-4 flex flex-col items-center"><h1 class="text-xl font-semibold">Escanea el código QR</h1><p class="text-sm text-slate-500 mt-2">Acerca el código a la cámara o utiliza el lector USB.</p><div class="relative w-full qr-camera-frame max-w-64 aspect-square mt-3 bg-navy rounded-2xl overflow-hidden"><video id="qr-video" playsinline muted class="w-full h-full object-cover" aria-label="Cámara de lectura QR"></video><div class="absolute inset-6 rounded-xl border-2 border-white/50 pointer-events-none"></div><div id="qr-camera-hint" class="absolute inset-8 flex items-center justify-center text-center text-sm text-white/70 pointer-events-none">Inicia la cámara para leer un código</div></div><p id="qr-control-state" class="text-xs text-slate-500 mt-3">Cámara detenida</p><div class="flex gap-3 mt-4"><button id="qr-start" class="student-primary">Iniciar cámara</button><button id="qr-stop" class="student-secondary" disabled>Detener cámara</button></div><p id="qr-camera-error" role="alert" class="text-sm text-rose-700 mt-3 text-center max-w-md"></p><form id="qr-reader" class="w-full mt-4"><label for="qr-token" class="block text-sm font-medium mb-2">QR, DNI, nombres o apellidos</label><div class="flex gap-2"><input id="qr-token" name="token" type="text" maxlength="256" autocomplete="off" autocapitalize="off" spellcheck="false" required placeholder="Escanea o escribe para buscar" class="form-input min-w-0 flex-1"><button class="student-primary">Continuar</button></div></form><div id="qr-search-results" class="w-full space-y-2 mt-3" role="status" aria-live="polite"></div></section>
    <aside class="flex flex-col gap-5"><div class="rounded-2xl bg-navy text-white p-6"><p class="text-xs text-slate-300">Hora de la institución · Lima</p><p id="qr-server-time" class="text-3xl font-semibold tabular-nums mt-2" role="timer" aria-live="off"></p><p id="qr-date" class="text-sm text-slate-300 mt-2"></p></div><p id="qr-day" hidden role="status" class="text-sm rounded-xl bg-blue-50 text-blue-900 px-4 py-3">Consultando jornada…</p><div id="qr-stats" class="grid grid-cols-3 gap-3"></div><section id="qr-result" role="status" aria-live="polite" aria-atomic="true" class="bg-white rounded-2xl border border-slate-200 p-6 min-h-40 flex flex-col items-center justify-center text-center"><p class="text-sm text-slate-500">Listo para leer un código</p></section><p id="qr-queue" hidden role="status" class="text-xs text-slate-600"></p></aside></div><dialog id="qr-drawer" class="qr-drawer" aria-labelledby="qr-drawer-title"><div class="flex items-center justify-between gap-3 border-b border-slate-200 p-4"><h2 id="qr-drawer-title" class="font-semibold">Incidencias de lectura</h2><button id="qr-incidents-close" type="button" class="student-secondary" aria-label="Cerrar incidencias">✕</button></div><div id="qr-incidents" class="space-y-3 p-4 overflow-y-auto min-h-0 flex-1"></div></dialog>`;
  const clock=new QrClock();
  const clockWarning='Hora de captura no verificada. Se pausaron las nuevas lecturas; conecta la estación para sincronizar el reloj. Las lecturas pendientes se conservan.';
  function serverNow(){return clock.now();}
  const clockFormat=new Intl.DateTimeFormat('es-PE',{timeZone:'America/Lima',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false});
  const dayFormat=new Intl.DateTimeFormat('en-CA',{timeZone:'America/Lima',year:'numeric',month:'2-digit',day:'2-digit'});
  function tick(){const epoch=serverNow();if(epoch===null){page.querySelector('#qr-server-time').textContent='Sincronización requerida';page.querySelector('#qr-day').hidden=false;page.querySelector('#qr-day').textContent=clockWarning;const field=page.querySelector('#qr-token');if(field){field.disabled=true;page.querySelector('#qr-reader button').disabled=true;page.querySelector('#qr-start').disabled=true;if(running)stop();}return;}const now=new Date(epoch);page.querySelector('#qr-server-time').textContent=clockFormat.format(now);const parts=Object.fromEntries(dayFormat.formatToParts(now).map(p=>[p.type,p.value]));page.querySelector('#qr-date').textContent=formatearFecha(`${parts.year}-${parts.month}-${parts.day}`);}
  tick();const clockTimer=setInterval(tick,1000);
  const video=page.querySelector('video'),input=page.querySelector('#qr-token'),result=page.querySelector('#qr-result');
  let inputVersion=0,audioEnabled=true,lastError='',lastErrorAt=0;
  const attempts=new Map();
  input.addEventListener('input',()=>{inputVersion++;searchVersion++;searchResults.replaceChildren();});
  const audioButton=page.querySelector('#qr-audio');
  function updateAudio(){const audio=attendanceAudioState(),active=audioEnabled&&audio.state==='running';audioButton.innerHTML=speaker(!active);audioButton.setAttribute('aria-pressed',String(active));const label=active?'Silenciar sonido':!audioEnabled?'Activar sonido':audio.error?'Activar sonido: '+audio.error:'Activar sonido (requiere interacción)';audioButton.setAttribute('aria-label',label);audioButton.title=label;}
  const unobserveAudio=observeAttendanceAudio(updateAudio);
  function activateAudio(){if(audioEnabled)enableAttendanceSound();}
  function tone(state){if(audioEnabled)playAttendanceSound(state,()=>audioEnabled&&!disposed);}
  audioButton.onclick=()=>{audioEnabled=!(audioEnabled&&attendanceAudioState().state==='running');if(audioEnabled)enableAttendanceSound();else stopAttendanceSound();updateAudio();};
  const unlockAudio=event=>{if(event.isTrusted&&!event.target.closest?.('#qr-audio')&&page.contains(event.target)&&audioEnabled&&attendanceAudioState().state!=='running')activateAudio();};
  page.addEventListener('pointerdown',unlockAudio);page.addEventListener('keydown',unlockAudio);updateAudio();
  const drawer=page.querySelector('#qr-drawer'),bell=page.querySelector('#qr-incidents-toggle');
  bell.onclick=()=>{drawer.showModal();bell.setAttribute('aria-expanded','true');};
  page.querySelector('#qr-incidents-close').onclick=()=>drawer.close();
  drawer.addEventListener('close',()=>{bell.setAttribute('aria-expanded','false');if(!disposed&&bell.isConnected)bell.focus({preventScroll:true});});
  drawer.addEventListener('click',event=>{if(event.target!==drawer)return;const r=drawer.getBoundingClientRect();if(event.clientX<r.left||event.clientX>r.right||event.clientY<r.top||event.clientY>r.bottom)drawer.close();});

  function showError(message,terminal=true,uniqueAttempt=false){result.dataset.outcome=terminal?'error':'pending';result.textContent=(terminal?'⚠ No registrado: ':'Pendiente: ')+message;if(terminal&&(uniqueAttempt||message!==lastError||Date.now()-lastErrorAt>2000)){tone('ERROR');lastError=message;lastErrorAt=Date.now();}}
  function clearAttempt(entry){const attempt=attempts.get(entry.id);if(attempt&&attempt.version===inputVersion&&attempt.text===input.value){input.value='';inputVersion++;searchVersion++;searchResults.replaceChildren();}attempts.delete(entry.id);}
  function stop(){cameraVersion++;running=false;controls?.stop();controls=null;const stream=video.srcObject;if(stream?.getTracks)stream.getTracks().forEach(t=>t.stop());video.srcObject=null;page.querySelector('#qr-camera-hint').classList.remove('hidden');page.querySelector('#qr-stop').disabled=true;page.querySelector('#qr-start').disabled=sessionDisabled||starting||!canCapture();page.querySelector('#qr-control-state').textContent='Cámara detenida';}
  function disableSession(){sessionDisabled=true;statusVersion++;stop();input.disabled=true;page.querySelector('#qr-reader button').disabled=true;}
  function canCapture(){
    const epoch=serverNow();
    if(!queue||storageError||epoch===null||!status||sessionDisabled)return false;
    const now=new Date(epoch),parts=Object.fromEntries(dayFormat.formatToParts(now).map(p=>[p.type,p.value]));
    const today=`${parts.year}-${parts.month}-${parts.day}`,hour=clockFormat.format(now);
    return today===status.fecha&&(status.niveles||[]).some(n=>n.control_ingreso&&n.horario&&hour>=n.horario.hora_entrada&&hour<n.horario.hora_cierre_asistencia&&(offline||n.habilitado));
  }
  function queueStatus(){
    if(storageError){page.querySelector('#qr-queue').hidden=false;page.querySelector('#qr-queue').textContent=storageError;return;}
    const entries=queue.entries,errors=entries.filter(e=>e.error);
    const badge=page.querySelector('#qr-incidents-count');badge.textContent=String(errors.length);badge.hidden=errors.length===0;bell.setAttribute('aria-label',`Incidencias: ${errors.length}`);page.querySelector('#qr-queue').hidden=entries.length===0&&!offline;
    page.querySelector('#qr-queue').textContent=`${entries.length-errors.length} lecturas pendientes · ${errors.length} incidencias${offline?' · Sin conexión: se conserva la captura':''}`;
    page.querySelector('#qr-incidents').innerHTML=errors.length?errors.map(e=>`<article class="rounded-lg bg-amber-50 p-3 text-sm"><p>Captura: ${esc(new Date(e.captured).toLocaleString('es-PE',{timeZone:'America/Lima'}))}</p><p class="mt-1 break-words">${esc(e.error)}</p><button class="student-secondary min-h-11 mt-2" data-dismiss="${esc(e.id)}">Retirar incidencia revisada</button></article>`).join(''):'<p class="text-sm text-slate-500">No hay incidencias pendientes.</p>';
  }
  async function refresh(){
    if(sessionDisabled||disposed)return;const version=++statusVersion;
    try{
      const started=performance.now();const data=await qrService.status();if(disposed||version!==statusVersion)return;
      status=data;offline=false;const serverTime=data.servidor_epoch_ms??Date.parse(`${data.fecha}T${data.hora_servidor}-05:00`);
      clock.sync(serverTime,started);tick();
      page.querySelector('#qr-day').hidden=!!data.habilitado;page.querySelector('#qr-day').textContent=data.habilitado?'':data.aviso||'El ingreso no está habilitado. Revisa la jornada.';
      if(!clock.ready){page.querySelector('#qr-day').hidden=false;page.querySelector('#qr-day').textContent=clockWarning;}
      input.disabled=!canCapture();page.querySelector('#qr-reader button').disabled=input.disabled;page.querySelector('#qr-start').disabled=starting||running||!canCapture();
      if(!canCapture())stop();
      queueStatus();process();
    }catch(error){if(!disposed&&version===statusVersion){
      if(error.status===401||error.status===403){disableSession();return;}
      offline=true;page.querySelector('#qr-day').hidden=false;page.querySelector('#qr-day').textContent='Conexión interrumpida. Las lecturas capturadas se sincronizarán al recuperarse la red; ventana máxima de cinco minutos.';
      if(serverNow()===null)page.querySelector('#qr-day').textContent=clockWarning;
      input.disabled=!canCapture();page.querySelector('#qr-reader button').disabled=input.disabled;page.querySelector('#qr-start').disabled=running||starting||!canCapture();queueStatus();
    }}
  }
  let statsRefreshing=false,statsAgain=false,statsData=null;
  function renderStats(stale=false){
    const box=page.querySelector('#qr-stats'),s=statsData?.disponible?statsData.resumen:null;
    box.setAttribute('aria-label','Estadísticas de Secundaria');box.dataset.stale=String(stale);
    box.title=stale?'No se pudieron actualizar las estadísticas. Se conservan los últimos valores recibidos.':'Asistencia de Secundaria durante la jornada';
    box.innerHTML=[['Registros de asistencia',s?`${s.registros} / ${s.total}`:'—'],['Presentes',s?s.presentes:'—'],['Tardanzas',s?s.tardanzas:'—']].map(([label,value],i)=>`<div class="min-w-0 rounded-xl bg-white border border-slate-200 p-3"><p class="text-[11px] text-slate-500 break-words">${label}</p><p class="text-xl font-bold mt-2 break-words">${esc(value)}</p>${i===0?`<p class="text-[11px] text-slate-500 mt-1 break-words">Pendientes de registro: ${s?s.pendientes:'—'}${stale?' · Sin actualizar':''}</p>`:''}</div>`).join('');
  }
  async function refreshStats(force=false){
    if(disposed||sessionDisabled)return;
    if(statsRefreshing){if(force)statsAgain=true;return;}
    statsRefreshing=true;
    try{const data=await qrService.statistics();if(!disposed){statsData=data;renderStats();}}
    catch{if(!disposed)renderStats(true);}
    finally{statsRefreshing=false;if(statsAgain&&!disposed){statsAgain=false;refreshStats();}}
  }
  renderStats();
  async function process(){
    if(processing||disposed||sessionDisabled||storageError||!queue||!navigator.onLine)return;
    const entry=queue.next();if(!entry)return;processing=true;
    try{
      const data=await(entry.source==='manual'?qrService.manual(entry.value):qrService.scan(entry.value,{operacion_id:entry.id,capturado_en:entry.captured}));
      // Quitar de forma persistente antes del sonido; cada confirmación se muestra una vez en este dispositivo.
      queue.remove(entry.id);if(disposed)return;offline=false;
      refreshStats(true);
      tone(data.duplicado?'ERROR':data.estado);
      clearAttempt(entry);result.dataset.outcome=data.duplicado?'duplicate':'success';
      const color=data.duplicado?'text-amber-700':data.estado==='TARDANZA'?'text-amber-800':'text-emerald-700';
      result.innerHTML=`<span class="text-3xl ${color}" aria-hidden="true">${data.duplicado?'↻':'✓'}</span><p class="text-xs tracking-widest text-slate-500 mt-3">${data.duplicado?'YA REGISTRADO':'INGRESO CONFIRMADO'}</p><h2 class="font-semibold text-xl mt-3 break-words">${esc(data.estudiante.nombre)}</h2><p class="text-sm text-slate-500 mt-2">${esc(data.estudiante.grado)} · Sección ${esc(data.estudiante.seccion)}</p><div class="grid grid-cols-2 gap-5 border-t border-slate-200 w-full mt-5 pt-4 text-sm"><p>Hora de ingreso<b class="block mt-1">${esc(data.hora_ingreso?.slice(11)||'Sin hora de ingreso')}</b></p><p>Estado<b class="block mt-1 ${color}">${esc(data.estado)}</b></p></div>`;
    }catch(error){
      if(!disposed){
        showError(error.message,!error.retryable&&error.status!==419,true);
        try{
          if(error.status===401||error.status===403){disableSession();}
          else if(error.status===419){await authService.restore();queue.update(entry.id,{next:Date.now()+1000});}
          else if(error.retryable){offline=true;queue.update(entry.id,{attempts:entry.attempts+1,next:Date.now()+Math.min(30000,1000*2**Math.min(entry.attempts,5))});}
          else queue.update(entry.id,{error:error.message});
        }catch(storageFailure){storageError=storageFailure.message;stop();}
      }
    }finally{processing=false;if(!disposed){queueStatus();focusReader();}}
  }
  function submit(token,source){
    if(disposed||sessionDisabled||!canCapture())return;
    const epoch=serverNow();if(epoch===null){tick();return;}
    const captured=new Date(Math.floor(epoch)).toISOString(),value=token.trim();if(!value)return;
    if(source==='camera'&&!running)return;
    if(source!=='manual'&&!/^SIGACE1\.[a-f0-9]{64}$/.test(value)){showError('Código QR inválido. Utiliza un código emitido por el sistema.');return;}
    if(value===recentToken&&Date.now()-recentAt<2000)return;recentToken=value;recentAt=Date.now();
    try{const added=queue.add(value,source==='manual'?'manual':'qr',captured);if(added&&source!=='camera')attempts.set(queue.entries.at(-1).id,{text:input.value,version:inputVersion});queueStatus();process();}
    catch(error){if(error.code!=='QUEUE_FULL')storageError=error.message;stop();showError('No se guardó la lectura: '+error.message);queueStatus();}
  }
  async function start(){activateAudio();if(starting||running||disposed||sessionDisabled||!canCapture())return;const currentCamera=++cameraVersion;starting=true;page.querySelector('#qr-start').disabled=true;page.querySelector('#qr-camera-error').textContent='';try{if(!navigator.mediaDevices?.getUserMedia)throw new Error('La cámara requiere HTTPS o localhost y un navegador compatible. Puedes utilizar el lector físico.');const {BrowserQRCodeReader}=await import('@zxing/browser');if(disposed||currentCamera!==cameraVersion||!canCapture())return;const reader=new BrowserQRCodeReader(undefined,{delayBetweenScanAttempts:150,delayBetweenScanSuccess:750});const control=await reader.decodeFromConstraints({video:{facingMode:{ideal:'environment'}},audio:false},video,(decoded)=>{if(decoded)submit(decoded.getText(),'camera');});if(disposed||currentCamera!==cameraVersion||!canCapture()){control.stop();video.srcObject?.getTracks().forEach(t=>t.stop());return;}controls=control;running=true;page.querySelector('#qr-camera-hint').classList.add('hidden');page.querySelector('#qr-stop').disabled=false;page.querySelector('#qr-control-state').textContent='Cámara activa';focusReader();}catch(e){if(!disposed){stop();page.querySelector('#qr-camera-error').textContent=e.name==='NotAllowedError'?'No se autorizó la cámara. Revisa los permisos del navegador o utiliza el lector USB.':e.name==='NotFoundError'?'No se encontró una cámara. Puedes utilizar un lector físico en modo teclado.':e.message||'No se pudo iniciar la cámara.';}}finally{starting=false;if(!disposed)page.querySelector('#qr-start').disabled=running||!canCapture();}}
  function focusReader(){if(page.isConnected&&!disposed&&!sessionDisabled&&!input.disabled&&!document.hidden&&!drawer.open&&!document.activeElement?.closest?.('button,a,input,textarea,select,[contenteditable="true"]'))input.focus({preventScroll:true});}
  const searchResults=page.querySelector('#qr-search-results');
  async function identify(){
    activateAudio();const value=input.value.trim();if(!value)return;
    if(/^SIGACE1\.[a-f0-9]{64}$/.test(value)||value.startsWith('SIGACE1')){submit(value,'reader');return;}
    if(!canCapture()||offline){showError('La búsqueda requiere conexión y una jornada habilitada.');return;}
    if(value.length<2||value.length>100){showError('Escribe entre 2 y 100 caracteres para buscar.');return;}
    const version=++searchVersion;searchResults.textContent='Buscando…';
    try{const data=await qrService.search(value);if(disposed||version!==searchVersion)return;
      const items=/^\d{8}$/.test(value)?data.items.filter(s=>s.numero_documento===value):data.items;
      searchResults.innerHTML=items.length?items.map(s=>`<article class="border border-slate-200 rounded-lg p-3"><b class="text-sm">${esc(s.apellidos+', '+s.nombres)}</b><p class="text-xs text-slate-500 mt-1">${esc(s.numero_documento)} · ${esc(s.codigo_estudiante)} · ${esc(s.nivel)} / ${esc(s.grado)} / ${esc(s.seccion)}</p><button type="button" class="student-secondary mt-2" data-student="${s.id}">Registrar ingreso de ${esc(s.nombres)}</button></article>`).join(''):'No se encontraron estudiantes registrados que coincidan.';
      if(data.hay_mas){searchResults.insertAdjacentHTML('beforeend','<p>Hay más coincidencias. Precisa la búsqueda.</p>');if(/^\d{8}$/.test(value))searchResults.querySelectorAll('button').forEach(b=>b.disabled=true);}
    }catch(error){if(!disposed&&version===searchVersion)searchResults.textContent=error.message;}
  }
  searchResults.onclick=e=>{const button=e.target.closest('[data-student]');if(!button)return;if(!canCapture()||sessionDisabled||offline){page.querySelector('#qr-queue').textContent=status?.aviso||'El ingreso no está habilitado. Revisa la jornada.';return;}activateAudio();submit(button.dataset.student,'manual');};
  // Abi, recuerda: el lector USB termina con Enter. Recuperar su primera tecla fuera del campo
  // evita perder lecturas tras tocar controles, sin capturar la búsqueda manual.
  const readerKey=e=>{if(disposed||sessionDisabled||input.disabled||!page.isConnected||e.isComposing||e.ctrlKey||e.metaKey||e.altKey)return;if(e.target===input||e.target?.closest?.('#qr-drawer,#qr-incidents-toggle,#qr-audio')||(e.key===' '&&e.target?.closest?.('button,a')))return;if(e.target?.closest?.('input,textarea,select,[contenteditable="true"]'))return;if(e.key.length===1&&!e.repeat){e.preventDefault();input.focus({preventScroll:true});input.value+=e.key;}};
  document.addEventListener('keydown',readerKey);window.addEventListener('focus',focusReader);page.mount=focusReader;
  page.querySelector('#qr-start').onclick=start;page.querySelector('#qr-stop').onclick=stop;
  page.querySelector('#qr-reader').onsubmit=e=>{e.preventDefault();identify();};
  const hide=()=>{if(document.hidden)stop();else{refresh();refreshStats(true);focusReader();}};document.addEventListener('visibilitychange',hide);window.addEventListener('pagehide',stop);window.addEventListener('sigae:unauthorized',disableSession);
  page.querySelector('#qr-incidents').onclick=event=>{const b=event.target.closest('[data-dismiss]');if(!b)return;if(window.confirm('¿Retirar esta incidencia de la cola? Comprueba primero que fue revisada.')){try{queue.remove(b.dataset.dismiss);queueStatus();}catch(error){showError(error.message,!error.retryable&&error.status!==419);}}};
  const reconnect=()=>{try{if(queue)queue.commit(queue.entries.map(e=>({...e,next:0})));}catch(error){storageError=error.message;}refresh();refreshStats(true);process();};window.addEventListener('online',reconnect);
  const statsTimer=setInterval(()=>{if(!document.hidden)refreshStats();},2000);
  const timer=setInterval(refresh,30000),queueTimer=setInterval(()=>{if(!canCapture()&&running)stop();process();},1000);
  page.dispose=()=>{if(disposed)return;disposed=true;stopAttendanceSound();unobserveAudio();page.removeEventListener('pointerdown',unlockAudio);page.removeEventListener('keydown',unlockAudio);if(drawer.open)drawer.close();statusVersion++;stop();releaseStation?.();clearInterval(timer);clearInterval(clockTimer);clearInterval(queueTimer);clearInterval(statsTimer);window.removeEventListener('online',reconnect);document.removeEventListener('visibilitychange',hide);window.removeEventListener('pagehide',stop);window.removeEventListener('sigae:unauthorized',disableSession);document.removeEventListener('keydown',readerKey);window.removeEventListener('focus',focusReader);input.value='';};
  await refresh();await refreshStats();return page;
}
export default renderControlQrPage;
