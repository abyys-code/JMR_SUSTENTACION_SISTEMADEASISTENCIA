<?php
namespace App\Services;

/** Generador Open XML para reportes de solo lectura, sin requerir la extensión ZIP ni Node en el servidor. */
class ReportWorkbook
{
    private array $files=[];
    private array $sheets=[];
    private const LABELS=['PRESENTE'=>'Presente','TARDANZA'=>'Tardanza','FALTA'=>'Falta','JUSTIFICADO'=>'Justificado'];
    private function displayDate(string $value): string { return (new \DateTimeImmutable($value))->format(strlen($value)>10 ? 'd/m/Y H:i:s' : 'd/m/Y'); }
    private function xml(string $text):string{return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',$text),ENT_XML1|ENT_QUOTES,'UTF-8');}
    private function col(int $n):string{$s='';while($n>0){$n--;$s=chr(65+$n%26).$s;$n=intdiv($n,26);}return $s;}
    private function date(string $value):float{return (strtotime($value.' UTC')-strtotime('1899-12-30 UTC'))/86400;}
    private function cell($value,int $style=0):array{return [$value,$style];}
    private function sheet(string $name,array $rows,array $widths,array $merges=[],int $freeze=0):void
    {
        $last=count($rows);$cols=max(array_map('count',$rows));$xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:'.$this->col($cols).$last.'"/><sheetViews><sheetView workbookViewId="0" showGridLines="0">';
        if($freeze)$xml.='<pane xSplit="2" ySplit="'.$freeze.'" topLeftCell="C'.($freeze+1).'" activePane="bottomRight" state="frozen"/>';
        $xml.='</sheetView></sheetViews><sheetFormatPr defaultRowHeight="22"/><cols>';
        foreach($widths as $i=>$width)$xml.='<col min="'.($i+1).'" max="'.($i+1).'" width="'.$width.'" customWidth="1"/>';
        $xml.='</cols><sheetData>';
        foreach($rows as $r=>$row){$xml.='<row r="'.($r+1).'" ht="'.($r===0?30:(is_array($row[0]??null)&&($row[0][1]??0)===8?60:24)).'" customHeight="1">';foreach($row as $c=>$cell){if(!is_array($cell))$cell=[$cell,0];[$value,$style]=$cell;$ref=$this->col($c+1).($r+1);if(is_int($value)||is_float($value))$xml.='<c r="'.$ref.'" s="'.$style.'"><v>'.$value.'</v></c>';else $xml.='<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$this->xml((string)$value).'</t></is></c>';}$xml.='</row>';}
        $xml.='</sheetData>';if($merges){$xml.='<mergeCells count="'.count($merges).'">';foreach($merges as $range)$xml.='<mergeCell ref="'.$range.'"/>';$xml.='</mergeCells>';}
        $xml.='<printOptions horizontalCentered="1"/><pageMargins left="0.25" right="0.25" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/><headerFooter><oddFooter>&amp;L SIGACE&amp;R Página &amp;P de &amp;N</oddFooter></headerFooter></worksheet>';
        $this->sheets[]=$name;$this->files['xl/worksheets/sheet'.count($this->sheets).'.xml']=$xml;
    }
    private function heading(array $r,string $title):array
    {
        $f=$r['filtros'];$first=$r['items'][0];
        $scope='Nivel: '.($f['nivel_id']?$first['nivel']:'Todos').' · Grado: '.($f['grado_id']?$first['grado']:'Todos').' · Sección: '.($f['seccion_id']?$first['seccion']:'Todas');
        $criteria='Estado: '.(self::LABELS[$f['estado']]??'Todos').' · Tipo: '.$f['tipo']."\n".$scope;
        return [[$this->cell($title,1)],[$r['institucion']],['Año escolar: '.$r['anio']['anio'].' · Periodo: '.$this->displayDate($f['fecha_inicio']).' al '.$this->displayDate($f['fecha_fin'])],['Generado: '.$this->displayDate($r['generado_en']).' (America/Lima)'],[$this->cell($criteria,8)]];
    }
    public function build(array $r):string
    {
        $this->files=[];$this->sheets=[];$summary=$this->heading($r,'INFORME DE ASISTENCIA');
        $summary[]=['Estudiantes únicos',$r['resumen']['estudiantes'],'Registros',$r['resumen']['registros']];
        $summary[]=['% asistencia = (Presentes + Tardanzas) / registros. Justificados incluidos en el denominador.'];
        $summary[]=['Sin registro no equivale a falta. Totales calculados solo sobre registros filtrados.'];
        foreach($r['avisos'] as $warning)$summary[]=[$warning];
        $summary[]=[];$header=count($summary)+1;$summary[]=array_map(fn($v)=>$this->cell($v,2),['Nivel','Grado','Sección','Estudiantes','Registros','Presentes','Tardanzas','Faltas','Justificados','% asistencia']);
        foreach($r['grupos'] as $g)$summary[]=[$g['nivel'],$g['grado'],$g['seccion'],$g['estudiantes'],$g['registros'],$g['estados']['PRESENTE'],$g['estados']['TARDANZA'],$g['estados']['FALTA'],$g['estados']['JUSTIFICADO'],$this->cell($g['porcentaje']/100,5)];
        $s=$r['resumen'];$summary[]=[$this->cell('TOTAL',2),'','',$s['estudiantes'],$s['registros'],$s['estados']['PRESENTE'],$s['estados']['TARDANZA'],$s['estados']['FALTA'],$s['estados']['JUSTIFICADO'],$this->cell(($s['estados']['PRESENTE']+$s['estados']['TARDANZA'])/$s['registros'],5)];
        $merges=[];foreach(range(1,5)as$i)$merges[]='A'.$i.':J'.$i;foreach(range(7,8)as$i)$merges[]='A'.$i.':J'.$i;foreach($r['avisos']as$i=>$w)$merges[]='A'.(9+$i).':J'.(9+$i);
        $this->sheet('Resumen',$summary,[24,20,12,15,15,14,14,14,16,18],$merges,$header);
        if(($r['vista']??'detallado')==='detallado'){
        $detail=$this->heading($r,'DETALLE DE ASISTENCIA');$detail[]=[];$detail[]=array_map(fn($v)=>$this->cell($v,2),['Estudiante','Código','Nivel','Grado','Sección','Fecha','Modalidad','Hora ingreso','Estado vigente','Método']);
        foreach($r['items'] as $row)$detail[]=[$row['apellidos'].', '.$row['nombres'],$row['codigo_estudiante'],$row['nivel'],$row['grado'],$row['seccion'],$this->cell($this->date($row['fecha']),3),$row['modalidad'],$row['hora_ingreso']?$this->cell($this->date($row['hora_ingreso']),4):'No registrado',self::LABELS[$row['estado']]??$row['estado'],$row['tipo_registro']];
        $this->sheet('Detalle',$detail,[43,22,20,20,12,15,19,19,20,20],array_map(fn($i)=>'A'.$i.':J'.$i,range(1,5)),7);
        $index=0;
        foreach($r['matrices']??ReportMatrix::build($r) as $matrix){
            $rows=$this->heading($r,'INFORME DE ASISTENCIA MENSUAL');$rows[]=[$matrix['nivel'].' · '.$matrix['grado'].' · Sección '.$matrix['seccion'].' · '.$matrix['mes']];
            $rows[]=[ $this->cell('#',2),$this->cell('APELLIDOS Y NOMBRES',2),...array_map(fn($d)=>$this->cell((int)substr($d,-2),2),$matrix['fechas']) ];$week=['D','L','M','X','J','V','S'];
            $rows[]=['','',...array_map(fn($d)=>$this->cell($week[(int)date('w',strtotime($d))],2),$matrix['fechas'])];$number=0;
            foreach($matrix['estudiantes'] as $student){$row=[++$number,$student['nombre']];foreach($student['celdas'] as $cell)$row[]=$this->cell($cell['simbolo'],$cell['no_lectivo']?7:6);$rows[]=$row;}
            $rows[]=['. Presente | T Tardanza | F Falta | J Justificado | SC Sin clases | vacío Sin registro'];
            $rows[]=['Totales',...array_map(fn($k)=>$k.': '.$matrix['totales'][$k],array_keys($matrix['totales']))];$last=$this->col(count($matrix['fechas'])+2);
            $this->sheet('Aula '.(++$index),$rows,[5,42,...array_fill(0,count($matrix['fechas']),4)],array_map(fn($i)=>'A'.$i.':'.$last.$i,range(1,6)),8);
        }
        }
        $this->files['xl/styles.xml']=$this->styles();$workbook='<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';$rels='<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';$types='<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        foreach($this->sheets as$i=>$name){$id=$i+1;$workbook.='<sheet name="'.$this->xml($name).'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';$rels.='<Relationship Id="rId'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$id.'.xml"/>';$types.='<Override PartName="/xl/worksheets/sheet'.$id.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';}
        $this->files['xl/workbook.xml']=$workbook.'</sheets></workbook>';$this->files['xl/_rels/workbook.xml.rels']=$rels.'<Relationship Id="styles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';$this->files['[Content_Types].xml']=$types.'</Types>';$this->files['_rels/.rels']='<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="workbook" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        return $this->zip();
    }
    private function styles():string
    {
        $xml='<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="3"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/><numFmt numFmtId="165" formatCode="hh:mm:ss"/><numFmt numFmtId="166" formatCode="0.0%"/></numFmts><fonts count="3"><font><sz val="11"/><name val="Calibri"/><color rgb="FF172554"/></font><font><b/><sz val="16"/><name val="Calibri"/><color rgb="FF172554"/></font><font><b/><sz val="10"/><name val="Calibri"/><color rgb="FFFFFFFF"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF00AB99"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border/><border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="9">';
        foreach([[0,0,0,0],[0,1,0,0],[0,2,2,1],[164,0,0,1],[165,0,0,1],[166,0,0,1],[0,0,0,1],[0,0,3,1],[0,0,0,0]]as$i=>$s)$xml.='<xf numFmtId="'.$s[0].'" fontId="'.$s[1].'" fillId="'.$s[2].'" borderId="'.$s[3].'" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment vertical="center"'.($i===8?' wrapText="1"':'').(in_array($i,[2,6,7])?' horizontal="center"':'').'/></xf>';
        return $xml.'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
    private function zip():string
    {
        $body='';$directory='';$count=count($this->files);
        foreach($this->files as$name=>$data){$offset=strlen($body);$crc=crc32($data);$size=strlen($data);$compressed=gzdeflate($data);$length=strlen($compressed);$nameLength=strlen($name);
            $body.=pack('VvvvvvVVVvv',0x04034b50,20,0,8,0,33,$crc,$length,$size,$nameLength,0).$name.$compressed;
            $directory.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,8,0,33,$crc,$length,$size,$nameLength,0,0,0,0,0,$offset).$name;
        }
        return $body.$directory.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,strlen($directory),strlen($body),0);
    }
}
