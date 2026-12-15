<?php
namespace App\Models;
use App\Services\SchemaVersion;
use App\Services\CurrentSchoolYear;
use App\Core\Database;
use App\Core\HttpException;
use App\Services\StudentInput;
use PDO;
use PDOException;

class Student extends BaseModel
{
    public function __construct(?PDO $connection = null) { $this->db = $connection ?? Database::getConnection(); }
    private function query(string $sql, array $params = []): array
    {
        $stmt=$this->db->prepare($sql); $stmt->execute($params); return $stmt->fetchAll();
    }
    private function execute(string $sql, array $params = []): void { $stmt=$this->db->prepare($sql); $stmt->execute($params); }
    public function catalog(): array
    {
        $years=$this->query('SELECT id,anio,fecha_inicio,fecha_fin,estado FROM anios_escolares ORDER BY anio DESC');
        $current=[]; $today=date('Y-m-d');
        foreach ($years as &$year) {
            $year['permite_matricula']=(int)$year['estado']===1 && $year['fecha_inicio'] <= $year['fecha_fin'] && $year['fecha_fin'] >= $today;
            if ((int)$year['estado']===1 && $year['fecha_inicio']<=$today && $year['fecha_fin']>=$today) $current[]=(int)$year['id'];
        }
        unset($year);
        return ['anios'=>$years,'anio_vigente_id'=>count($current)===1 ? $current[0] : null,
            'niveles'=>$this->query('SELECT id,nombre FROM niveles ORDER BY nombre'),
            'grados'=>$this->query('SELECT id,nivel_id,nombre FROM grados ORDER BY nombre'),
            'secciones'=>$this->query('SELECT id,grado_id,nombre FROM secciones ORDER BY nombre'),
            'estructura_actualizada'=>SchemaVersion::current($this->db),
            'secciones_periodos'=>$this->query('SELECT seccion_id,anio_escolar_id,estado FROM '.SchemaVersion::periods($this->db).' sp')];
    }
    public function auxCatalog(array $data): array
    {
        $level=\App\Services\AuxiliaryScope::level($this->db);
        $data['niveles']=array_values(array_filter($data['niveles'],fn($n)=>(int)$n['id']===$level));
        $data['grados']=array_values(array_filter($data['grados'],fn($g)=>(int)$g['nivel_id']===$level));
        $grades=array_column($data['grados'],'id');
        $data['secciones']=array_values(array_filter($data['secciones'],fn($s)=>in_array($s['grado_id'],$grades)));
        $sections=array_column($data['secciones'],'id');
        $data['secciones_periodos']=array_values(array_filter($data['secciones_periodos'],fn($s)=>in_array($s['seccion_id'],$sections)));
        return $data;
    }
    public function listing(array $filters, bool $auxiliary=false): array
    {
        $page=isset($filters['page']) ? StudentInput::id($filters['page'],'página') : 1;
        $year=empty($filters['anio_escolar_id']) ? 0 : StudentInput::id($filters['anio_escolar_id'],'año');
        if($auxiliary)$year=\App\Services\AuxiliaryScope::year($this->db,$year?:null);
        $params=[$year]; $where=" WHERE e.estado='ACTIVO'";
        if($auxiliary){
            $level=(int)\App\Services\AuxiliaryScope::level($this->db);
            $where.=' AND '.\App\Services\AuxiliaryScope::enrollmentPredicate($this->db).' AND n.id='.$level;
            $where.=' AND NOT EXISTS (SELECT 1 FROM matriculas m2 JOIN secciones s2 ON s2.id=m2.seccion_id JOIN grados g2 ON g2.id=s2.grado_id WHERE m2.estudiante_id=e.id AND m2.anio_escolar_id=m.anio_escolar_id AND m2.id>m.id AND g2.nivel_id='.$level.' AND '.\App\Services\AuxiliaryScope::enrollmentPredicate($this->db,'m2').')';
        }
        if ($year) $where.=' AND m.id IS NOT NULL';
        if (!empty($filters['q'])) {
            $q=StudentInput::text($filters,'q',100); $q=str_replace(['!','%','_'],['!!','!%','!_'],$q);
            $where.=" AND (CONCAT(p.nombres,' ',p.apellidos) LIKE ? ESCAPE '!' OR p.numero_documento LIKE ? ESCAPE '!' OR e.codigo_estudiante LIKE ? ESCAPE '!')";
            array_push($params,'%'.$q.'%','%'.$q.'%','%'.$q.'%');
        }
        if(isset($filters['discapacidad'])&&$filters['discapacidad']!=='')SchemaVersion::requireCurrent($this->db);
        if (isset($filters['discapacidad']) && $filters['discapacidad']!=='') {
            if(!in_array($filters['discapacidad'],['0','1','sin_dato'],true))throw new HttpException('Filtro de discapacidad inválido.');
            if($filters['discapacidad']==='sin_dato')$where.=' AND e.tiene_discapacidad IS NULL';else{$where.=' AND e.tiene_discapacidad=?';$params[]=(int)$filters['discapacidad'];}
        }
        if (!empty($filters['estado'])) {
            if (!in_array($filters['estado'],['ACTIVO','INACTIVO'],true)) throw new HttpException('Estado de estudiante inválido.');
            $where.=' AND e.estado=?'; $params[]=$filters['estado'];
        }
        foreach (['nivel_id'=>'n.id','grado_id'=>'g.id','seccion_id'=>'s.id'] as $key=>$column) if (!empty($filters[$key])) { $where.=" AND $column=?"; $params[]=StudentInput::id($filters[$key],$key); }
        $from=' FROM estudiantes e JOIN personas p ON p.id=e.persona_id LEFT JOIN matriculas m ON m.estudiante_id=e.id AND m.anio_escolar_id=?';
        if(!$auxiliary)$from.=' AND ('.SchemaVersion::end($this->db).' IS NULL OR '.SchemaVersion::end($this->db).'>=CURRENT_DATE) AND DATE(m.fecha_matricula)<=CURRENT_DATE';
        $from.=' LEFT JOIN anios_escolares y ON y.id=m.anio_escolar_id LEFT JOIN secciones s ON s.id=m.seccion_id LEFT JOIN grados g ON g.id=s.grado_id LEFT JOIN niveles n ON n.id=g.nivel_id';
        $total=(int)$this->query('SELECT COUNT(*) AS total'.$from.$where,$params)[0]['total'];
        $offset=($page-1)*20;
        $rows=$this->query('SELECT e.id,e.codigo_estudiante,e.estado,'.(SchemaVersion::current($this->db)?'e.tiene_discapacidad,e.tipo_discapacidad':'NULL AS tiene_discapacidad,NULL AS tipo_discapacidad').',p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.genero,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion'.$from.$where.' ORDER BY p.apellidos,p.nombres,e.id LIMIT 20 OFFSET '.$offset,$params);
        return ['items'=>$rows,'total'=>$total,'page'=>$page,'page_size'=>20];
    }
    public function detail(int $id): array
    {
        $rows=$this->query('SELECT e.id,e.persona_id,e.codigo_estudiante,e.estado,'.(SchemaVersion::current($this->db)?'e.tiene_discapacidad,e.tipo_discapacidad':'NULL AS tiene_discapacidad,NULL AS tipo_discapacidad').",p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.genero,p.correo,p.telefono FROM estudiantes e JOIN personas p ON p.id=e.persona_id WHERE e.id=? AND e.estado<>'ELIMINADO'",[$id]);
        if (!$rows) throw new HttpException('Estudiante no encontrado.',404);
        $detail=['estudiante'=>$rows[0],
            'apoderados'=>$this->query('SELECT ea.id AS relacion_id,ea.parentesco,ea.es_principal,'.($this->hasGuardianAddress()?'a.direccion':'NULL AS direccion').',a.id AS apoderado_id,p.id AS persona_id,p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.genero,p.correo,p.telefono FROM estudiante_apoderado ea JOIN apoderados a ON a.id=ea.apoderado_id JOIN personas p ON p.id=a.persona_id WHERE ea.estudiante_id=? ORDER BY ea.es_principal DESC,ea.id',[$id]),
            'matriculas'=>$this->query('SELECT '.SchemaVersion::end($this->db).' AS fecha_fin,m.id,m.anio_escolar_id,m.seccion_id,m.fecha_matricula,m.estado,ae.anio,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion FROM matriculas m JOIN anios_escolares ae ON ae.id=m.anio_escolar_id JOIN secciones s ON s.id=m.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id WHERE m.estudiante_id=? ORDER BY ae.anio DESC,m.id',[$id])];
        $detail['revision']=hash('sha256',json_encode($detail));
        return $detail;
    }
    public function teacherDetail(int $id,int $actorId):array
    {
        $year=CurrentSchoolYear::find($this->db);
        if(!$year)throw new HttpException('No hay un año escolar vigente.',409);
        $end=SchemaVersion::end($this->db);
        $allowed=$this->query("SELECT m.id FROM matriculas m WHERE m.estudiante_id=? AND m.anio_escolar_id=? AND m.estado='MATRICULADO' AND DATE(m.fecha_matricula)<=CURRENT_DATE AND ($end IS NULL OR $end>=CURRENT_DATE) AND EXISTS (SELECT 1 FROM tutorias t WHERE t.usuario_id=? AND t.seccion_id=m.seccion_id AND t.anio_escolar_id=m.anio_escolar_id".(SchemaVersion::current($this->db)?' AND t.finalizado_en IS NULL':'').')',[$id,$year['id'],$actorId]);
        if(!$allowed)throw new HttpException('Estudiante no autorizado.',403);
        $detail=$this->detail($id);
        $ids=array_column($allowed,'id');$detail['matriculas']=array_values(array_filter($detail['matriculas'],fn($m)=>in_array($m['id'],$ids)));
        unset($detail['revision']);
        return $detail;
    }
    private function changeSection(int $id,array $change):void
    {
        if(!SchemaVersion::history($this->db))throw new HttpException('Activa la migración de historial de vinculaciones.',409);
        $year=CurrentSchoolYear::find($this->db);if(!$year)throw new HttpException('No hay año vigente.',409);
        $date=Academic::date($change['fecha_efectiva']??null);
        $section=StudentInput::id($change['seccion_id']??null,'sección');
        $rows=$this->query("SELECT * FROM matriculas WHERE estudiante_id=? AND anio_escolar_id=? AND fecha_fin IS NULL FOR UPDATE",[$id,$year['id']]);
        if(count($rows)!==1||$rows[0]['estado']!=='MATRICULADO')throw new HttpException('Se requiere una vinculación activa inequívoca.',409);
        $old=$rows[0];if((int)$old['seccion_id']===$section)return;
        if($date<=substr($old['fecha_matricula'],0,10)||$date>date('Y-m-d')||$date>$year['fecha_fin'])throw new HttpException('La fecha efectiva debe ser posterior al inicio de la vinculación y no futura.',422);
        if(!$this->query('SELECT seccion_id FROM secciones_periodos WHERE seccion_id=? AND anio_escolar_id=? AND estado=1 FOR UPDATE',[$section,$year['id']]))throw new HttpException('La nueva sección no está habilitada.',422);
        if($this->query('SELECT a.id FROM asistencias a JOIN calendario_escolar c ON c.id=a.calendario_escolar_id WHERE a.matricula_id=? AND c.fecha>=? LIMIT 1 FOR UPDATE',[$old['id'],$date]))throw new HttpException('Existen asistencias en la sección anterior desde la fecha elegida. No se reasignaron; revisa la fecha efectiva.',409);
        if($this->query('SELECT id FROM matriculas WHERE estudiante_id=? AND anio_escolar_id=? AND id<>? AND (fecha_fin IS NULL OR fecha_fin>=?) FOR UPDATE',[$id,$year['id'],$old['id'],$date]))throw new HttpException('La fecha se superpone a otra vinculación.',409);
        $end=(new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
        $this->execute('UPDATE matriculas SET fecha_fin=? WHERE id=?',[$end,$old['id']]);
        $this->execute("INSERT INTO matriculas(estudiante_id,seccion_id,anio_escolar_id,fecha_matricula,estado) VALUES (?,?,?,?,'MATRICULADO')",[$id,$section,$year['id'],$date.' 00:00:00']);
    }
    private function hasGuardianAddress():bool { return \App\Services\StudentImportPlan::addressColumn($this->db); }
    private function saveGuardianAddress(int $id,array $input):void
    {
        $address=StudentInput::text($input,'direccion',255,false);
        if($address===null)return; // Una dirección vacía no borra la dirección existente.
        if(!$this->hasGuardianAddress())throw new HttpException('Activa la migración de dirección de apoderados.',409);
        $rows=$this->query('SELECT direccion FROM apoderados WHERE id=? FOR UPDATE',[$id]);
        $before=$rows[0]['direccion']??null;
        if($address===$before)return;
        if((array_key_exists('direccion_anterior',$input)&&$input['direccion_anterior']!==$before)||($before!==null&&$before!==''&&!array_key_exists('direccion_anterior',$input)))throw new HttpException('La dirección del apoderado cambió. Busca nuevamente su documento antes de guardar.',409);
        $this->execute('UPDATE apoderados SET direccion=? WHERE id=?',[$address,$id]);
    }
    public function guardian(string $type, string $number): ?array
    {
        $rows=$this->query('SELECT p.id AS persona_id,p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.genero,p.correo,p.telefono,'.($this->hasGuardianAddress()?'a.direccion':'NULL AS direccion').',a.id AS apoderado_id FROM personas p LEFT JOIN apoderados a ON a.persona_id=p.id WHERE p.numero_documento=?',[$number]);
        if (!$rows) return null;
        if (mb_strtolower(trim($rows[0]['tipo_documento']))!==mb_strtolower(trim($type))) throw new HttpException('Ese número ya está registrado con otro tipo de documento. El esquema exige números únicos entre todos los tipos.',409);
        return $rows[0];
    }
    public function sheet(int $id):array
    {
        $data=$this->detail($id);
        $data['codigos_qr']=$this->query('SELECT id,activo,generado_en FROM codigos_qr WHERE estudiante_id=? ORDER BY id',[$id]);
        return $data;
    }
    private function atomic(callable $operation, bool $dryRun=false)
    {
        // Como el esquema no especifica un motor, se rechazan escrituras si no se pueden revertir.
        $engines=$this->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('personas','estudiantes','apoderados','estudiante_apoderado','matriculas','anios_escolares','secciones','grados','niveles')");
        if (count($engines)!==9 || array_filter($engines,fn($row)=>strtoupper($row['ENGINE'] ?? '')!=='INNODB')) throw new HttpException('El registro requiere tablas InnoDB para garantizar la transacción. Revisa la configuración con el administrador.',503);
        $this->db->beginTransaction();
        try { $result=$operation(); if($dryRun)$this->db->rollBack();else $this->db->commit(); return $result; }
        catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($error instanceof PDOException && (($error->errorInfo[0] ?? '')==='23000' || in_array($error->errorInfo[1] ?? 0,[1205,1213],true))) throw new HttpException('Existe un documento, código o relación duplicada, o hubo un cambio simultáneo. Revisa los datos e inténtalo nuevamente.',409);
            throw $error;
        }
    }
    private function insertPerson(array $person): int
    {
        StudentInput::validateSex($person);
        $this->execute('INSERT INTO personas (nombres,apellidos,tipo_documento,numero_documento,genero,correo,telefono) VALUES (?,?,?,?,?,?,?)',array_values($person));
        return (int)$this->db->lastInsertId();
    }
    private function academic(array $m): void
    {
        $years=$this->query('SELECT estado,fecha_inicio,fecha_fin FROM anios_escolares WHERE id=? FOR UPDATE',[$m['anio_escolar_id']]);
        if (!$years || (int)$years[0]['estado']!==1 || $years[0]['fecha_fin']<date('Y-m-d') || $years[0]['fecha_inicio']>$years[0]['fecha_fin']) throw new HttpException('El año escolar no admite nuevas matrículas.');
        $sections=$this->query('SELECT s.id FROM secciones s JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id WHERE s.id=? AND g.id=? AND n.id=? FOR UPDATE',[$m['seccion_id'],$m['grado_id'],$m['nivel_id']]);
        if (SchemaVersion::current($this->db) && !$this->query('SELECT seccion_id FROM secciones_periodos WHERE seccion_id=? AND anio_escolar_id=? AND estado=1 FOR UPDATE',[$m['seccion_id'],$m['anio_escolar_id']]))throw new HttpException('La sección no está habilitada en este periodo escolar.');
        if (!$sections) throw new HttpException('La sección no corresponde al grado y nivel seleccionados.');
    }
    private function resolveGuardian(array $person): int
    {
        $rows=$this->query('SELECT * FROM personas WHERE numero_documento=? FOR UPDATE',[$person['numero_documento']]);
        $this->guardian($person['tipo_documento'],$person['numero_documento']);
        if ($rows) {
            $existing=$rows[0]; $differences=[];
            foreach ($person as $key=>$value) {
                // No se solicita el género del apoderado; el valor omitido se conserva.
                if (in_array($key,['genero','correo'],true) && $value===null) continue;
                $before=$existing[$key]===null || trim($existing[$key])==='' ? null : trim($existing[$key]);
                $equal=$key==='tipo_documento' ? mb_strtolower($before ?? '')===mb_strtolower($value ?? '') : $before===$value;
                if (!$equal) $differences[]=$key;
            }
            if ($differences) throw new HttpException('Los datos del apoderado difieren de la persona existente. Busca el documento y revisa los campos; no se sobrescribió información compartida.',409,['campos'=>$differences]);
            $personaId=(int)$existing['id'];
        } else {
            if ($person['telefono']===null) throw new HttpException('Introduce el teléfono del nuevo apoderado.');
            $personaId=$this->insertPerson($person);
        }
        $rows=$this->query('SELECT id FROM apoderados WHERE persona_id=? FOR UPDATE',[$personaId]);
        if ($rows) return (int)$rows[0]['id'];
        $this->execute('INSERT INTO apoderados (persona_id) VALUES (?)',[$personaId]); return (int)$this->db->lastInsertId();
    }
    public function create(array $input,bool $import=false): array
    {
        $data=StudentInput::integral($input,true,$import);
        return $this->atomic(function () use ($data,$input) {
            if(isset($data['matricula']))$this->academic($data['matricula']);
            if ($this->query('SELECT id FROM personas WHERE numero_documento=?',[$data['persona']['numero_documento']])) throw new HttpException('El documento del estudiante ya pertenece a una persona registrada. No se creó un duplicado.',409);
            if ($this->query('SELECT id FROM estudiantes WHERE codigo_estudiante=?',[$data['codigo']])) throw new HttpException('El código del estudiante ya existe.',409);
            $personaId=$this->insertPerson($data['persona']);
            $this->execute("INSERT INTO estudiantes (persona_id,codigo_estudiante,estado) VALUES (?,?,'ACTIVO')",[$personaId,$data['codigo']]); $studentId=(int)$this->db->lastInsertId();
            if(!SchemaVersion::current($this->db) && $data['discapacidad']['tiene_discapacidad']!==null)SchemaVersion::requireCurrent($this->db);
            if(SchemaVersion::current($this->db))$this->execute('UPDATE estudiantes SET tiene_discapacidad=?,tipo_discapacidad=? WHERE id=?',[...array_values($data['discapacidad']),$studentId]);
            if($data['apoderado']){
            $guardianId=$this->resolveGuardian($data['apoderado']);$this->saveGuardianAddress($guardianId,$input['apoderado']);
            $this->execute('INSERT INTO estudiante_apoderado (estudiante_id,apoderado_id,parentesco,es_principal) VALUES (?,?,?,1)',[$studentId,$guardianId,$data['parentesco']]);
            }
            if(isset($data['matricula'])){
            $m=$data['matricula'];
            $this->execute("INSERT INTO matriculas (estudiante_id,seccion_id,anio_escolar_id,estado) VALUES (?,?,?,'MATRICULADO')",[$studentId,$m['seccion_id'],$m['anio_escolar_id']]);}
            return $this->detail($studentId);
        });
    }
    /** La vista previa solo consulta; al confirmar se vuelve a planificar con bloqueos antes de guardar. */
    public function importBatch(array $items,bool $preview,?string $revision=null):array
    {
        $plan=new \App\Services\StudentImportPlan($this->db);
        if($preview){
            $this->db->exec('START TRANSACTION READ ONLY');
            try{$result=$plan->build($items);$this->db->commit();}
            catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        }else{
            $result=$this->atomic(function()use($plan,$items,$revision){
                $current=$plan->build($items,true);
                if(!$revision||!hash_equals($current['revision'],$revision))throw new HttpException('Los datos cambiaron o falta la validación previa. Vuelve a validar el archivo.',409);
                if($current['errores'])throw new HttpException('La importación contiene conflictos; no se guardaron cambios.',422,['filas'=>$current['errores']]);
                $plan->apply($current);return $current;
            });
        }
        unset($result['operations']);$result['previsualizacion']=$preview;return $result;
    }
    private function lockStudent(int $id, string $revision): array
    {
        $rows=$this->query('SELECT id,persona_id,estado FROM estudiantes WHERE id=? FOR UPDATE',[$id]);
        if (!$rows) throw new HttpException('Estudiante no encontrado.',404);
        $this->query('SELECT id FROM personas WHERE id=? FOR UPDATE',[$rows[0]['persona_id']]);
        $this->query('SELECT id FROM estudiante_apoderado WHERE estudiante_id=? FOR UPDATE',[$id]);
        $current=$this->detail($id);
        if (!hash_equals($current['revision'],$revision)) throw new HttpException('La información cambió desde que abriste el formulario. Consulta el detalle actualizado antes de guardar.',409);
        return $current;
    }
    public function update(int $id, array $input): array
    {
        $data=StudentInput::integral($input,false);
        return $this->atomic(function () use ($id,$data,$input) {
            $current=$this->lockStudent($id,$data['revision']); if(isset($data['cambio_seccion']))$this->changeSection($id,$data['cambio_seccion']); StudentInput::validateSex($data['persona'],$current['estudiante']); $personaId=(int)$current['estudiante']['persona_id'];
            if (count(array_filter($current['apoderados'],fn($guardian)=>(int)$guardian['es_principal']===1))>1) throw new HttpException('Existen varios apoderados principales. Revisa esas relaciones antes de editar; no se eligió uno automáticamente.',409);
            $changed=false;
            foreach ($data['persona'] as $key=>$value) if (($current['estudiante'][$key] ?? null)!==$value) $changed=true;
            if ($changed && ($this->query('SELECT id FROM usuarios WHERE persona_id=?',[$personaId]) || $this->query('SELECT id FROM apoderados WHERE persona_id=?',[$personaId]))) throw new HttpException('Esta persona también está vinculada a una cuenta o apoderado. Su información compartida requiere revisión; no se actualizó.',409);
            $this->execute('UPDATE personas SET nombres=?,apellidos=?,tipo_documento=?,numero_documento=?,genero=?,correo=?,telefono=? WHERE id=?',array_merge(array_values($data['persona']),[$personaId]));
            // Al editar datos personales se conservan los códigos de estudiante independientes.
            if($data['actualiza_discapacidad']&&!SchemaVersion::current($this->db)&&$data['discapacidad']['tiene_discapacidad']!==null)SchemaVersion::requireCurrent($this->db);
            if($data['actualiza_discapacidad']&&SchemaVersion::current($this->db))$this->execute('UPDATE estudiantes SET tiene_discapacidad=?,tipo_discapacidad=? WHERE id=?',[...array_values($data['discapacidad']),$id]);
            if($data['apoderado']){
            $guardianId=$this->resolveGuardian($data['apoderado']);$this->saveGuardianAddress($guardianId,$input['apoderado']);
            $this->execute('UPDATE estudiante_apoderado SET es_principal=0 WHERE estudiante_id=?',[$id]);
            $relation=$this->query('SELECT id FROM estudiante_apoderado WHERE estudiante_id=? AND apoderado_id=?',[$id,$guardianId]);
            if ($relation) $this->execute('UPDATE estudiante_apoderado SET parentesco=?,es_principal=1 WHERE id=?',[$data['parentesco'],$relation[0]['id']]);
            else $this->execute('INSERT INTO estudiante_apoderado (estudiante_id,apoderado_id,parentesco,es_principal) VALUES (?,?,?,1)',[$id,$guardianId,$data['parentesco']]);
            }
            return $this->detail($id);
        });
    }
    public function deactivate(int $id, string $revision): array
    {
        return $this->atomic(function () use ($id,$revision) {
            $current=$this->lockStudent($id,$revision);
            if ($current['estudiante']['estado']!=='ACTIVO') throw new HttpException('Solo se puede desactivar un estudiante ACTIVO.',409);
            $this->execute("UPDATE estudiantes SET estado='INACTIVO' WHERE id=?",[$id]);
            return $this->detail($id);
        });
    }
    public function archive(int $id, string $revision, int $actorId): array
    {
        $engines=$this->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('usuarios','roles')");
        if(count($engines)!==2 || array_filter($engines,fn($row)=>strtoupper($row['ENGINE'] ?? '')!=='INNODB')) throw new HttpException('La eliminación requiere tablas InnoDB.',503);
        return $this->atomic(function () use ($id,$revision,$actorId) {
            // Mismo orden de bloqueo que usuarios y gestión académica para evitar cambios de permisos durante la operación.
            $this->query('SELECT id FROM roles ORDER BY id FOR UPDATE');
            $actor=$this->query('SELECT u.estado,r.nombre FROM usuarios u JOIN roles r ON r.id=u.rol_id WHERE u.id=? FOR UPDATE',[$actorId]);
            if(!$actor || (int)$actor[0]['estado']!==1 || strtoupper($actor[0]['nombre'])!=='ADMINISTRADOR') throw new HttpException('Tu cuenta ya no puede eliminar estudiantes.',403);
            $current=$this->lockStudent($id,$revision);
            $personId=(int)$current['estudiante']['persona_id'];
            $this->execute("UPDATE estudiantes SET estado='ELIMINADO' WHERE id=?",[$id]);
            return ['eliminado'=>true];
        });
    }

}
