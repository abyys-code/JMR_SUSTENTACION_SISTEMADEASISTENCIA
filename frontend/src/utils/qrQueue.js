// Abi, importante: guardar antes de enviar conserva la operación y la captura entre reintentos y recargas.
export class QrQueue {
  constructor(userId,storage=localStorage){
    this.storage=storage;this.key=`sigae:qr-queue:v1:${userId}`;
    const raw=storage.getItem(this.key);this.entries=raw?JSON.parse(raw):[];
    if(!Array.isArray(this.entries)||this.entries.some(e=>!e||typeof e.value!=='string'||typeof e.id!=='string'||typeof e.captured!=='string'))throw new Error('No se pudo recuperar la cola QR. Conserva este navegador y solicita revisión.');
  }
  commit(entries){this.storage.setItem(this.key,JSON.stringify(entries));this.entries=entries;}
  add(value,source,captured){
    if(this.entries.some(e=>e.value===value&&e.source===source&&!e.error))return false;
    if(this.entries.length>=100){const error=new Error('Hay 100 lecturas pendientes. Sincroniza o revisa las incidencias antes de continuar.');error.code='QUEUE_FULL';throw error;}
    const entry={id:crypto.randomUUID(),value,source,captured,attempts:0,next:0,error:null};
    this.commit([...this.entries,entry]);return true;
  }
  update(id,patch){this.commit(this.entries.map(e=>e.id===id?{...e,...patch}:e));}
  remove(id){this.commit(this.entries.filter(e=>e.id!==id));}
  next(now=Date.now()){return this.entries.find(e=>!e.error&&e.next<=now);}
}
