// Las marcas transmitidas permanecen en UTC; un reloj monotónico avanza la referencia de PHP.
export class QrClock {
  constructor({wall=()=>Date.now(),mono=()=>performance.now()}={}){this.wall=wall;this.mono=mono;this.ready=false;}
  sync(epoch,started){
    const now=this.mono();
    if(!Number.isFinite(epoch)||now-started<0||now-started>2000){this.ready=false;return false;}
    this.epoch=epoch;this.start=now;this.wallStart=this.wall();this.ready=true;return true;
  }
  now(){
    if(!this.ready)return null;
    const elapsed=this.mono()-this.start;
    if(elapsed<0||Math.abs((this.wall()-this.wallStart)-elapsed)>=2000){this.ready=false;return null;}
    return this.epoch+elapsed;
  }
}
