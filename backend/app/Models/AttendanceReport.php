<?php
namespace App\Models;

use App\Core\Database;
use App\Core\HttpException;
use App\Services\StudentInput;
use App\Services\CurrentSchoolYear;
use PDO;

/** Reportes de solo lectura: los totales y las exportaciones usan las mismas filas filtradas. */
class AttendanceReport extends BaseModel
{
    public const STATES=['PRESENTE','TARDANZA','FALTA','JUSTIFICADO'];
    public function __construct(?PDO $db=null){$this->db=$db??Database::getConnection();}
    private function rows(string $sql,array $params=[]):array{$s=$this->db->prepare($sql);$s->execute($params);return $s->fetchAll();}
    public function catalog(?array $actor=null):array
    {
        $year=CurrentSchoolYear::find($this->db);
        if(($actor['rol']??'')==='DOCENTE')return ['anio_vigente_id'=>$year?(int)$year['id']:null,'anios'=>$year?[$year]:[],'niveles'=>[],'grados'=>[],'secciones'=>[],'secciones_periodos'=>[],'fecha_actual'=>date('Y-m-d')];
        $data=(new Student($this->db))->catalog();if(($actor['rol']??'')==='AUXILIAR')$data=(new Student($this->db))->auxCatalog($data);$data['anio_vigente_id']=$year?(int)$year['id']:null;$data['anios']=$year?[$year]:[];
        return $data+['estados'=>self::STATES,'fecha_actual'=>date('Y-m-d')];
    }
    private function filters(array $input):array
    {
        $input=CurrentSchoolYear::filters($this->db,$input);
        $year=StudentInput::id($input['anio_escolar_id']??null,'año escolar');
        $years=$this->rows('SELECT id,anio,fecha_inicio,fecha_fin,estado FROM anios_escolares WHERE id=?',[$year]);
        if(!$years)throw new HttpException('Año escolar no encontrado.',404);
        $start=Academic::date($input['fecha_inicio']??null);$end=Academic::date($input['fecha_fin']??null);
        if($start>$end)throw new HttpException('La fecha inicial no puede ser posterior a la final.');
        if((new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days>365)throw new HttpException('Consulta un periodo de hasta 366 días.');
        if($start<$years[0]['fecha_inicio']||$end>$years[0]['fecha_fin'])throw new HttpException('El periodo debe estar dentro de las fechas del año escolar.');
        $type=$input['tipo']??'rango';if(!in_array($type,['diario','mensual','rango'],true))throw new HttpException('Tipo de reporte inválido.');
        if($type==='diario'&&$start!==$end)throw new HttpException('El reporte diario requiere una sola fecha.');
        if($type==='mensual'&&substr($start,0,7)!==substr($end,0,7))throw new HttpException('El reporte mensual debe pertenecer a un mismo mes.');
        if($type==='mensual'){
            $start=max(substr($start,0,7).'-01',$years[0]['fecha_inicio']);
            $end=min((new \DateTimeImmutable($start))->format('Y-m-t'),$years[0]['fecha_fin']);
        }
        $result=['anio_escolar_id'=>$year,'fecha_inicio'=>$start,'fecha_fin'=>$end,'tipo'=>$type];$labels=[];
        foreach(['nivel_id'=>'niveles','grado_id'=>'grados','seccion_id'=>'secciones'] as $key=>$table){
            $id=isset($input[$key])&&$input[$key]!==''?StudentInput::id($input[$key],$key):null;$result[$key]=$id;
            if($id){$rows=$this->rows('SELECT * FROM '.$table.' WHERE id=?',[$id]);if(!$rows)throw new HttpException('El filtro seleccionado ya no existe.',404);$labels[$key]=$rows[0];}
        }
        if(isset($labels['grado_id'],$labels['nivel_id'])&&(int)$labels['grado_id']['nivel_id']!==$result['nivel_id'])throw new HttpException('El grado no pertenece al nivel seleccionado.');
        if(isset($labels['seccion_id'])){
            $g=$this->rows('SELECT nivel_id FROM grados WHERE id=?',[$labels['seccion_id']['grado_id']])[0];
            if(($result['grado_id']&&(int)$labels['seccion_id']['grado_id']!==$result['grado_id'])||($result['nivel_id']&&(int)$g['nivel_id']!==$result['nivel_id']))throw new HttpException('La sección no pertenece al grado o nivel seleccionado.');
        }
        $state=$input['estado']??'';if(!is_string($state)||($state!==''&&!in_array($state,self::STATES,true)))throw new HttpException('Estado de asistencia inválido.');$result['estado']=$state;$result['q']=StudentInput::text($input,'q',100,false)??'';
        return [$result,$years[0]];
    }
    public function listing(array $input,string $view='general',?array $actor=null):array
    {
        $teacher=($actor['rol']??'')==='DOCENTE';
        if(($actor['rol']??'')==='AUXILIAR'){
            $level=\App\Services\AuxiliaryScope::level($this->db);
            if(!empty($input['nivel_id'])&&(int)$input['nivel_id']!==$level)throw new HttpException('Nivel no autorizado.',403);
            $input['nivel_id']=$level;
        }
        if($teacher){
            foreach(['nivel_id','grado_id','seccion_id','estado','q'] as $key)if(isset($input[$key])&&$input[$key]!=='')throw new HttpException('El docente solo puede seleccionar el periodo.',403);
            if($view!=='detallado')throw new HttpException('El docente utiliza el informe detallado.',403);
        }
        [$filters,$year]=$this->filters($input);$params=[$filters['anio_escolar_id'],$filters['fecha_inicio'],$filters['fecha_fin']];
        $where=' WHERE m.anio_escolar_id=? AND c.fecha BETWEEN ? AND ? AND c.anio_escolar_id=m.anio_escolar_id';
        $endColumn=\App\Services\SchemaVersion::end($this->db);
        $where.=" AND c.fecha>=DATE(m.fecha_matricula) AND ($endColumn IS NULL OR c.fecha<=$endColumn)";
        if($teacher){$where.=' AND EXISTS (SELECT 1 FROM tutorias t WHERE t.seccion_id=m.seccion_id AND t.anio_escolar_id=m.anio_escolar_id AND t.usuario_id=?'.(\App\Services\SchemaVersion::current($this->db)?' AND t.finalizado_en IS NULL':'').')';$params[]=$actor['id'];}
        foreach(['nivel_id'=>'n.id','grado_id'=>'g.id','seccion_id'=>'s.id']as$key=>$column)if($filters[$key]){$where.=" AND $column=?";$params[]=$filters[$key];}
        if($filters['q']!==''){$search='%'.str_replace(['!','%','_'],['!!','!%','!_'],$filters['q']).'%';$where.=" AND (CONCAT(p.apellidos,' ',p.nombres) LIKE ? ESCAPE '!' OR p.numero_documento LIKE ? ESCAPE '!' OR e.codigo_estudiante LIKE ? ESCAPE '!')";array_push($params,$search,$search,$search);}
        $canonical="CASE UPPER(a.estado) WHEN 'PUNTUAL' THEN 'PRESENTE' WHEN 'AUSENTE' THEN 'FALTA' ELSE UPPER(a.estado) END";
        if($filters['estado']!==''){$where.=" AND $canonical=?";$params[]=$filters['estado'];}
        // Una sola consulta SELECT obtiene de forma coherente nombres, calendario, estado y versión.
        $items=$this->rows("SELECT a.id,a.estado AS estado_original,a.estado_anterior,a.tipo_registro,a.hora_ingreso,a.fecha_hora_actualizacion,a.fecha_hora_registro,e.id AS estudiante_id,m.id AS matricula_id,e.codigo_estudiante,p.nombres,p.apellidos,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion,s.id AS seccion_id,p.numero_documento,c.fecha,c.modalidad,j.id AS justificacion_id,j.motivo AS motivo_justificacion FROM asistencias a JOIN matriculas m ON m.id=a.matricula_id JOIN estudiantes e ON e.id=m.estudiante_id JOIN personas p ON p.id=e.persona_id JOIN secciones s ON s.id=m.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id JOIN calendario_escolar c ON c.id=a.calendario_escolar_id LEFT JOIN justificaciones j ON j.asistencia_id=a.id".$where.' ORDER BY n.nombre,g.nombre,s.nombre,p.apellidos,p.nombres,e.id,c.fecha LIMIT 30001',$params);
        if(count($items)>30000)throw new HttpException('El reporte supera 30 000 registros. Reduce el periodo o selecciona un nivel o sección.',422);
        $summary=array_fill_keys(self::STATES,0);$students=[];$groups=[];$days=[];$warnings=[];
        foreach($items as &$row){
            $row['estado']=Attendance::state($row['estado_original']);$students[$row['estudiante_id']]=true;
            if(isset($summary[$row['estado']]))$summary[$row['estado']]++;else $warnings['estado']='Existen estados históricos no reconocidos. Se conservan en el detalle.';
            if(!in_array($row['modalidad'],['PRESENCIAL','VIRTUAL'],true))$warnings['calendario']='Existen registros en jornadas no lectivas. Se conservan como inconsistencias históricas; no se generan faltas adicionales.';
            if($row['justificacion_id']&&$row['estado']!=='JUSTIFICADO')$warnings['justificaciones']='Hay justificaciones asociadas a otro estado vigente. El reporte conserva el estado de asistencia y no lo modifica automáticamente.';
            $key=$row['seccion_id'];
            if(!isset($groups[$key]))$groups[$key]=['nivel'=>$row['nivel'],'grado'=>$row['grado'],'seccion'=>$row['seccion'],'estudiantes'=>[],'registros'=>0,'estados'=>array_fill_keys(self::STATES,0)];
            $groups[$key]['estudiantes'][$row['estudiante_id']]=true;$groups[$key]['registros']++;
            if(isset($groups[$key]['estados'][$row['estado']]))$groups[$key]['estados'][$row['estado']]++;
            if(!isset($days[$row['fecha']]))$days[$row['fecha']]=['fecha'=>$row['fecha'],'total'=>0,'estados'=>array_fill_keys(self::STATES,0)];
            $days[$row['fecha']]['total']++;if(isset($days[$row['fecha']]['estados'][$row['estado']]))$days[$row['fecha']]['estados'][$row['estado']]++;
        }unset($row);
        foreach($groups as &$group){$group['estudiantes']=count($group['estudiantes']);$group['porcentaje']=$group['registros']?round(100*($group['estados']['PRESENTE']+$group['estados']['TARDANZA'])/$group['registros'],2):null;}unset($group);ksort($days);
        $calendar=$this->rows('SELECT fecha,modalidad FROM calendario_escolar WHERE anio_escolar_id=? AND fecha BETWEEN ? AND ? ORDER BY fecha',[$filters['anio_escolar_id'],$filters['fecha_inicio'],$filters['fecha_fin']]);
        $rosterParams=[$filters['anio_escolar_id']];$rosterWhere=' WHERE m.anio_escolar_id=? AND DATE(m.fecha_matricula)<=? AND ('.$endColumn.' IS NULL OR '.$endColumn.'>=?)';array_push($rosterParams,$filters['fecha_fin'],$filters['fecha_inicio']);
        if($teacher){$rosterWhere.=' AND EXISTS (SELECT 1 FROM tutorias t WHERE t.seccion_id=m.seccion_id AND t.anio_escolar_id=m.anio_escolar_id AND t.usuario_id=?'.(\App\Services\SchemaVersion::current($this->db)?' AND t.finalizado_en IS NULL':'').')';$rosterParams[]=$actor['id'];}
        foreach(['nivel_id'=>'n.id','grado_id'=>'g.id','seccion_id'=>'s.id'] as $key=>$column)if($filters[$key]){$rosterWhere.=" AND $column=?";$rosterParams[]=$filters[$key];}
        if($filters['q']!==''){$rosterWhere.=" AND (CONCAT(p.apellidos,' ',p.nombres) LIKE ? ESCAPE '!' OR p.numero_documento LIKE ? ESCAPE '!' OR e.codigo_estudiante LIKE ? ESCAPE '!')";array_push($rosterParams,$search,$search,$search);}
        $roster=$this->rows('SELECT m.fecha_matricula,'.$endColumn.' AS fecha_fin,e.id AS estudiante_id,m.id AS matricula_id,p.apellidos,p.nombres,p.numero_documento,e.codigo_estudiante,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion,s.id AS seccion_id FROM matriculas m JOIN estudiantes e ON e.id=m.estudiante_id JOIN personas p ON p.id=e.persona_id JOIN secciones s ON s.id=m.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id'.$rosterWhere.' ORDER BY n.nombre,g.nombre,s.nombre,p.apellidos,p.nombres,e.id LIMIT 3001',$rosterParams);
        if(count($roster)>3000)throw new HttpException('Selecciona un nivel o sección: el padrón del reporte supera 3000 estudiantes.');
        if($filters['estado']!=='')$roster=array_values(array_filter($roster,fn($r)=>isset($students[$r['estudiante_id']])));
        $levels=[];foreach($groups as $group){$level=$group['nivel'];if(!isset($levels[$level]))$levels[$level]=['nivel'=>$level,'estudiantes'=>[],'registros'=>0,'estados'=>array_fill_keys(self::STATES,0)];$levels[$level]['registros']+=$group['registros'];foreach(self::STATES as $state)$levels[$level]['estados'][$state]+=$group['estados'][$state];}
        foreach($roster as $row){$level=$row['nivel'];if(!isset($levels[$level]))$levels[$level]=['nivel'=>$level,'estudiantes'=>[],'registros'=>0,'estados'=>array_fill_keys(self::STATES,0)];$levels[$level]['estudiantes'][$row['estudiante_id']]=true;}
        foreach($levels as &$level)$level['estudiantes']=count($level['estudiantes']);unset($level);
        $result=['filtros'=>$filters,'anio'=>$year,'institucion'=>'I.E. Juan María Rejas','items'=>$items,'resumen'=>['estudiantes'=>count($students),'registros'=>count($items),'estados'=>$summary],'grupos'=>array_values($groups),'dias'=>array_values($days),'calendario'=>$calendar,'avisos'=>array_values($warnings),'padron'=>$roster,'niveles'=>array_values($levels)];
        $result['vista']=$view;
        if($view==='detallado' && count($roster)*((new \DateTimeImmutable($filters['fecha_inicio']))->diff(new \DateTimeImmutable($filters['fecha_fin']))->days+1)>120000)throw new HttpException('El detalle es demasiado extenso. Reduce el periodo o selecciona una sección.');
        $result['matrices']=$view==='detallado'?\App\Services\ReportMatrix::build($result):[];
        $result['revision']=hash('sha256',json_encode($result));$result['generado_en']=date('Y-m-d H:i:s');return $result;
    }
}
