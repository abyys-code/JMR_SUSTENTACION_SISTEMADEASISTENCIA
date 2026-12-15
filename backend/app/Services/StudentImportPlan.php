<?php
namespace App\Services;

use App\Core\HttpException;
use PDO;

/** Planifica desde una lectura coherente, sin modificar la base de datos durante la vista previa. */
class StudentImportPlan
{
    private array $state=[];
    private array $operations=[];
    private int $temporary=-1;
    public function __construct(private PDO $db) {}
    public static function addressColumn(PDO $db):bool
    {
        return (bool)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='apoderados' AND COLUMN_NAME='direccion'")->fetchColumn();
    }
    private static function norm($v):string { return mb_strtolower(preg_replace('/\s+/u',' ',trim((string)$v))); }
    private function add(string $table,array $data):int
    {
        $id=$this->temporary--;$this->state[$table][]=['id'=>$id]+$data;
        $this->operations[]=['table'=>$table,'id'=>$id,'data'=>$data];return $id;
    }
    private function find(string $table,string $field,$value):?array
    {
        foreach($this->state[$table] as $r)if(self::norm($r[$field]??'')===self::norm($value))return $r;return null;
    }
    public function build(array $items,bool $lock=false):array
    {
        $hasAddress=self::addressColumn($this->db);
        foreach(['niveles','grados','secciones','anios_escolares','secciones_periodos','personas','estudiantes','apoderados','estudiante_apoderado','matriculas'] as $t){
            $order=$t==='secciones_periodos'?'seccion_id,anio_escolar_id':'id';
            if($t==='secciones_periodos'&&!SchemaVersion::current($this->db)){$this->state[$t]=$this->db->query('SELECT * FROM '.SchemaVersion::periods($this->db).' sp ORDER BY seccion_id,anio_escolar_id')->fetchAll();continue;}
            $this->state[$t]=$this->db->query("SELECT * FROM $t ORDER BY $order".($lock?' FOR UPDATE':''))->fetchAll();
        }
        $revision=hash('sha256',json_encode([$items,$this->state,$hasAddress,date('Y-m-d')],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        $errors=[];$rows=[];$actions=[];$seen=[];$codes=[];$guardians=[];
        // Reunir los datos parciales compatibles del apoderado antes de planificar las filas.
        foreach($items as $item){
            $g=$item['guardian']??[];$dni=$g['numero_documento']??'';
            if($dni==='')continue;
            foreach($g as $key=>$value){
                if($value===null||$value==='')continue;
                if(isset($guardians[$dni][$key])&&self::norm($guardians[$dni][$key])!==self::norm($value))$errors[]=['fila'=>$item['fila'],'mensaje'=>'Datos contradictorios para un apoderado compartido en el archivo.'];
                $guardians[$dni][$key]=$value;
            }
        }
        foreach($items as $item){
            $row=['fila'=>$item['fila'],'nombre'=>($item['input']['estudiante']['apellidos']??'').', '.($item['input']['estudiante']['nombres']??''),'documento'=>$item['input']['estudiante']['numero_documento']??'','estudiante'=>'rechazar','ubicacion'=>'conservar','apoderado'=>'conservar','relacion'=>'conservar','direccion'=>'conservar','avisos'=>[]];
            try{
                $identityInput=$item['input'];unset($identityInput['estudiante']['codigo_estudiante']);$data=StudentInput::integral($identityInput,true);$person=$data['persona'];$m=$data['matricula'];$doc=$person['numero_documento'];
                $code=trim($item['input']['estudiante']['codigo_estudiante']??'');if($code==='')$code=null;
                $signature=hash('sha256',json_encode($item['input']));
                if(isset($seen[$doc])){
                    if($seen[$doc]['signature']!==$signature || ($seen[$doc]['guardian']??[])!==($item['guardian']??[]))throw new HttpException('Documento repetido con información contradictoria en el archivo.');
                    $row['estudiante']='conservar';$row['avisos'][]='Fila idéntica a la '.$seen[$doc]['fila'].': no se duplicará.';$rows[]=$row;continue;
                }
                $seen[$doc]=['signature'=>$signature,'fila'=>$item['fila'],'guardian'=>$item['guardian']??[]];
                if($code!==null){$key=self::norm($code);if(isset($codes[$key])&&$codes[$key]!==$doc)throw new HttpException('Código repetido para estudiantes diferentes en el archivo.');$codes[$key]=$doc;}
                $year=$this->find('anios_escolares','id',$m['anio_escolar_id']);$section=$this->find('secciones','id',$m['seccion_id']);$grade=$this->find('grados','id',$m['grado_id']);
                if(!$year||(int)$year['estado']!==1||$year['fecha_fin']<date('Y-m-d')||$year['fecha_inicio']>$year['fecha_fin'])throw new HttpException('El año escolar no admite nuevos registros.');
                if(!$section||!$grade||(int)$section['grado_id']!==(int)$grade['id']||(int)$grade['nivel_id']!==(int)$m['nivel_id'])throw new HttpException('La sección no corresponde al grado y nivel.');
                $period=array_filter($this->state['secciones_periodos'],fn($s)=>(int)$s['seccion_id']===(int)$m['seccion_id']&&(int)$s['anio_escolar_id']===(int)$m['anio_escolar_id']&&(int)$s['estado']===1);
                if(!$period)throw new HttpException('La sección no está habilitada para el año seleccionado.');
                $p=$this->find('personas','numero_documento',$doc);$student=$p?$this->find('estudiantes','persona_id',$p['id']):null;
                if($p){
                    if(!$student||$student['estado']!=='ACTIVO')throw new HttpException('El documento pertenece a otra persona o a un estudiante inactivo.');
                    foreach(['tipo_documento','nombres','apellidos'] as $key)if(self::norm($p[$key])!==self::norm($person[$key]))throw new HttpException('Los datos de identidad no coinciden con el estudiante existente.');
                    $id=(int)$student['id'];$row['estudiante']='reutilizar';$row['codigo']=$student['codigo_estudiante'];
                    if($code===null||$code!==$student['codigo_estudiante'])$row['avisos'][]='Se conserva el código de la base de datos: '. $student['codigo_estudiante'].'.';
                    $links=array_values(array_filter($this->state['matriculas'],fn($r)=>(int)$r['estudiante_id']===$id&&(int)$r['anio_escolar_id']===(int)$m['anio_escolar_id']&&($r['fecha_fin']??null)===null));
                    if(count($links)>1||($links&&((int)$links[0]['seccion_id']!==(int)$m['seccion_id']||$links[0]['estado']!=='MATRICULADO')))throw new HttpException('Existe un registro diferente en este año. No se trasladará al estudiante.');
                    $action=$links?'existente':'continuidad';
                }else{
                    StudentInput::validateSex($person);
                    if($code!==null)StudentInput::text($item['input']['estudiante'],'codigo_estudiante',20);
                    if($code===null)throw new HttpException('Estudiante nuevo sin código: completa el código del Excel. No se utilizará el DNI.');
                    if($this->find('estudiantes','codigo_estudiante',$code))throw new HttpException('El código del estudiante ya existe.');
                    $pid=$this->add('personas',$person);$id=$this->add('estudiantes',['persona_id'=>$pid,'codigo_estudiante'=>$code,'estado'=>'ACTIVO']+(SchemaVersion::current($this->db)?$data['discapacidad']:[]));
                    $row['estudiante']='crear';$row['codigo']=$code;$action='nuevo';
                }
                if($action!=='existente'){$this->add('matriculas',['estudiante_id'=>$id,'seccion_id'=>$m['seccion_id'],'anio_escolar_id'=>$m['anio_escolar_id'],'estado'=>'MATRICULADO']);$row['ubicacion']='crear';}
                $g=$item['guardian']??[];
                if(array_filter($g,fn($v)=>$v!==null&&$v!=='')){
                    $g=$guardians[$g['numero_documento']??'']??$g;
                    $this->guardian($id,$doc,$g,$row,$hasAddress);
                }
                $actions[$action]=($actions[$action]??0)+1;
            }catch(HttpException $e){$row['estudiante']='rechazar';$row['avisos'][]=$e->getMessage();$errors[]=['fila'=>$item['fila'],'mensaje'=>$e->getMessage()];}
            $rows[]=$row;
        }
        $revision=hash('sha256',json_encode([$revision,$rows,$actions,$errors,$this->operations],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        return ['revision'=>$revision,'acciones'=>$actions,'total'=>count($items),'errores'=>$errors,'filas'=>$rows,'operations'=>$this->operations];
    }
    private function guardian(int $studentId,string $studentDoc,array $g,array &$row,bool $hasAddress):void
    {
        $warn=function(string $message)use(&$row){$row['apoderado']='advertir';$row['avisos'][]=$message;};
        $doc=$g['numero_documento']??'';
        if(!preg_match('/^[0-9]{8}$/',$doc)){$warn('Apoderado incompleto o DNI inválido: no se creará ni vinculará.');return;}
        if($doc===$studentDoc)throw new HttpException('El estudiante y su apoderado deben ser personas distintas.');
        $existingLinks=array_filter($this->state['estudiante_apoderado'],fn($r)=>(int)$r['estudiante_id']===$studentId&&(int)$r['es_principal']===1);
        if(count($existingLinks)>1){$warn('Varios apoderados principales: se conservan todas las relaciones para revisión.');$row['relacion']='advertir';return;}
        $p=$this->find('personas','numero_documento',$doc);$name=$g['nombre_completo']??'';$phone=$g['telefono']??'';$address=$g['direccion']??'';
        if($phone!==''&&!preg_match('/^[0-9]{9}$/',$phone)){$warn('Teléfono de apoderado inválido: no se creará ni vinculará.');return;}
        if(mb_strlen($address)>255){$warn('Dirección de apoderado superior a 255 caracteres: revisa la fila.');return;}
        $parts=array_map('trim',explode(',',$name));
        if($p){
            if(self::norm($p['tipo_documento'])!=='dni'||($name!==''&&(count($parts)!==2||self::norm($parts[0])!==self::norm($p['apellidos'])||self::norm($parts[1])!==self::norm($p['nombres'])))||($phone!==''&&$phone!==($p['telefono']??''))){$warn('Los datos del apoderado difieren de la persona existente. Se conservan sus datos y relaciones.');return;}
            $pid=(int)$p['id'];$a=$this->find('apoderados','persona_id',$pid);
        }else{
            if(count($parts)!==2||$parts[0]===''||$parts[1]===''||$phone===''){$warn('Apoderado nuevo incompleto: se importará el estudiante sin crear este apoderado.');return;}
            $person=StudentInput::person(['nombres'=>$parts[1],'apellidos'=>$parts[0],'tipo_documento'=>'DNI','numero_documento'=>$doc,'telefono'=>$phone],true);
            $pid=$this->add('personas',$person);$a=null;
        }
        if($address!==''&&!$hasAddress)throw new HttpException('Activa la migración de dirección de apoderados antes de importar estos datos.',409);
        if(!$a){$aid=$this->add('apoderados',['persona_id'=>$pid]+($hasAddress?['direccion'=>$address?:null]:[]));$row['apoderado']='crear';if($address!=='')$row['direccion']='crear';}
        else{
            $aid=(int)$a['id'];$row['apoderado']='reutilizar';
            if($address!==''){
                if(empty($a['direccion'])){
                    $this->operations[]=['address'=>$aid,'value'=>$address];$row['direccion']='crear';
                    foreach($this->state['apoderados'] as &$stored)if((int)$stored['id']===$aid)$stored['direccion']=$address;unset($stored);
                }elseif(self::norm($a['direccion'])!==self::norm($address)){$row['direccion']='advertir';$row['avisos'][]='La dirección difiere de la existente; se conserva la dirección almacenada.';}
            }
        }
        $links=array_values(array_filter($this->state['estudiante_apoderado'],fn($r)=>(int)$r['estudiante_id']===$studentId));
        $principal=array_filter($links,fn($r)=>(int)$r['es_principal']===1);
        if(count($principal)>1){$row['relacion']='advertir';$row['avisos'][]='Varios apoderados principales: se conservan las relaciones para revisión.';return;}
        $same=array_filter($links,fn($r)=>(int)$r['apoderado_id']===$aid);
        if(!$same){$this->add('estudiante_apoderado',['estudiante_id'=>$studentId,'apoderado_id'=>$aid,'parentesco'=>'Apoderado','es_principal'=>$principal?0:1]);$row['relacion']=$principal?'crear adicional':'crear principal';}
        elseif(!$principal){$link=array_values($same)[0];$this->operations[]=['principal'=>(int)$link['id']];$row['relacion']='establecer principal';foreach($this->state['estudiante_apoderado'] as &$r)if((int)$r['id']===(int)$link['id'])$r['es_principal']=1;unset($r);}
    }
    public function apply(array $plan):void
    {
        $ids=[];$fk=['persona_id'=>'personas','estudiante_id'=>'estudiantes','apoderado_id'=>'apoderados'];
        foreach($plan['operations'] as $op){
            if(isset($op['address'])){$id=$op['address'];$s=$this->db->prepare('UPDATE apoderados SET direccion=? WHERE id=?');$s->execute([$op['value'],$id<0?$ids['apoderados'][$id]:$id]);continue;}
            if(isset($op['principal'])){$id=$op['principal'];$s=$this->db->prepare('UPDATE estudiante_apoderado SET es_principal=1 WHERE id=?');$s->execute([$id<0?$ids['estudiante_apoderado'][$id]:$id]);continue;}
            $data=$op['data'];foreach($fk as $key=>$table)if(isset($data[$key])&&$data[$key]<0)$data[$key]=$ids[$table][$data[$key]];
            $s=$this->db->prepare('INSERT INTO '.$op['table'].' ('.implode(',',array_keys($data)).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')');$s->execute(array_values($data));$ids[$op['table']][$op['id']]=(int)$this->db->lastInsertId();
        }
    }
}
