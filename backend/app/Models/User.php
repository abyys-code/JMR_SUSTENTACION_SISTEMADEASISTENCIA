<?php
namespace App\Models;
use App\Services\SchemaVersion;
use App\Core\Database;
use App\Core\HttpException;
use App\Services\StudentInput;
use PDO;
use PDOException;
class User extends BaseModel
{
    public function __construct(?PDO $connection = null) { $this->db = $connection ?? Database::getConnection(); }
    private function find(string $column, $value): ?array
    {
        $version=SchemaVersion::accountVersion($this->db)?'u.version_acceso':'0 AS version_acceso';
        $stmt = $this->db->prepare("SELECT u.id, u.password_hash, u.estado, $version, p.nombres, p.apellidos, r.nombre AS rol FROM usuarios u JOIN personas p ON p.id=u.persona_id JOIN roles r ON r.id=u.rol_id WHERE u.$column = ? LIMIT 1");
        $stmt->execute([$value]);
        return $stmt->fetch() ?: null;
    }
    public function byUsername(string $name): ?array { return $this->find('username', $name); }
    public function byId(int $id): ?array { return $this->find('id', $id); }
    private function hasLastAccess():bool
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='usuarios' AND COLUMN_NAME='ultimo_acceso_en'")->fetchColumn()===1;
    }
    public function recordLogin(int $id):void
    {
        // Compatibilidad hasta aplicar la migración aprobada por separado.
        if(!$this->hasLastAccess())return;
        $this->execute('UPDATE usuarios SET ultimo_acceso_en=? WHERE id=?',[gmdate('Y-m-d H:i:s'),$id]);
    }
    public static function publicData(array $user): array
    {
        return ['id' => (int)$user['id'], 'nombre' => $user['nombres'] . ' ' . $user['apellidos'], 'rol' => strtoupper($user['rol'])];
    }
    public static function enabled(?array $user): bool
    {
        return $user && (int)$user['estado'] === 1 && in_array(strtoupper($user['rol']), ['ADMINISTRADOR', 'AUXILIAR', 'DOCENTE'], true);
    }
    public static function credentialVersion(array $user): string
    {
        return hash('sha256',$user['password_hash'].'|'.strtoupper($user['rol']).'|'.($user['version_acceso']??0));
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt=$this->db->prepare($sql); $stmt->execute($params); return $stmt->fetchAll();
    }
    private function execute(string $sql, array $params = []): void { $stmt=$this->db->prepare($sql); $stmt->execute($params); }
    public function roles(): array
    {
        return $this->rows("SELECT id,nombre FROM roles WHERE UPPER(nombre) IN ('ADMINISTRADOR','AUXILIAR','DOCENTE') ORDER BY nombre");
    }
    public function listing(array $filters, bool $teachers = false): array
    {
        $params=[]; $where=' WHERE '.$this->stateFilter($filters);
        if ($teachers) $where.=" AND UPPER(r.nombre)='DOCENTE'";
        if (!empty($filters['rol_id'])) { $where.=' AND r.id=?'; $params[]=StudentInput::id($filters['rol_id'],'rol'); }
        if (!empty($filters['q'])) {
            $q=StudentInput::text($filters,'q',100); $q=str_replace(['!','%','_'],['!!','!%','!_'],$q);
            $where.=" AND (CONCAT(p.nombres,' ',p.apellidos) LIKE ? ESCAPE '!' OR u.username LIKE ? ESCAPE '!' OR p.numero_documento LIKE ? ESCAPE '!' OR p.correo LIKE ? ESCAPE '!')";
            for ($i=0;$i<4;$i++) $params[]='%'.$q.'%';
        }
        $page=isset($filters['page']) ? StudentInput::id($filters['page'],'página') : 1;
        $from=' FROM usuarios u JOIN personas p ON p.id=u.persona_id JOIN roles r ON r.id=u.rol_id';
        $total=(int)$this->rows('SELECT COUNT(*) AS total'.$from.$where,$params)[0]['total'];
        $page=min($page,max(1,(int)ceil($total/20)));
        $items=$this->rows('SELECT '.($this->hasLastAccess()?"DATE_FORMAT(u.ultimo_acceso_en,'%Y-%m-%dT%H:%i:%sZ')":"NULL").' AS ultimo_acceso_en,u.id,u.username,u.estado,r.nombre AS rol,p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.correo,(SELECT COUNT(*) FROM asignaciones_docentes ad WHERE ad.usuario_id=u.id) AS asignaciones,(SELECT COUNT(*) FROM tutorias t WHERE t.usuario_id=u.id) AS tutorias'.$from.$where.' ORDER BY p.apellidos,p.nombres,u.id LIMIT 20 OFFSET '.(($page-1)*20),$params);
        $totals=$this->rows("SELECT COUNT(*) AS total,COALESCE(SUM(u.estado=1),0) AS activos,COALESCE(SUM(UPPER(r.nombre)='DOCENTE'),0) AS docentes FROM usuarios u JOIN roles r ON r.id=u.rol_id WHERE u.estado IN (0,1,2)")[0];
        return ['items'=>$items,'total'=>$total,'page'=>$page,'page_size'=>20,'resumen'=>$totals];
    }
    public function detail(int $id, bool $teachers = false,bool $archived=false): array
    {
        $rows=$this->rows('SELECT u.id,u.persona_id,u.rol_id,u.username,u.estado,r.nombre AS rol,p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.genero,p.correo,p.telefono FROM usuarios u JOIN personas p ON p.id=u.persona_id JOIN roles r ON r.id=u.rol_id WHERE u.id=?'.($archived?'':' AND u.estado<>2'),[$id]);
        if (!$rows || ($teachers && strtoupper($rows[0]['rol'])!=='DOCENTE')) throw new HttpException('Cuenta no encontrada.',404);
        $data=['usuario'=>$rows[0],
            'asignaciones'=>$this->rows('SELECT ad.id,ad.finalizado_en,ae.anio,c.nombre AS curso,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion FROM asignaciones_docentes ad JOIN cursos c ON c.id=ad.curso_id JOIN secciones s ON s.id=ad.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id JOIN anios_escolares ae ON ae.id=ad.anio_escolar_id WHERE ad.usuario_id=? ORDER BY ae.anio DESC,ad.id',[$id]),
            'tutorias'=>$this->rows('SELECT t.id,t.anio_escolar_id,t.seccion_id,'.(SchemaVersion::current($this->db)?'t.finalizado_en':'NULL AS finalizado_en').',ae.anio,n.nombre AS nivel,g.nombre AS grado,s.nombre AS seccion FROM tutorias t JOIN secciones s ON s.id=t.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id JOIN anios_escolares ae ON ae.id=t.anio_escolar_id WHERE t.usuario_id=? ORDER BY ae.anio DESC,t.id',[$id])];
        $data['persona_compartida']=(bool)($this->rows('SELECT id FROM estudiantes WHERE persona_id=?',[$rows[0]['persona_id']]) || $this->rows('SELECT id FROM apoderados WHERE persona_id=?',[$rows[0]['persona_id']]));
        // La revisión cambia al reemplazar la contraseña sin devolver el hash almacenado.
        $credential=$this->byId($id);
        $data['revision']=hash_hmac('sha256',json_encode($data).'|'.$credential['version_acceso'],$credential['password_hash']);
        return $data;
    }
    public function person(string $type, string $document): ?array
    {
        $rows=$this->rows('SELECT p.id,p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.genero,p.correo,p.telefono,u.id AS usuario_id,u.estado AS usuario_estado FROM personas p LEFT JOIN usuarios u ON u.persona_id=p.id WHERE p.numero_documento=?',[$document]);
        if (!$rows) return null;
        if (mb_strtolower(trim($rows[0]['tipo_documento']))!==mb_strtolower(trim($type))) throw new HttpException('Ese número ya existe con otro tipo de documento. Revisa la persona registrada.',409);
        return $rows[0];
    }
    private function input(array $input, bool $create): array
    {
        if (!isset($input['persona']) || !is_array($input['persona'])) throw new HttpException('Completa los datos personales.');
        if (array_key_exists('estado',$input)) throw new HttpException('Utiliza la operación de estado para activar o desactivar una cuenta.');
        if (isset($input['asignaciones']) || isset($input['tutorias'])) throw new HttpException('Las asignaciones y tutorías no se modifican con este formulario.');
        $data=['persona'=>StudentInput::person($input['persona']),'username'=>StudentInput::text($input,'username',50),'rol_id'=>StudentInput::id($input['rol_id']??null,'rol'),'tutoria'=>$input['tutoria']??null];
        $password=$input['password']??null;
        if ($create || ($password!==null && $password!=='')) {
            // PASSWORD_DEFAULT usa bcrypt en PHP compatible: rechazar contraseñas de más de 72 bytes.
            if (!is_string($password) || trim($password)==='' || mb_strlen($password)<6 || strlen($password)>72 || strpos($password,"\0")!==false) throw new HttpException('La contraseña debe tener al menos 6 caracteres y un máximo de 72 bytes.');
            if (!is_string($input['password_confirmation']??null) || !hash_equals($password,$input['password_confirmation'])) throw new HttpException('La confirmación de contraseña no coincide.');
            $data['password']=$password;
        } else $data['password']=null;
        if (!$create) $data['revision']=StudentInput::text($input,'revision',64);
        $data['current_password']=$input['current_password']??null;
        return $data;
    }
    private function atomic(int $actorId, callable $operation)
    {
        $engines=$this->rows("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('personas','usuarios','roles')");
        if (count($engines)!==3 || array_filter($engines,fn($row)=>strtoupper($row['ENGINE']??'')!=='INNODB')) throw new HttpException('La gestión de cuentas requiere tablas InnoDB.',503);
        $this->db->beginTransaction();
        try {
            // Los bloqueos compartidos de roles ordenan los cambios y protegen al último administrador.
            $this->rows("SELECT id FROM roles WHERE UPPER(nombre) IN ('ADMINISTRADOR','AUXILIAR','DOCENTE') ORDER BY id FOR UPDATE");
            $actor=$this->rows('SELECT u.estado,r.nombre FROM usuarios u JOIN roles r ON r.id=u.rol_id WHERE u.id=? FOR UPDATE',[$actorId]);
            if (!$actor || (int)$actor[0]['estado']!==1 || strtoupper($actor[0]['nombre'])!=='ADMINISTRADOR') throw new HttpException('Tu cuenta ya no puede administrar usuarios.',403);
            $data=$operation(); $this->db->commit(); return $data;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($e instanceof PDOException && (($e->errorInfo[0]??'')==='23000' || in_array($e->errorInfo[1]??0,[1205,1213],true))) throw new HttpException('Documento o usuario duplicado, relación incompatible o cambio simultáneo. Revisa los datos y vuelve a intentarlo.',409);
            throw $e;
        }
    }
    private function role(int $id, bool $teachers): string
    {
        $rows=$this->rows('SELECT nombre FROM roles WHERE id=?',[$id]);
        $name=$rows ? strtoupper($rows[0]['nombre']) : '';
        if (!in_array($name,['ADMINISTRADOR','AUXILIAR','DOCENTE'],true) || ($teachers && $name!=='DOCENTE')) throw new HttpException('Selecciona un rol permitido para esta operación.');
        return $name;
    }
    private function lockAccount(int $id, string $revision, bool $teachers, bool $archived=false): array
    {
        $rows=$this->rows('SELECT persona_id FROM usuarios WHERE id=? FOR UPDATE',[$id]);
        if (!$rows) throw new HttpException('Cuenta no encontrada.',404);
        $this->rows('SELECT id FROM personas WHERE id=? FOR UPDATE',[$rows[0]['persona_id']]);
        $data=$this->detail($id,$teachers,$archived);
        if (!hash_equals($data['revision'],$revision)) throw new HttpException('La cuenta cambió desde que la abriste. Consulta su detalle actualizado antes de guardar.',409);
        return $data;
    }
    private function protectAdmin(array $current, string $nextRole, bool $nextActive, int $actorId): void
    {
        $u=$current['usuario'];
        if ((int)$u['id']===$actorId && (!$nextActive || $nextRole!=='ADMINISTRADOR')) throw new HttpException('No puedes desactivar tu propia cuenta ni retirar tu propio rol administrativo.',409);
        if (strtoupper($u['rol'])==='ADMINISTRADOR' && (int)$u['estado']===1 && (!$nextActive || $nextRole!=='ADMINISTRADOR')) {
            $active=$this->rows("SELECT u.id FROM usuarios u JOIN roles r ON r.id=u.rol_id WHERE UPPER(r.nombre)='ADMINISTRADOR' AND u.estado=1 FOR UPDATE");
            if (count($active)<=1) throw new HttpException('Debe permanecer al menos un administrador habilitado.',409);
        }
    }
    public function create(array $input, int $actorId, bool $teachers = false): array
    {
        $data=$this->input($input,true);
        return $this->atomic($actorId,function() use($data,$teachers) {
            $this->role($data['rol_id'],$teachers);
            $p=$data['persona'];
            $this->person($p['tipo_documento'],$p['numero_documento']);
            $rows=$this->rows('SELECT * FROM personas WHERE numero_documento=? FOR UPDATE',[$p['numero_documento']]);
            if ($rows) {
                $existing=$rows[0]; $conflicts=[];
                foreach($p as $key=>$value) {
                    $before=$existing[$key]===null || trim($existing[$key])==='' ? null : trim($existing[$key]);
                    if (($key==='tipo_documento' ? mb_strtolower($before??'')!==mb_strtolower($value??'') : $before!==$value)) $conflicts[]=$key;
                }
                if ($conflicts) throw new HttpException('Los datos no coinciden con la persona existente. Busca el documento y revisa la información; no se sobrescribieron sus datos.',409,['campos'=>$conflicts]);
                $personaId=(int)$existing['id'];
                if ($this->rows('SELECT id FROM usuarios WHERE persona_id=?',[$personaId])) throw new HttpException('Esta persona ya tiene una cuenta de acceso.',409);
            } else {
                StudentInput::validateSex($p);
                $this->execute('INSERT INTO personas (nombres,apellidos,tipo_documento,numero_documento,genero,correo,telefono) VALUES (?,?,?,?,?,?,?)',array_values($p));
                $personaId=(int)$this->db->lastInsertId();
            }
            $this->execute('INSERT INTO usuarios (persona_id,rol_id,username,password_hash,estado) VALUES (?,?,?,?,1)',[$personaId,$data['rol_id'],$data['username'],password_hash($data['password'],PASSWORD_DEFAULT)]);
            $userId=(int)$this->db->lastInsertId();$this->syncTutoria($userId,$data['tutoria']);
            return $this->detail($userId,$teachers);
        });
    }
    public function update(int $id, array $input, int $actorId, bool $teachers = false): array
    {
        $data=$this->input($input,false);
        return $this->atomic($actorId,function() use($id,$data,$actorId,$teachers) {
            $current=$this->lockAccount($id,$data['revision'],$teachers);
            if($id===$actorId&&$data['password']!==null){
                \App\Core\LoginLimiter::attempt('own-password:'.$actorId);
                $password=$data['current_password']??null;
                $row=$this->byId($id);
                if(!is_string($password)||$password===''||strlen($password)>1024||!password_verify($password,$row['password_hash']))throw new HttpException('La contraseña actual no es correcta.',422);
            }
            StudentInput::validateSex($data['persona'],$current['usuario']);
            $nextRole=$this->role($data['rol_id'],$teachers);
            $this->protectAdmin($current,$nextRole,(int)$current['usuario']['estado']===1,$actorId);
            if (strtoupper($current['usuario']['rol'])==='DOCENTE' && $nextRole!=='DOCENTE' && ($current['asignaciones'] || $current['tutorias'])) throw new HttpException('Este docente conserva asignaciones o tutorías. No puede cambiar de rol sin revisar esas relaciones.',409);
            $changed=false; foreach($data['persona'] as $key=>$value) if (($current['usuario'][$key]??null)!==$value) $changed=true;
            if ($changed && $current['persona_compartida']) throw new HttpException('Los datos personales también pertenecen a un estudiante o apoderado. Requieren una revisión compartida; no se actualizaron.',409);
            $this->execute('UPDATE personas SET nombres=?,apellidos=?,tipo_documento=?,numero_documento=?,genero=?,correo=?,telefono=? WHERE id=?',array_merge(array_values($data['persona']),[$current['usuario']['persona_id']]));
            $this->execute('UPDATE usuarios SET username=?,rol_id=? WHERE id=?',[$data['username'],$data['rol_id'],$id]);
            if ($data['password']!==null) $this->execute('UPDATE usuarios SET password_hash=? WHERE id=?',[password_hash($data['password'],PASSWORD_DEFAULT),$id]);
            $this->syncTutoria($id,$data['tutoria']);
            return $this->detail($id,$teachers);
        });
    }
    private function syncTutoria(int $userId,$input):void
    {
        if($input===null)return;
        SchemaVersion::requireCurrent($this->db);
        if(!is_array($input))throw new HttpException('Tutoría inválida.');
        $year=StudentInput::id($input['anio_escolar_id']??null,'año escolar');
        $years=$this->rows('SELECT estado,fecha_fin FROM anios_escolares WHERE id=? FOR UPDATE',[$year]);
        if(!$years||(int)$years[0]['estado']!==1||$years[0]['fecha_fin']<date('Y-m-d'))throw new HttpException('Selecciona un año escolar abierto para la tutoría.');
        $user=$this->byId($userId);if(strtoupper($user['rol'])!=='DOCENTE')throw new HttpException('Solo los docentes pueden tener tutoría.');
        $section=empty($input['seccion_id'])?null:StudentInput::id($input['seccion_id'],'sección');
        if($section){
            $valid=$this->rows("SELECT s.id,g.nivel_id FROM secciones s JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id JOIN secciones_periodos sp ON sp.seccion_id=s.id WHERE s.id=? AND sp.anio_escolar_id=? AND sp.estado=1 AND LOWER(n.nombre) IN ('primaria','secundaria') FOR UPDATE",[$section,$year]);
            if(!$valid)throw new HttpException('La tutoría requiere una sección de Primaria o Secundaria habilitada en ese año.');
            $other=$this->rows('SELECT usuario_id FROM tutorias WHERE seccion_id=? AND anio_escolar_id=? AND finalizado_en IS NULL FOR UPDATE',[$section,$year]);
            if($other&&(int)$other[0]['usuario_id']!==$userId)throw new HttpException('Esta sección ya tiene tutor. Retira su tutoría antes de reasignarla.',409);
        }
        $level=$section?(int)$valid[0]['nivel_id']:StudentInput::id($input['nivel_id']??null,'nivel');
        if(isset($input['nivel_id'])&&StudentInput::id($input['nivel_id'],'nivel')!==$level)throw new HttpException('La sección no pertenece al nivel de tutoría.');
        $active=$this->rows("SELECT t.id,t.seccion_id FROM tutorias t JOIN secciones s ON s.id=t.seccion_id JOIN grados g ON g.id=s.grado_id WHERE t.usuario_id=? AND t.anio_escolar_id=? AND t.finalizado_en IS NULL AND g.nivel_id=? FOR UPDATE",[$userId,$year,$level]);
        if(count($active)>1)throw new HttpException('Este docente tiene varias tutorías en el nivel. Requiere revisión individual para conservar sus asignaciones.',409);
        if(count($active)===1&&(int)$active[0]['seccion_id']===$section)return;
        foreach($active as $row)$this->execute('UPDATE tutorias SET finalizado_en=NOW() WHERE id=?',[$row['id']]);
        if($section)$this->execute('INSERT INTO tutorias (usuario_id,seccion_id,anio_escolar_id) VALUES (?,?,?)',[$userId,$section,$year]);
    }
    public function setState(int $id, array $input, int $actorId, bool $teachers = false): array
    {
        $this->requireAccountVersion();
        if (!is_bool($input['estado']??null)) throw new HttpException('Indica si la cuenta debe estar habilitada.');
        $revision=StudentInput::text($input,'revision',64);
        return $this->atomic($actorId,function() use($id,$input,$actorId,$teachers,$revision) {
            $current=$this->lockAccount($id,$revision,$teachers);
            $this->protectAdmin($current,strtoupper($current['usuario']['rol']),$input['estado'],$actorId);
            $this->execute('UPDATE usuarios SET estado=?,version_acceso=version_acceso+1 WHERE id=?',[$input['estado'] ? 1 : 0,$id]);
            return $this->detail($id,$teachers);
        });
    }
    public function archive(int $id, array $input, int $actorId, bool $teachers = false): array
    {
        $this->requireAccountVersion();
        $revision=StudentInput::text($input,'revision',64);
        return $this->atomic($actorId,function () use ($id,$revision,$actorId,$teachers) {
            $current=$this->lockAccount($id,$revision,$teachers);
            $this->protectAdmin($current,strtoupper($current['usuario']['rol']),false,$actorId);
            $this->execute('UPDATE usuarios SET estado=2,version_acceso=version_acceso+1 WHERE id=?',[$id]);
            return ['eliminado'=>true];
        });
    }

    public function reactivate(int $id,array $input,int $actorId):array
    {
        $this->requireAccountVersion();
        if(array_key_exists('tutoria',$input))throw new HttpException('Configura la tutoría por separado después de reactivar la cuenta.');
        $data=$this->input($input,false);
        if($data['password']===null)throw new HttpException('Establece una nueva contraseña para reactivar e invalidar accesos anteriores.');
        return $this->atomic($actorId,function()use($id,$data){
            $rows=$this->rows('SELECT persona_id FROM usuarios WHERE id=? FOR UPDATE',[$id]);if(!$rows)throw new HttpException('Cuenta no encontrada.',404);
            $this->rows('SELECT id FROM personas WHERE id=? FOR UPDATE',[$rows[0]['persona_id']]);
            $current=$this->detail($id,false,true);$u=$current['usuario'];
            if(!hash_equals($current['revision'],$data['revision']))throw new HttpException('La cuenta cambió. Busca nuevamente el documento.',409);
            if(!in_array((int)$u['estado'],[0,2],true))throw new HttpException('La cuenta ya está habilitada.',409);
            $role=$this->role($data['rol_id'],false);
            foreach($data['persona'] as $key=>$value)if(($u[$key]??null)!==$value)throw new HttpException('La reactivación conserva los datos de identidad. Edítalos por separado si corresponde.',409);
            if($role!=='DOCENTE'&&(array_filter($current['asignaciones'],fn($a)=>$a['finalizado_en']===null)||array_filter($current['tutorias'],fn($t)=>$t['finalizado_en']===null)))throw new HttpException('La cuenta conserva asignaciones docentes vigentes. Revísalas antes de cambiar de rol.',409);
            $this->execute('UPDATE usuarios SET estado=1,version_acceso=version_acceso+1,username=?,rol_id=?,password_hash=? WHERE id=?',[$data['username'],$data['rol_id'],password_hash($data['password'],PASSWORD_DEFAULT),$id]);
            return $this->detail($id);
        });
    }
    public function activate(int $id,array $input,int $actorId):array
    {
        $this->requireAccountVersion();
        if(array_diff(array_keys($input),['revision']))throw new HttpException('La activación solo admite la revisión de la cuenta.');
        $revision=StudentInput::text($input,'revision',64);
        return $this->atomic($actorId,function()use($id,$revision){
            $current=$this->lockAccount($id,$revision,false,true);
            if(!in_array((int)$current['usuario']['estado'],[0,2],true))throw new HttpException('La cuenta ya está habilitada.',409);
            $this->execute('UPDATE usuarios SET estado=1,version_acceso=version_acceso+1 WHERE id=?',[$id]);
            return $this->detail($id);
        });
    }
    private function stateFilter(array $filters):string
    {
        // Las cuentas archivadas siguen siendo distintas y pueden habilitarse desde el directorio.
        $state=$filters['estado']??'1';
        if(in_array($state,['1',1],true))return 'u.estado=1';
        if(in_array($state,['0',0],true))return 'u.estado IN (0,2)';
        if($state==='')return 'u.estado IN (0,1,2)';
        throw new HttpException('Selecciona un estado de cuenta válido.');
    }
    private function requireAccountVersion():void
    {
        if(!SchemaVersion::accountVersion($this->db))throw new HttpException('Activa la migración de sesiones de cuentas para modificar su estado.',409);
    }
    public function directory(array $filters,bool $teachers=false):array
    {
        $params=[];$where=' WHERE '.$this->stateFilter($filters);
        if($teachers)$where.=" AND UPPER(r.nombre)='DOCENTE'";
        if(!empty($filters['rol_id'])){$where.=' AND r.id=?';$params[]=StudentInput::id($filters['rol_id'],'rol');}
        $q=StudentInput::text($filters,'q',100,false);
        if($q!==null){$value='%'.str_replace(['!','%','_'],['!!','!%','!_'],$q).'%';$where.=" AND (CONCAT(p.nombres,' ',p.apellidos) LIKE ? ESCAPE '!' OR u.username LIKE ? ESCAPE '!' OR p.numero_documento LIKE ? ESCAPE '!' OR p.correo LIKE ? ESCAPE '!')";array_push($params,$value,$value,$value,$value);}
        $year=\App\Services\CurrentSchoolYear::find($this->db);$yearId=$year?(int)$year['id']:0;
        $active=SchemaVersion::current($this->db)?' AND t.finalizado_en IS NULL':'';
        $rows=$this->rows("SELECT p.nombres,p.apellidos,p.tipo_documento,p.numero_documento,p.telefono,p.correo,(SELECT GROUP_CONCAT(CONCAT(n.nombre,' / ',g.nombre,' / ',s.nombre) ORDER BY n.nombre,g.nombre,s.nombre SEPARATOR '; ') FROM tutorias t JOIN secciones s ON s.id=t.seccion_id JOIN grados g ON g.id=s.grado_id JOIN niveles n ON n.id=g.nivel_id WHERE t.usuario_id=u.id AND t.anio_escolar_id=$yearId $active) AS tutoria FROM usuarios u JOIN personas p ON p.id=u.persona_id JOIN roles r ON r.id=u.rol_id".$where.' ORDER BY p.apellidos,p.nombres,u.id LIMIT 10001',$params);
        if(count($rows)>10000)throw new HttpException('Reduce los filtros: el directorio supera 10000 registros.');
        return $rows;
    }

}
