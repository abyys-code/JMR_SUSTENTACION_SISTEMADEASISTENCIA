// Compartido por la pantalla y su trabajador en segundo plano. No se guardan credenciales.
let opened;
function database(){
  if(!globalThis.indexedDB)return Promise.reject(new Error('Este navegador no permite guardar asistencias localmente.'));
  return opened??=new Promise((resolve,reject)=>{const r=indexedDB.open('sigae-attendance-v1',1);r.onupgradeneeded=()=>r.result.createObjectStore('records',{keyPath:'key'});r.onsuccess=()=>resolve(r.result);r.onerror=()=>{opened=null;reject(r.error);};});
}
export async function transaction(work){const db=await database();return new Promise((resolve,reject)=>{const tx=db.transaction('records','readwrite'),store=tx.objectStore('records');let result;tx.oncomplete=()=>resolve(result);tx.onerror=tx.onabort=()=>reject(tx.error||new Error('No se pudo guardar en este dispositivo.'));work(store,value=>{result=value;});});}
export function read(key){return transaction((s,done)=>{s.get(key).onsuccess=e=>done(e.target.result?.value);});}
export function write(key,value){return transaction(s=>s.put({key,value}));}
export function records(){return transaction((s,done)=>{s.getAll().onsuccess=e=>done(e.target.result);});}
export const prefix=user=>`user:${user}:`;
export async function enqueue(user,body,api){
  const base=prefix(user);
  await transaction(s=>{for(const entry of body.registros){const key=`${base}job:${body.anio_escolar_id}:${body.seccion_id}:${body.fecha}:${entry.matricula_id}`;s.put({key,value:{id:crypto.randomUUID(),user,api,body:{...body,registros:[entry],offline_docente:true,propietario_id:user},attempts:0,next:0,lease:0,error:null}});}});
}
async function claim(user){return transaction((s,done)=>{s.getAll().onsuccess=e=>{const row=e.target.result.find(r=>r.key.startsWith(prefix(user)+'job:')&&!r.value.error&&r.value.next<=Date.now()&&r.value.lease<=Date.now());if(row){row.value.lease=Date.now()+60000;s.put(row);}done(row);};});}
async function finish(row,patch){return transaction(s=>{s.get(row.key).onsuccess=e=>{const current=e.target.result;if(current?.value.id!==row.value.id)return;if(patch)s.put({key:row.key,value:{...current.value,...patch,lease:0}});else s.delete(row.key);};});}
async function json(url,options={}){
  const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);
  try{const response=await fetch(url,{...options,credentials:'include',cache:'no-store',signal:controller.signal});let payload;try{payload=await response.json();}catch{throw Object.assign(new Error('Respuesta no confirmada; se reintentará.'),{retryable:true});}if(!response.ok||!payload.success)throw Object.assign(new Error(payload.message||'No se pudo sincronizar.'),{status:response.status,retryable:[408,429,500,502,503,504].includes(response.status)});return payload.data;}finally{clearTimeout(timer);}
}
export async function synchronize(user){
  // Una solicitud por estudiante aísla los conflictos sin bloquear a los demás.
  for(let count=0;count<100;count++){
    const row=await claim(user);if(!row)return;
    try{
      const url=new URL(row.value.api);if(url.origin!==globalThis.location.origin)throw new Error('La sincronización requiere la API del mismo origen.');
      const session=await json(new URL('auth/me',url));if(Number(session.user.id)!==Number(user)||session.user.rol!=='DOCENTE'){await finish(row,{next:Date.now()+30000});return;}
      await json(new URL('asistencias',url),{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':session.csrfToken},body:JSON.stringify(row.value.body)});
      await finish(row,null);
    }catch(error){
      if([401,419].includes(error.status)){await finish(row,{next:Date.now()+30000});return;}
      const retry=error.retryable||error instanceof TypeError||error.name==='AbortError',attempts=row.value.attempts+1;
      await finish(row,{attempts,next:Date.now()+Math.min(300000,5000*2**Math.min(attempts,6)),error:retry?null:error.message});
      if(retry)return;
    }
  }
}
