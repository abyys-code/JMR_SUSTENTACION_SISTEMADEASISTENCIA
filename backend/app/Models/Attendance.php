<?php
namespace App\Models;
use App\Services\SchemaVersion;
use App\Core\Database;
use App\Core\HttpException;
use App\Services\StudentInput;
use App\Services\CurrentSchoolYear;
use App\Services\QrCapture;
use App\Services\AuxiliaryScope;
use PDO;
use PDOException;

class Attendance extends BaseModel
{
    private const STATES=['PRESENTE','TARDANZA','FALTA','JUSTIFICADO'];
    public function __construct(?PDO $db=null){$this->db=$db??Database::getConnection();}
    private function rows(string $sql,array $params=[]):array{$s=$this->db->prepare($sql);$s->execute($params);return $s->fetchAll();}
    private function run(string $sql,array $params=[]):void{$s=$this->db->prepare($sql);$s->execute($params);}
    public static function state(?string $state):?string{return ['PUNTUAL'=>'PRESENTE','AUSENTE'=>'FALTA'][strtoupper($state??'')]??($state===null?null:strtoupper($state));}
    private function revision(array $row):string
    {
        $data=[];foreach(['id','matricula_id','calendario_escolar_id','estado','estado_anterior','tipo_registro','registrado_por_usuario_id','hora_ingreso','fecha_hora_registro','fecha_hora_actualizacion']as$key)$data[$key]=$row[$key];
        return hash('sha256',json_encode($data));
    }
    private function actor(int $id,bool $lock=false):array
    {
        $rows=$this->rows('SELECT u.id,u.estado,UPPER(r.nombre) AS rol FROM usuarios u JOIN roles r ON r.id=u.rol_id WHERE u.id=?'.($lock?' FOR UPDATE':''),[$id]);
        if(!$rows||(int)$rows[0]['estado']!==1||!in_array($rows[0]['rol'],['ADMINISTRADOR','AUXILIAR','DOCENTE'],true))throw new HttpException('La cuenta no tiene acceso a asistencia.',403);
        return $rows[0];
    }
    private function scope(string $section,string $year):string
    {
        return "EXISTS (SELECT 1 FROM tutorias t WHERE t.seccion_id=$section AND t.anio_escolar_id=$year AND t.usuario_id=? ".(SchemaVersion::current($this->db)?" AND t.finalizado_en IS NULL":"").")";
    }
    public function catalog(int $actorId):array
    {
        $actor=$this->actor($actorId);$teacher=$actor['rol']==='DOCENTE';
        $sections=$this->rows('SELECT s.id,s.nombre,s.grado_id,g.nombre AS grado,g.nivel_id,n.nombre AS nivel,y.id AS anio_escolar_id FROM secciones s JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id JOIN '.SchemaVersion::periods($this->db).' sp ON sp.seccion_id=s.id JOIN anios_escolares y ON y.id=sp.anio_escolar_id'.' WHERE (sp.estado=1 OR y.estado<>1)'.(($teacher?' AND '.$this->scope('s.id','y.id'):($actor['rol']==='AUXILIAR'?' AND g.nivel_id='.(int)AuxiliaryScope::level($this->db):''))).' ORDER BY n.nombre,g.nombre,s.nombre,y.anio DESC',$teacher?[$actorId]:[]);
        $years=$this->rows('SELECT id,anio,fecha_inicio,fecha_fin,estado FROM anios_escolares ORDER BY anio DESC');
        if($teacher){$year=CurrentSchoolYear::find($this->db);$years=$year?[$year]:[];$sections=array_values(array_filter($sections,fn($s)=>$year && (int)$s['anio_escolar_id']===(int)$year['id']));}
        $current=array_values(array_filter($years,fn($y)=>(int)$y['estado']===1&&$y['fecha_inicio']<=date('Y-m-d')&&$y['fecha_fin']>=date('Y-m-d')));
        return ['anios'=>$years,'anio_vigente_id'=>count($current)===1?(int)$current[0]['id']:null,'secciones'=>$sections,'estados'=>self::STATES,'fecha_actual'=>date('Y-m-d'),'rol'=>$actor['rol']];
    }
    private function context(array $filters,bool $lock=false):array
    {
        $yearId=StudentInput::id($filters['anio_escolar_id']??null,'año escolar');$date=Academic::date($filters['fecha']??null);$suffix=$lock?' FOR UPDATE':'';
        $years=$this->rows('SELECT * FROM anios_escolares WHERE id=?'.$suffix,[$yearId]);if(!$years)throw new HttpException('Año escolar no encontrado.',404);
        $days=$this->rows('SELECT * FROM calendario_escolar WHERE anio_escolar_id=? AND fecha=?'.$suffix,[$yearId,$date]);
        $section=null;
        if(!empty($filters['seccion_id'])){
            $id=StudentInput::id($filters['seccion_id'],'sección');$s=$this->rows('SELECT s.id,s.nombre,g.id AS grado_id,g.nombre AS grado,n.id AS nivel_id,n.nombre AS nivel FROM secciones s JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id WHERE s.id=?'.$suffix,[$id]);
            if(!$s)throw new HttpException('Sección no encontrada.',404);$section=$s[0];$tutors=$this->rows("SELECT CONCAT(p.nombres,' ',p.apellidos) AS nombre FROM tutorias t JOIN usuarios u ON u.id=t.usuario_id JOIN personas p ON p.id=u.persona_id WHERE t.seccion_id=? AND t.anio_escolar_id=? ".(SchemaVersion::current($this->db)?" AND t.finalizado_en IS NULL":""),[$id,$yearId]);$section['tutor']=$tutors[0]['nombre']??null;
            foreach(['grado_id','nivel_id']as$key)if(!empty($filters[$key])&&StudentInput::id($filters[$key],$key)!==(int)$section[$key])throw new HttpException('La sección no corresponde al grado o nivel seleccionado.');
        }
        return ['anio'=>$years[0],'fecha'=>$date,'jornada'=>$days[0]??null,'seccion'=>$section];
    }
    private function checkSection(array $actor,array $context):void
    {
        if($actor['rol']==='AUXILIAR')AuxiliaryScope::section($this->db,$context['seccion']);
        if($actor['rol']!=='DOCENTE'||!$context['seccion'])return;
        if(!$this->rows('SELECT s.id FROM secciones s WHERE s.id=? AND '.$this->scope('s.id','?'),[$context['seccion']['id'],$context['anio']['id'],$actor['id']]))throw new HttpException('No tienes asignada esta sección en el año escolar seleccionado.',403);
    }
    private function permissions(array $actor,array $ctx):array
    {
        $result=['marcar'=>false,'contingencia'=>false,'justificar'=>false,'motivo'=>'Selecciona una sección para registrar asistencia.'];
        if(!$ctx['seccion'])return $result;
        if($actor['rol']==='ADMINISTRADOR'){$result['motivo']='Consulta administrativa. El registro corresponde al docente o a la auxiliar autorizada.';return $result;}
        if((int)$ctx['anio']['estado']!==1){$result['motivo']='Año escolar cerrado: consulta disponible sin modificaciones.';return $result;}
        if($ctx['fecha']<$ctx['anio']['fecha_inicio']||$ctx['fecha']>$ctx['anio']['fecha_fin']){$result['motivo']='Fecha fuera del periodo escolar.';return $result;}
        if($ctx['fecha']>date('Y-m-d')){$result['motivo']='No se puede registrar asistencia de una fecha futura.';return $result;}
        $mode=$ctx['jornada']['modalidad']??null;
        if(!in_array($mode,['PRESENCIAL','VIRTUAL'],true)){$result['motivo']=$mode==='SIN_CLASES'?'Día sin clases: no se permite registrar asistencia.':'La fecha no tiene una jornada válida configurada en el calendario.';return $result;}
        $level=mb_strtolower(trim($ctx['seccion']['nivel']));
        if(!in_array($level,['primaria','secundaria'],true)){$result['motivo']='Nivel educativo sin procedimiento de asistencia definido.';return $result;}
        if(!$this->rows('SELECT seccion_id FROM '.SchemaVersion::periods($this->db).' sp WHERE seccion_id=? AND anio_escolar_id=? AND estado=1',[$ctx['seccion']['id'],$ctx['anio']['id']])){$result['motivo']='La sección no está habilitada en este año escolar.';return $result;}
        $result['marcar']=true;$result['justificar']=true;
        $result['contingencia']=$actor['rol']==='AUXILIAR'&&$mode==='PRESENCIAL'&&$level==='secundaria';
        $result['motivo']=$actor['rol']==='DOCENTE'?'Registra únicamente tus secciones asignadas.':'Registro manual por estado. El lector QR calcula la puntualidad automáticamente.';
        return $result;
    }
    public function listing(array $filters,int $actorId):array
    {
        $actor=$this->actor($actorId);if($actor['rol']==='DOCENTE')$filters=CurrentSchoolYear::filters($this->db,$filters);$ctx=$this->context($filters);$this->checkSection($actor,$ctx);
        if($actor['rol']==='DOCENTE'&&($ctx['fecha']<$ctx['anio']['fecha_inicio']||$ctx['fecha']>$ctx['anio']['fecha_fin']))throw new HttpException('La fecha debe pertenecer al año escolar vigente.');
        $params=[$ctx['jornada']['id']??0,$ctx['anio']['id'],$ctx['fecha']];
        $end=SchemaVersion::end($this->db);
        $where=" WHERE m.anio_escolar_id=? AND ((m.estado='MATRICULADO' AND e.estado='ACTIVO' AND DATE(m.fecha_matricula)<=? AND ($end IS NULL OR $end>=?)) OR a.id IS NOT NULL)";
        $params[]=$ctx['fecha'];
        if($ctx['fecha']>=date('Y-m-d')) $where.=" AND e.estado<>'ELIMINADO'";
        if($actor['rol']==='AUXILIAR'){$where.=' AND n.id=?';$params[]=AuxiliaryScope::level($this->db);}
        if($actor['rol']==='DOCENTE'){$where.=' AND '.$this->scope('s.id','m.anio_escolar_id');$params[]=$actorId;}
        foreach(['nivel_id'=>'n.id','grado_id'=>'g.id','seccion_id'=>'s.id']as$key=>$column)if(!empty($filters[$key])){$where.=" AND $column=?";$params[]=StudentInput::id($filters[$key],$key);}
        $q=StudentInput::text($filters,'q',100,false);
        if($q!==null){$escaped='%'.str_replace(['!','%','_'],['!!','!%','!_'],$q).'%';$where.=" AND (CONCAT(p.nombres,' ',p.apellidos) LIKE ? ESCAPE '!' OR p.numero_documento LIKE ? ESCAPE '!' OR e.codigo_estudiante LIKE ? ESCAPE '!')";array_push($params,$escaped,$escaped,$escaped);}
        $from=' FROM matriculas m JOIN estudiantes e ON e.id=m.estudiante_id JOIN personas p ON p.id=e.persona_id JOIN secciones s ON s.id=m.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id LEFT JOIN asistencias a ON a.matricula_id=m.id AND a.calendario_escolar_id=?';
        $rows=$this->rows('SELECT e.id AS estudiante_id,m.id AS matricula_id,e.codigo_estudiante,e.estado AS estudiante_estado,m.estado AS matricula_estado,p.nombres,p.apellidos,p.numero_documento,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion,s.id AS seccion_id,a.id AS asistencia_id,a.estado,a.estado_anterior,a.calendario_escolar_id,a.registrado_por_usuario_id,a.tipo_registro,a.hora_ingreso,a.fecha_hora_registro,a.fecha_hora_actualizacion,(SELECT j.id FROM justificaciones j WHERE j.asistencia_id=a.id) AS justificacion_id,(SELECT j.motivo FROM justificaciones j WHERE j.asistencia_id=a.id) AS motivo_justificacion,(SELECT j.fecha_registro FROM justificaciones j WHERE j.asistencia_id=a.id) AS fecha_justificacion,(SELECT CONCAT(pj.nombres,\' \',pj.apellidos) FROM justificaciones j JOIN usuarios uj ON uj.id=j.registrado_por_usuario_id JOIN personas pj ON pj.id=uj.persona_id WHERE j.asistencia_id=a.id) AS justificado_por,(SELECT CONCAT(pr.nombres,\' \',pr.apellidos) FROM usuarios ur JOIN personas pr ON pr.id=ur.persona_id WHERE ur.id=a.registrado_por_usuario_id) AS registrado_por'.$from.$where.' ORDER BY p.apellidos,p.nombres,m.id',$params);
        $summary=['PRESENTE'=>0,'TARDANZA'=>0,'FALTA'=>0,'JUSTIFICADO'=>0,'PENDIENTE'=>0];$items=[];
        $state=$filters['estado']??'';if(!is_string($state)||($state!==''&&!in_array($state,[...self::STATES,'PENDIENTE'],true)))throw new HttpException('Estado de asistencia inválido.');
        foreach($rows as $row){$row['revision']=$row['asistencia_id']?$this->revision(array_merge($row,['id'=>$row['asistencia_id']])):null;$row['estado_original']=$row['estado'];$row['estado']=self::state($row['estado']);$key=$row['estado']??'PENDIENTE';if(isset($summary[$key]))$summary[$key]++;if($state===''||$state===$key)$items[]=$row;}
        return ['contexto'=>$ctx,'permisos'=>$this->permissions($actor,$ctx),'items'=>$items,'resumen'=>$summary,'total'=>count($items)];
    }
    private function manualState(array $input,array $ctx):array
    {
        // Una corrección manual guarda el estado elegido sin inventar una hora de ingreso.
        return [$input['estado'],null];
    }
    private function arrival(array $ctx,string $hour):array
    {
        $rules=(new Academic($this->db))->dayRules($ctx['fecha'],(int)$ctx['seccion']['nivel_id']);$schedule=$rules['horario'];
        if(!$schedule||!$rules['control_ingreso'])throw new HttpException('Configura un único horario presencial válido del nivel para esta fecha.',409);
        $precise=strlen($hour)===8?$hour.'.000':$hour;
        $timestamp=$ctx['fecha'].' '.substr($hour,0,8);
        if($precise<$schedule['hora_entrada'].'.000'||$precise>=$schedule['hora_cierre_asistencia'].'.000'||$timestamp>date('Y-m-d H:i:s'))throw new HttpException('La hora debe estar dentro del ingreso configurado, antes del cierre y no ser futura.');
        $state=$precise<=$schedule['hora_limite_tolerancia'].'.000'?'PRESENTE':'TARDANZA';
        return [$state,$timestamp];
    }
    private function transaction(int $actorId,callable $operation,bool $qr=false):array
    {
        $tables=['asistencias','justificaciones','matriculas','estudiantes','usuarios','roles','calendario_escolar','anios_escolares','secciones','grados','niveles','tutorias','configuracion_horarios'];if(SchemaVersion::current($this->db))$tables[]='secciones_periodos';if($qr)$tables[]='codigos_qr';
        $engines=$this->rows('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')',$tables);
        if(count($engines)!==count($tables)||array_filter($engines,fn($r)=>strtoupper($r['ENGINE']??'')!=='INNODB'))throw new HttpException('El registro requiere tablas InnoDB.',503);
        $this->db->beginTransaction();
        try{$this->rows('SELECT id FROM roles ORDER BY id FOR UPDATE');$actor=$this->actor($actorId,true);$result=$operation($actor);$this->db->commit();return $result;}
        catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();if($e instanceof PDOException&&(($e->errorInfo[0]??'')==='23000'||in_array($e->errorInfo[1]??0,[1205,1213],true)))throw new HttpException('Asistencia duplicada, relación incompatible o cambio simultáneo. Recarga la lista.',409);throw $e;}
    }
    public function save(array $in,int $actorId):array
    {
        if(!is_array($in['registros']??null)||!array_is_list($in['registros'])||count($in['registros'])<1||count($in['registros'])>200)throw new HttpException('Envía entre 1 y 200 registros seleccionados.');
        $entries=[];foreach($in['registros']as$r){if(!is_array($r))throw new HttpException('Registro inválido.');$id=StudentInput::id($r['matricula_id']??null,'matrícula');if(isset($entries[$id]))throw new HttpException('La solicitud contiene matrículas repetidas.');if(!in_array($r['estado']??null,self::STATES,true))throw new HttpException('Selecciona un estado de asistencia válido.');if(!array_key_exists('revision',$r)||($r['revision']!==null&&(!is_string($r['revision'])||!preg_match('/^[a-f0-9]{64}$/',$r['revision']))))throw new HttpException('Recarga la lista para obtener la versión del registro.');$entries[$id]=$r;}ksort($entries);
        return $this->transaction($actorId,function(array $actor)use($in,$entries,$actorId){
            $offline=($in['offline_docente']??false)===true;
            if($offline&&($actor['rol']!=='DOCENTE'||(int)($in['propietario_id']??0)!==$actorId))throw new HttpException('La sesión no corresponde al propietario de estas marcas.',403);
            if($actor['rol']==='DOCENTE')$in=CurrentSchoolYear::filters($this->db,$in);
            $ctx=$this->context($in,true);$this->checkSection($actor,$ctx);$permissions=$this->permissions($actor,$ctx);
            if($offline&&mb_strtolower(trim($ctx['seccion']['nivel']??''))!=='primaria')throw new HttpException('La cola docente corresponde a Primaria.',403);
            if(!$permissions['marcar']&&!$permissions['contingencia']&&!$permissions['justificar'])throw new HttpException($permissions['motivo'],403);
            $saved=0;
            foreach($entries as$id=>$entry){
                $m=$this->rows('SELECT m.*,e.estado AS estudiante_estado FROM matriculas m JOIN estudiantes e ON e.id=m.estudiante_id WHERE m.id=? FOR UPDATE',[$id]);
                if(!$m||(int)$m[0]['anio_escolar_id']!==(int)$ctx['anio']['id']||(int)$m[0]['seccion_id']!==(int)$ctx['seccion']['id'])throw new HttpException('La matrícula no corresponde a la sección y año seleccionados.',403);
                if(SchemaVersion::history($this->db)&&$m[0]['fecha_fin']!==null&&$ctx['fecha']>$m[0]['fecha_fin'])throw new HttpException('La vinculación finalizó antes de esta fecha.',409);
                if($m[0]['estudiante_estado']!=='ACTIVO'||$m[0]['estado']!=='MATRICULADO'||substr($m[0]['fecha_matricula'],0,10)>$ctx['fecha'])throw new HttpException('El estudiante debe estar activo y matriculado en esa fecha.',409);
                $records=$this->rows('SELECT * FROM asistencias WHERE matricula_id=? AND calendario_escolar_id=? FOR UPDATE',[$id,$ctx['jornada']['id']]);$old=$records[0]??null;
                if($offline&&$old&&self::state($old['estado'])===$entry['estado']&&in_array($entry['estado'],['PRESENTE','TARDANZA','FALTA'],true)&&!$this->rows('SELECT id FROM justificaciones WHERE asistencia_id=?',[$old['id']]))continue;
                if(($old&&($entry['revision']===null||!hash_equals($this->revision($old),$entry['revision'])))||(!$old&&$entry['revision']!==null))throw new HttpException('La asistencia cambió o ya fue registrada. Recarga la lista antes de guardar.',409);
                $previous=$old?self::state($old['estado']):null;$state=$entry['estado'];
                if($actor['rol']==='DOCENTE'&&$state==='JUSTIFICADO'&&($offline||mb_strtolower(trim($ctx['seccion']['nivel']??''))!=='primaria'))throw new HttpException('La justificación docente solo se registra en línea para Primaria.',403);
                if($old&&$previous===$state)continue;
                if($old&&($previous==='JUSTIFICADO'||$this->rows('SELECT id FROM justificaciones WHERE asistencia_id=?',[$old['id']])))throw new HttpException('La asistencia tiene una justificación. Se conserva su historial y no se modifica desde esta lista.',409);
                if($actor['rol']==='DOCENTE' && !$permissions['marcar'])throw new HttpException('No tienes permiso para registrar esta sección.',403);
                if($state==='JUSTIFICADO'&&(!$old||$previous!=='FALTA'))throw new HttpException('Registra primero la falta; después puedes añadir su justificación sin crear otra asistencia.',409);
                $time=null;$method=$actor['rol']==='DOCENTE'?'DOCENTE':'MANUAL';
                if($permissions['contingencia']&&$state!=='JUSTIFICADO')[$state,$time]=$this->manualState($entry,$ctx);
                $reason=$state==='JUSTIFICADO'?StudentInput::text($entry,'motivo',1000):null;
                if($old){$this->run('UPDATE asistencias SET estado=?,estado_anterior=?,hora_ingreso=COALESCE(?,hora_ingreso),fecha_hora_actualizacion=? WHERE id=?',[$state,$old['estado'],$time,date('Y-m-d H:i:s'),$old['id']]);$attendanceId=$old['id'];}
                else{$this->run('INSERT INTO asistencias (matricula_id,calendario_escolar_id,estado,tipo_registro,registrado_por_usuario_id,hora_ingreso,fecha_hora_registro) VALUES (?,?,?,?,?,?,?)',[$id,$ctx['jornada']['id'],$state,$method,$actorId,$time,date('Y-m-d H:i:s')]);$attendanceId=(int)$this->db->lastInsertId();}
                if($state==='JUSTIFICADO')$this->run('INSERT INTO justificaciones (asistencia_id,motivo,registrado_por_usuario_id,fecha_registro) VALUES (?,?,?,?)',[$attendanceId,$reason,$actorId,date('Y-m-d H:i:s')]);$saved++;
            }
            return ['guardados'=>$saved];
        });
    }
    private function qrDay(bool $lock=false,?string $date=null):array
    {
        $today=$date??date('Y-m-d');$years=$this->rows('SELECT id FROM anios_escolares WHERE estado=1 AND fecha_inicio<=? AND fecha_fin>=?'.($lock?' FOR UPDATE':''),[$today,$today]);
        if(count($years)!==1)throw new HttpException('No existe un único año escolar activo para la fecha actual.',409);
        $ctx=$this->context(['anio_escolar_id'=>$years[0]['id'],'fecha'=>$today],$lock);
        if(($ctx['jornada']['modalidad']??null)!=='PRESENCIAL')throw new HttpException(($ctx['jornada']['modalidad']??null)==='VIRTUAL'?'Jornada virtual: corresponde registrar por listas docentes.':(($ctx['jornada']['modalidad']??null)==='SIN_CLASES'?'Hoy no hay clases. No se registran ingresos.':'Configura la jornada de hoy en el calendario escolar.'),409);
        return $ctx;
    }
    public function qrStatus(int $actorId):array
    {
        $actor=$this->actor($actorId);if($actor['rol']!=='AUXILIAR')throw new HttpException('No tienes permiso para el control de ingreso.',403);
        $today=date('Y-m-d');$result=['fecha'=>$today,'hora_servidor'=>date('H:i:s'),'servidor_epoch_ms'=>(int)floor(microtime(true)*1000),'zona_horaria'=>date_default_timezone_get(),'habilitado'=>false,'aviso'=>null,'resumen'=>['ingresos'=>0,'presentes'=>0,'tardanzas'=>0]];
        try{$ctx=$this->qrDay();$result['niveles']=[];
            foreach($this->rows("SELECT id,nombre FROM niveles WHERE LOWER(TRIM(nombre))='secundaria' ORDER BY id") as $level){
                $rules=(new Academic($this->db))->dayRules($today,(int)$level['id']);$schedule=$rules['horario'];
                $enabled=$rules['control_ingreso']&&$schedule&&$result['hora_servidor']>=$schedule['hora_entrada']&&$result['hora_servidor']<$schedule['hora_cierre_asistencia'];
                $result['niveles'][]=['id'=>(int)$level['id'],'nombre'=>$level['nombre'],'horario'=>$schedule,'control_ingreso'=>$rules['control_ingreso'],'habilitado'=>$enabled,'aviso'=>$enabled?'Ingreso habilitado':($schedule?'Fuera del horario de ingreso configurado.':$rules['aviso'])];
                $result['habilitado']=$result['habilitado']||$enabled;
            }
            $result['aviso']=$result['habilitado']?null:'No hay un nivel habilitado para registrar ingresos. Revisa sus horarios.';
        }
        catch(HttpException $e){$result['aviso']=$e->getMessage();}
        $result['resumen']=$this->qrStatistics($actorId)['resumen'];return $result;
    }
    public function qrStatistics(int $actorId):array
    {
        $actor=$this->actor($actorId);if($actor['rol']!=='AUXILIAR')throw new HttpException('No tienes permiso para el control de ingreso.',403);
        $today=date('Y-m-d');$result=['fecha'=>$today,'disponible'=>false,'resumen'=>null];
        $years=$this->rows('SELECT id FROM anios_escolares WHERE estado=1 AND fecha_inicio<=? AND fecha_fin>=?',[$today,$today]);
        if(count($years)!==1)return $result;
        $ctx=$this->context(['anio_escolar_id'=>$years[0]['id'],'fecha'=>$today]);
        if(!in_array($ctx['jornada']['modalidad']??null,['PRESENCIAL','VIRTUAL'],true))return $result;
        $end=SchemaVersion::end($this->db);$periods=SchemaVersion::periods($this->db);
        // Un estudiante habilitado por día, sin importar el método ni los vínculos históricos repetidos.
        // Si existen vínculos superpuestos inconsistentes, la asistencia más reciente aporta el estado.
        $rows=$this->rows("SELECT COUNT(*) AS total,COUNT(a.id) AS registros,
            COALESCE(SUM(UPPER(a.estado) IN ('PRESENTE','PUNTUAL')),0) AS presentes,
            COALESCE(SUM(UPPER(a.estado)='TARDANZA'),0) AS tardanzas
            FROM (SELECT e.id,MAX(a.id) AS asistencia_id FROM estudiantes e
                JOIN matriculas m ON m.estudiante_id=e.id
                JOIN secciones s ON s.id=m.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id
                JOIN $periods sp ON sp.seccion_id=m.seccion_id AND sp.anio_escolar_id=m.anio_escolar_id AND sp.estado=1
                LEFT JOIN asistencias a ON a.matricula_id=m.id AND a.calendario_escolar_id=?
                WHERE LOWER(TRIM(n.nombre))='secundaria' AND e.estado='ACTIVO' AND m.estado='MATRICULADO'
                AND m.anio_escolar_id=? AND DATE(m.fecha_matricula)<=? AND ($end IS NULL OR $end>=?)
                GROUP BY e.id) eligible LEFT JOIN asistencias a ON a.id=eligible.asistencia_id",
            [$ctx['jornada']['id'],$ctx['anio']['id'],$today,$today]);
        $summary=array_map('intval',$rows[0]);$summary['pendientes']=$summary['total']-$summary['registros'];
        $summary['ingresos']=$summary['registros']; // Compatibilidad con los consumidores actuales de qrStatus.
        return ['fecha'=>$today,'disponible'=>true,'resumen'=>$summary];
    }
    public function scanQr($token,int $actorId,array $input=[],?float $received=null):array
    {
        $digest=StudentQr::digest($token);$capture=QrCapture::parse($input,$received);
        if($capture['id']){
            $tables=$this->rows("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='operaciones_qr'");
            if(!$tables||strtoupper($tables[0]['ENGINE'])!=='INNODB')throw new HttpException('Activa la migración de operaciones QR antes de sincronizar lecturas.',409,['codigo'=>'MIGRACION_QR']);
        }
        return $this->transaction($actorId,function(array $actor)use($digest,$actorId,$capture){
            if($actor['rol']!=='AUXILIAR')throw new HttpException('No tienes permiso para registrar ingresos QR.',403);
            if($capture['id']){
                $saved=$this->rows('SELECT * FROM operaciones_qr WHERE operacion_id=? FOR UPDATE',[$capture['id']]);
                if($saved){$op=$saved[0];if((int)$op['usuario_id']!==$actorId||!hash_equals($op['codigo_hash'],$digest)||$op['capturado_en']!==$capture['capture']->format('Y-m-d H:i:s.v'))throw new HttpException('El identificador ya pertenece a otra lectura.',409);
                    if(!$this->rows('SELECT a.id FROM asistencias a JOIN matriculas m ON m.id=a.matricula_id JOIN secciones s ON s.id=m.seccion_id JOIN grados g ON g.id=s.grado_id WHERE a.id=? AND g.nivel_id=?',[$op['asistencia_id'],AuxiliaryScope::level($this->db)]))throw new HttpException('Estudiante pertenece a Primaria — asistencia gestionada por docente de aula',422,['codigo'=>'NIVEL_PRIMARIA']);
                    return json_decode($op['resultado_json'],true,512,JSON_THROW_ON_ERROR)+['recuperado'=>true];}
            }
            QrCapture::validate($capture);
            $ctx=$this->qrDay(true,$capture['capture']->format('Y-m-d'));
            $codes=$this->rows('SELECT id,estudiante_id,activo FROM codigos_qr WHERE codigo_hash=? FOR UPDATE',[$digest]);
            if(!$codes)throw new HttpException('Código QR inválido o no emitido por SIGACE.',404);
            if((int)$codes[0]['activo']!==1)throw new HttpException('Código QR desactivado. Solicita al administrador el código vigente.',409);
            $studentId=(int)$codes[0]['estudiante_id'];
            $active=$this->rows('SELECT id FROM codigos_qr WHERE estudiante_id=? AND activo=1 FOR UPDATE',[$studentId]);if(count($active)!==1)throw new HttpException('El estudiante tiene una configuración QR ambigua. Requiere revisión administrativa.',409);
            $result=$this->registerEntry($studentId,$ctx,$actorId,'QR',$capture['capture']->format('H:i:s.v'));
            if($capture['id'])$this->run('INSERT INTO operaciones_qr (operacion_id,usuario_id,codigo_hash,capturado_en,recibido_en,asistencia_id,resultado_json) VALUES (?,?,?,?,?,?,?)',[$capture['id'],$actorId,$digest,$capture['capture']->format('Y-m-d H:i:s.v'),$capture['received']->format('Y-m-d H:i:s.v'),$result['asistencia_id'],json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
            return $result;
        },true);
    }
    public function manualEntry($studentId,int $actorId):array
    {
        $id=StudentInput::id($studentId,'estudiante');
        return $this->transaction($actorId,function(array $actor)use($id,$actorId){
            if($actor['rol']!=='AUXILIAR')throw new HttpException('No tienes permiso para registrar ingresos.',403);
            return $this->registerEntry($id,$this->qrDay(true),$actorId,'MANUAL');
        });
    }
    public function searchEntry(array $input,int $actorId):array
    {
        $actor=$this->actor($actorId);if($actor['rol']!=='AUXILIAR')throw new HttpException('No tienes permiso para el control de ingreso.',403);
        $query=StudentInput::text($input,'q',100);if(mb_strlen($query)<2)throw new HttpException('Escribe al menos dos caracteres para buscar.');
        $ctx=$this->qrDay();$params=[$ctx['anio']['id'],$ctx['fecha']];
        $end=SchemaVersion::end($this->db);
        $where="($end IS NULL OR $end>=CURRENT_DATE) AND m.anio_escolar_id=? AND DATE(m.fecha_matricula)<=? AND m.estado='MATRICULADO' AND e.estado='ACTIVO' AND LOWER(TRIM(n.nombre))='secundaria'";
        foreach(preg_split('/\s+/u',trim($query)) as $part){$value='%'.str_replace(['!','%','_'],['!!','!%','!_'],$part).'%';$where.=" AND (CONCAT(p.nombres,' ',p.apellidos) LIKE ? ESCAPE '!' OR p.numero_documento LIKE ? ESCAPE '!' OR e.codigo_estudiante LIKE ? ESCAPE '!')";array_push($params,$value,$value,$value);}
        $items=$this->rows("SELECT e.id,p.nombres,p.apellidos,p.numero_documento,e.codigo_estudiante,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion FROM matriculas m JOIN estudiantes e ON e.id=m.estudiante_id JOIN personas p ON p.id=e.persona_id JOIN secciones s ON s.id=m.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id WHERE $where ORDER BY p.apellidos,p.nombres,e.id LIMIT 31",$params);
        return ['items'=>array_slice($items,0,30),'hay_mas'=>count($items)>30];
    }
    private function registerEntry(int $studentId,array $ctx,int $actorId,string $method,?string $capturedHour=null):array
    {
            $students=$this->rows('SELECT e.id,e.estado,p.nombres,p.apellidos FROM estudiantes e JOIN personas p ON p.id=e.persona_id WHERE e.id=? FOR UPDATE',[$studentId]);
            if(!$students||$students[0]['estado']!=='ACTIVO')throw new HttpException('El estudiante está inactivo; no se puede registrar el ingreso.',409);
            $matriculas=$this->rows("SELECT m.id,m.seccion_id,m.fecha_matricula FROM matriculas m WHERE m.estudiante_id=? AND m.anio_escolar_id=? AND m.estado='MATRICULADO' AND (".SchemaVersion::end($this->db)." IS NULL OR ".SchemaVersion::end($this->db).">=?) AND DATE(m.fecha_matricula)<=? FOR UPDATE",[$studentId,$ctx['anio']['id'],$ctx['fecha'],$ctx['fecha']]);
            if(count($matriculas)!==1||substr($matriculas[0]['fecha_matricula'],0,10)>$ctx['fecha'])throw new HttpException('El estudiante no tiene una matrícula vigente para hoy.',409);
            $m=$matriculas[0];$ctx=$this->context(['anio_escolar_id'=>$ctx['anio']['id'],'fecha'=>$ctx['fecha'],'seccion_id'=>$m['seccion_id']],true);
            if((int)$ctx['seccion']['nivel_id']!==AuxiliaryScope::level($this->db))throw new HttpException('Estudiante pertenece a Primaria — asistencia gestionada por docente de aula',422,['codigo'=>'NIVEL_PRIMARIA']);
            $existing=$this->rows('SELECT id,estado,hora_ingreso,tipo_registro FROM asistencias WHERE matricula_id=? AND calendario_escolar_id=? FOR UPDATE',[$m['id'],$ctx['jornada']['id']]);
            $student=['id'=>$studentId,'nombre'=>$students[0]['nombres'].' '.$students[0]['apellidos'],'grado'=>$ctx['seccion']['grado'],'seccion'=>$ctx['seccion']['nombre']];
            if($existing)return ['asistencia_id'=>(int)$existing[0]['id'],'duplicado'=>true,'estudiante'=>$student,'estado'=>self::state($existing[0]['estado']),'hora_ingreso'=>$existing[0]['hora_ingreso'],'tipo_registro'=>$existing[0]['tipo_registro']];
            // Captura validada para QR; recepción del servidor para ingreso por búsqueda.
            if($capturedHour===null&&$ctx['fecha']!==date('Y-m-d'))throw new HttpException('La fecha cambió durante la lectura. Escanea nuevamente.',409);
            [$state,$time]=$this->arrival($ctx,$capturedHour??date('H:i:s'));
            $this->run('INSERT INTO asistencias (matricula_id,calendario_escolar_id,estado,tipo_registro,registrado_por_usuario_id,hora_ingreso,fecha_hora_registro) VALUES (?,?,?,?,?,?,?)',[$m['id'],$ctx['jornada']['id'],$state,$method,$actorId,$time,date('Y-m-d H:i:s')]);
            return ['asistencia_id'=>(int)$this->db->lastInsertId(),'duplicado'=>false,'estudiante'=>$student,'estado'=>$state,'hora_ingreso'=>$time,'tipo_registro'=>$method];
    }
}
