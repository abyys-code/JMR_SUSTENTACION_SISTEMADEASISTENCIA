// Mostrar los avisos en su espacio existente, sin superponer ni duplicar mensajes.
const active=new WeakMap();
const titles={success:'Correcto',error:'No se pudo completar',warning:'Revisa la información',info:'Información'};
const paths={success:'<path d="m5 12 4 4L19 6"/>',error:'<path d="m8 8 8 8m0-8-8 8"/>',warning:'<path d="m12 3 10 18H2zM12 9v4m0 4h.01"/>',info:'<circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10h.01"/>'};
export function showNotice(target,message,{type='info',duration}={}){
  active.get(target)?.();target.replaceChildren();target.hidden=!message;target.className='sigae-toast';
  target.setAttribute('role',type==='error'?'alert':'status');target.setAttribute('aria-live',type==='error'?'assertive':'polite');target.setAttribute('aria-atomic','true');
  if(!message)return;
  type=Object.hasOwn(titles,type)?type:'info';target.dataset.kind=type;
  const icon=document.createElement('span');icon.className='sigae-toast-icon';icon.innerHTML=`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths[type]}</svg>`;
  const text=document.createElement('span');text.className='sigae-toast-content';const title=document.createElement('strong');title.textContent=titles[type];const body=document.createElement('span');body.textContent=message;text.append(title,body);
  const close=document.createElement('button');close.type='button';close.className='sigae-toast-close';close.setAttribute('aria-label','Cerrar notificación');close.textContent='×';
  target.append(icon,text,close);let timer,exitTimer,remaining=duration??({success:5000,info:6000}[type]??0),started;
  const pause=()=>{clearTimeout(timer);if(started){remaining=Math.max(0,remaining-(Date.now()-started));started=0;}};
  const dismiss=()=>{pause();target.classList.add('is-leaving');exitTimer=setTimeout(()=>{target.hidden=true;},160);};
  const resume=()=>{if(started)return;if(remaining>0&&!target.matches(':hover')&&!target.contains(document.activeElement)){started=Date.now();timer=setTimeout(dismiss,remaining);}};
  close.onclick=dismiss;target.onpointerenter=pause;target.onpointerleave=resume;target.onfocusin=pause;target.onfocusout=resume;
  active.set(target,()=>{clearTimeout(timer);clearTimeout(exitTimer);target.onpointerenter=target.onpointerleave=target.onfocusin=target.onfocusout=null;});resume();
}
