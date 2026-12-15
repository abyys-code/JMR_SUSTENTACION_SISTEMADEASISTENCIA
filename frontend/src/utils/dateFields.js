import {fechaISO,formatearFecha} from './formatDate.js';
/** Conserva los campos ISO usados por formularios y servicios; muestra DD/MM/AAAA al usuario. */
export function installDateFields(root=document.body) {
  function enhance(input) {
    if(input.dataset.peruvianDate)return;
    input.dataset.peruvianDate='true';
    const value=Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value');
    const wrapper=document.createElement('span');wrapper.className='peruvian-date';
    const text=document.createElement('input');text.type='text';text.className=input.className;text.placeholder='DD/MM/AAAA';text.inputMode='numeric';text.maxLength=10;
    const picker=document.createElement('input');picker.type='date';picker.dataset.peruvianDate='picker';picker.className='peruvian-date-picker';picker.lang='es-PE';picker.tabIndex=0;
    const originalId=input.id;if(originalId){input.id=originalId+'-iso';text.id=originalId;}
    text.setAttribute('aria-label',input.getAttribute('aria-label')||input.closest('label')?.childNodes[0]?.textContent?.trim()||document.querySelector(`label[for="${originalId}"]`)?.textContent||'Fecha (DD/MM/AAAA)');
    picker.setAttribute('aria-label','Abrir calendario');
    const required=input.required,resetValue=input.defaultValue;input.required=false;
    input.before(wrapper);wrapper.append(text,picker,input);input.type='hidden';
    function validate(){
      const iso=fechaISO(text.value);let error='';
      if(text.value&&!iso)error='Introduce una fecha válida en formato DD/MM/AAAA.';
      else if(iso&&((input.min&&iso<input.min)||(input.max&&iso>input.max)))error=`Selecciona una fecha dentro del periodo permitido${input.min?' desde '+formatearFecha(input.min):''}${input.max?' hasta '+formatearFecha(input.max):''}.`;
      text.setCustomValidity(error);return iso;
    }
    function sync(){text.value=input.value?formatearFecha(input.value):'';picker.value=input.value;text.required=required;text.disabled=input.disabled;text.readOnly=input.readOnly;picker.disabled=input.disabled||input.readOnly;picker.min=input.min;picker.max=input.max;validate();}
    Object.defineProperty(input,'value',{configurable:true,get(){return value.get.call(this);},set(next){value.set.call(this,next);sync();}});
    text.addEventListener('input',()=>{value.set.call(input,validate());picker.value=input.value;input.dispatchEvent(new Event('input',{bubbles:true}));});
    text.addEventListener('change',()=>input.dispatchEvent(new Event('change',{bubbles:true})));
    picker.addEventListener('change',()=>{input.value=picker.value;input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));});
    new MutationObserver(sync).observe(input,{attributes:true,attributeFilter:['min','max','disabled','readonly']});
    input.form?.addEventListener('reset',()=>queueMicrotask(()=>{value.set.call(input,resetValue);sync();}));sync();
  }
  const scan=node=>{if(node.nodeType!==1)return;if(node.matches('input[type="date"]:not([data-peruvian-date])'))enhance(node);node.querySelectorAll('input[type="date"]:not([data-peruvian-date])').forEach(enhance);};
  scan(root);const observer=new MutationObserver(records=>records.forEach(r=>r.addedNodes.forEach(scan)));observer.observe(root,{childList:true,subtree:true});return ()=>observer.disconnect();
}
