const sources={
  PRESENTE:new URL('../assets/audio/presente_registro.mp3',import.meta.url).href,
  TARDANZA:new URL('../assets/audio/tardanza_registro.mp3',import.meta.url).href,
  ERROR:new URL('../assets/audio/error_registro.mp3',import.meta.url).href,
};
let clips=null,state='idle',lastError='',unlocking=null,active=null,timer=null,generation=0;
const listeners=new Set();
export const attendanceAudioState=()=>({state,error:lastError});
const notify=()=>{for(const listener of listeners)listener(attendanceAudioState());};
export function observeAttendanceAudio(listener){listeners.add(listener);return ()=>listeners.delete(listener);}
export function stopAttendanceSound(){
  generation++;clearTimeout(timer);timer=null;
  if(active){active.pause();active.currentTime=0;active=null;}
}
function failed(error){stopAttendanceSound();state='blocked';lastError=error?.message||'El navegador no permitió reproducir el audio. Activa el sonido nuevamente.';notify();}
export function enableAttendanceSound(){
  if(state==='running')return Promise.resolve();
  if(unlocking)return unlocking;
  try{
    if(!clips)clips=Object.fromEntries(Object.entries(sources).map(([key,url])=>{
      const audio=new window.Audio(url);audio.preload='auto';
      audio.addEventListener('ended',()=>{if(active===audio){clearTimeout(timer);active=null;}});
      audio.addEventListener('timeupdate',()=>{if(active===audio&&audio.currentTime>=3)stopAttendanceSound();});
      audio.addEventListener('error',()=>failed(new Error('No se pudo cargar el archivo de audio. Activa el sonido para reintentar.')));
      return [key,audio];
    }));
    state='activating';lastError='';
    // Desde una acción del usuario, preparar en silencio los elementos de audio.
    const attempts=Object.values(clips).map(audio=>{audio.muted=true;return Promise.resolve(audio.play()).finally(()=>{audio.pause();audio.currentTime=0;audio.muted=false;});});
    unlocking=Promise.all(attempts).then(()=>{state='running';notify();}).catch(failed).finally(()=>{unlocking=null;});
    notify();return unlocking;
  }catch(error){failed(error);return Promise.resolve();}
}
export async function playAttendanceSound(result,allowed=()=>true){
  const requested=generation;
  if(unlocking)await unlocking;
  if(requested!==generation||!allowed()||state!=='running'||!clips?.[result])return;
  stopAttendanceSound();const current=generation,audio=clips[result];active=audio;
  try{
    audio.currentTime=0;
    await audio.play();
    if(current!==generation||!allowed()){if(active===audio)stopAttendanceSound();return;}
    timer=setTimeout(()=>{if(active===audio)stopAttendanceSound();},3000);
  }catch(error){if(current===generation)failed(error);}
}
