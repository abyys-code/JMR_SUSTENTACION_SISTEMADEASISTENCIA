// Conservar las medidas OOXML: twips / 20 = puntos; QR de 1440000 EMU = 40 mm.
export async function buildQrDocument(students){
  const {jsPDF}=await import('jspdf');
  return composeQrPdf(students,jsPDF).output('blob');
}

export function composeQrPdf(students,jsPDF){
  if(!students.length)throw new Error('No hay códigos QR disponibles para descargar.');
  const pdf=new jsPDF({unit:'pt',format:[11906/20,16838/20],orientation:'portrait',compress:true});
  const clean=value=>{
    const text=String(value).normalize('NFC').replace(/[\x00-\x1f\x7f]/g,' ');
    if(/[^\x20-\x7e\xa0-\xff]/u.test(text))throw new Error('Un nombre contiene caracteres no compatibles con la fuente del PDF.');
    return text;
  };
  function text(value,x,y,size=10,style='normal',width=160){
    pdf.setFont('helvetica',style);pdf.setFontSize(size);
    const normalized=clean(value);
    const lines=pdf.splitTextToSize(normalized,width);
    pdf.text(lines,x,y,{align:'center',lineHeightFactor:1.15});return lines.length*size*1.15;
  }
  const ordered=[...students].sort((a,b)=>String(a.anio).localeCompare(String(b.anio),'es',{numeric:true})||String(a.nivel).localeCompare(String(b.nivel),'es')||String(a.grado).localeCompare(String(b.grado),'es',{numeric:true})||String(a.seccion).localeCompare(String(b.seccion),'es')||a.name.localeCompare(b.name,'es'));
  const pages=[];
  for(const item of ordered){const key=[item.anio,item.nivel,item.grado,item.seccion].join(' · ');let page=pages.at(-1);if(!page||page.key!==key||page.items.length===12){page={key,items:[]};pages.push(page);}page.items.push(item);}
  for(const [index,page]of pages.entries()){
    if(index)pdf.addPage();
    text(page.key,297.65,46,11,'bold',527);text('I. E. Juan María Rejas · 42036',297.65,63,11,'bold',527);
    let top=75;
    for(let start=0;start<page.items.length;start+=3){
      const row=page.items.slice(start,start+3);let height=155;
      // Medir el ajuste antes de dibujar para que un nombre largo no invada la siguiente fila.
      pdf.setFont('helvetica','normal');pdf.setFontSize(10);
      for(const item of row){const nameHeight=pdf.splitTextToSize(clean(item.name),160).length*11.5;pdf.setFontSize(8);const keyHeight=pdf.splitTextToSize(clean(page.key),160).length*9.2;pdf.setFontSize(10);height=Math.max(height,113.386+nameHeight+keyHeight+18);}
      if(top+height>807.9)throw new Error('El contenido de una tarjeta excede el espacio de la página. No se descargó un PDF recortado.');
      for(const [col,item]of row.entries()){
        pdf.setFontSize(10);const nh=pdf.splitTextToSize(clean(item.name),160).length*11.5;pdf.setFontSize(8);const kh=pdf.splitTextToSize(clean(page.key),160).length*9.2;
        const center=34+col*175+87.5;const contentY=top+(height-(113.386+nh+kh+18))/2;
        pdf.addImage(item.png,'PNG',center-56.693,contentY,113.386,113.386,undefined,'MEDIUM');
        const nameHeight=text(item.name,center,contentY+129.386,10);
        text(page.key,center,contentY+129.386+nameHeight+8,8);
      }
      pdf.setDrawColor(203,213,225);pdf.setLineWidth(.5);pdf.setLineDashPattern([2,2],0);
      for(const x of [209,384])pdf.line(x,top,x,top+height);
      if(start+3<page.items.length)pdf.line(34,top+height,559,top+height);
      top+=height;
    }
  }
  return pdf;
}
export function downloadDocument(blob){const url=URL.createObjectURL(blob),link=document.createElement('a');link.href=url;link.download='QR-estudiantes-activos.pdf';link.click();setTimeout(()=>URL.revokeObjectURL(url),30000);}

