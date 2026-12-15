<?php
namespace App\Services;

/** Tablas PDF con texto WinAnsi y bordes vectoriales, sin un servicio externo de generación. */
class ReportPdf
{
    private array $pages=[];
    private string $content='';
    private float $height=842;
    private float $width=595;
    private float $y=0;
    private function text(float $x,float $y,string $text,int $size=10,bool $bold=false):void
    {
        $text=iconv('UTF-8','Windows-1252//TRANSLIT',$text);$text=str_replace(['\\','(',')',"\r","\n"],['\\\\','\\(','\\)',' ',' '],$text);
        $this->content.='BT /'.($bold?'F2':'F1')." $size Tf 0.08 0.12 0.18 rg 1 0 0 1 $x ".($this->height-$y)." Tm ($text) Tj ET\n";
    }
    private function page(array $r,string $title,string $scope=''):void
    {
        if($this->content!=='')$this->pages[]=$this->content;$this->content='';
        $this->text(24,30,$r['institucion'],16,true);$this->text(24,52,$title,12,true);
        $this->text(24,70,'Periodo: '.date('d/m/Y',strtotime($r['filtros']['fecha_inicio'])).' al '.date('d/m/Y',strtotime($r['filtros']['fecha_fin'])).' | Año '.$r['anio']['anio'],9);
        $this->text(24,86,$scope,9);$this->y=104;
    }
    private function row(array $values,array $widths,bool $header=false,array $shaded=[]):void
    {
        $x=24;$height=24;
        $lines=[];foreach($values as $i=>$value){$limit=max(2,(int)floor(($widths[$i]-8)/4.1));$lines[$i]=explode("\n",wordwrap((string)$value,$limit,"\n",true));$height=max($height,count($lines[$i])*10+8);}
        foreach($values as $i=>$value){$w=$widths[$i];$fill=$header?'0.0 0.67 0.6':(!empty($shaded[$i])?'0.90 0.92 0.94':'1 1 1');$this->content.="$fill rg 0.75 0.79 0.82 RG 0.4 w $x ".($this->height-$this->y-$height)." $w $height re B\n";foreach($lines[$i] as $j=>$line)$this->text($x+4,$this->y+13+$j*10,$line,8,$header);$x+=$w;}
        $this->y+=$height;
    }
    public function build(array $r):string
    {
        $this->pages=[];$this->content='';
        if(($r['vista']??'general')==='general'){
            $this->width=595;$this->height=842;$widths=[197,65,65,65,65,90];
            foreach($r['niveles'] as $level){
                $scope='Nivel: '.$level['nivel'].' | Estudiantes matriculados: '.$level['estudiantes'];$this->page($r,'REPORTE CONSOLIDADO DE ASISTENCIA',$scope);
                $headers=['Aula','Presentes','Faltas','Tardanzas','Justificados','Total registros'];$this->row($headers,$widths,true);
                foreach($r['grupos'] as $g){if($g['nivel']!==$level['nivel'])continue;if($this->y>735){$this->page($r,'REPORTE CONSOLIDADO DE ASISTENCIA',$scope);$this->row($headers,$widths,true);}$this->row([$g['grado'].' '.$g['seccion'],$g['estados']['PRESENTE'],$g['estados']['FALTA'],$g['estados']['TARDANZA'],$g['estados']['JUSTIFICADO'],$g['registros']],$widths);}
                if($this->y>735)$this->page($r,'REPORTE CONSOLIDADO DE ASISTENCIA',$scope);
                $this->row(['TOTAL',$level['estados']['PRESENTE'],$level['estados']['FALTA'],$level['estados']['TARDANZA'],$level['estados']['JUSTIFICADO'],$level['registros']],$widths,true);
                $this->text(24,$this->y+22,'Cada estado se cuenta una vez por estudiante y fecha. Pendiente no equivale a falta.',9);
            }
        }else{
            $this->width=842;$this->height=595;
            foreach($r['matrices'] as $matrix){$scope=$matrix['nivel'].' | '.$matrix['grado'].' | Sección '.$matrix['seccion'].' | '.$matrix['mes'];$dayWidth=(794-250)/count($matrix['fechas']);$widths=[26,224,...array_fill(0,count($matrix['fechas']),$dayWidth)];$header=['#','APELLIDOS Y NOMBRES',...array_map(fn($d)=>substr($d,-2),$matrix['fechas'])];$number=0;
                $this->page($r,'INFORME DETALLADO DE ASISTENCIA',$scope);$this->row($header,$widths,true);
                foreach($matrix['estudiantes'] as $student){if($this->y>490){$this->page($r,'INFORME DETALLADO DE ASISTENCIA',$scope);$this->row($header,$widths,true);}$values=[++$number,$student['nombre'],...array_column($student['celdas'],'simbolo')];$shade=[false,false,...array_column($student['celdas'],'no_lectivo')];$this->row($values,$widths,false,$shade);}
                $summary='. Presente | T Tardanza | F Falta | J Justificado | SC Sin clases | vacío Sin registro';
                $this->text(24,min($this->y+20,550),$summary,8);$this->text(24,min($this->y+34,564),'Totales: '.implode(' | ',array_map(fn($key)=>$key.': '.$matrix['totales'][$key],array_keys($matrix['totales']))),8);
            }
        }
        return $this->finish();
    }
    public function document(string $title,array $sections,bool $landscape=false):string
    {
        $this->pages=[];$this->content='';$this->width=$landscape?842:595;$this->height=$landscape?595:842;
        $heading=function(string $scope)use($title){
            if($this->content!=='')$this->pages[]=$this->content;$this->content='';
            $this->text(24,32,'I.E. Juan María Rejas',16,true);$this->text(24,54,$title,12,true);
            $this->text(24,72,'Generado: '.date('d/m/Y H:i:s').' | '.$scope,9);$this->y=92;
        };
        foreach($sections as $section){
            $widths=$section['widths']??[145,402];$headers=$section['headers']??['Dato','Información'];
            if($this->content===''||$this->y>$this->height-150)$heading($section['title']);
            else{$this->y+=22;$this->text(24,$this->y,$section['title'],11,true);$this->y+=12;}
            $this->row($headers,$widths,true);
            foreach($section['rows'] as $values){
                $height=24;foreach($values as $i=>$value){$limit=max(2,(int)floor(($widths[$i]-8)/4.1));$height=max($height,count(explode("\n",wordwrap((string)$value,$limit,"\n",true)))*10+8);}
                if($this->y+$height>$this->height-40){$heading($section['title'].' (continuación)');$this->row($headers,$widths,true);}
                $this->row($values,$widths);
            }
        }
        return $this->finish();
    }
    private function finish():string
    {
        if($this->content!=='')$this->pages[]=$this->content;
        $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];$kids=[];
        foreach($this->pages as $i=>$stream){$page=5+$i*2;$content=$page+1;$kids[]="$page 0 R";$objects[$page]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$this->width.' '.$this->height.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$content.' 0 R >>';$objects[$content]='<< /Length '.strlen($stream)." >>\nstream\n".$stream."endstream";}
        $objects[2]='<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ',$kids).'] >>';ksort($objects);$pdf="%PDF-1.4\n";$offsets=[0];foreach($objects as $id=>$object){$offsets[$id]=strlen($pdf);$pdf.="$id 0 obj\n$object\nendobj\n";}$xref=strlen($pdf);$pdf.="xref\n0 ".(count($objects)+1)."\n0000000000 65535 f \n";for($i=1;$i<=count($objects);$i++)$pdf.=sprintf("%010d 00000 n \n",$offsets[$i]);return $pdf.'trailer << /Size '.(count($objects)+1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    }
}
