<?php
namespace App\Services;
use PDO;

/** Compatibilidad de solo lectura mientras la migración separada no se haya aplicado. */
class SchemaVersion
{
    private static ?\WeakMap $cache=null;
    public static function current(PDO $db):bool
    {
        self::$cache??=new \WeakMap();
        if(!isset(self::$cache[$db])){
            $q=$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='estudiantes' AND COLUMN_NAME IN ('tiene_discapacidad','tipo_discapacidad')) OR (TABLE_NAME='tutorias' AND COLUMN_NAME='finalizado_en') OR (TABLE_NAME='secciones_periodos' AND COLUMN_NAME='estado'))");
            self::$cache[$db]=(int)$q->fetchColumn()===4;
        }
        return self::$cache[$db];
    }
    public static function periods(PDO $db):string
    {
        return self::current($db)?'secciones_periodos':"(SELECT seccion_id,anio_escolar_id,1 AS estado FROM matriculas UNION SELECT seccion_id,anio_escolar_id,1 AS estado FROM tutorias UNION SELECT seccion_id,anio_escolar_id,1 AS estado FROM asignaciones_docentes)";
    }
    public static function requireCurrent(PDO $db):void
    {
        if(!self::current($db))throw new \App\Core\HttpException('Esta función requiere activar la migración de la nueva estructura. Solicita al administrador que siga las instrucciones del archivo SQL.',409);
    }
    public static function history(PDO $db):bool
    {
        $s=$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='matriculas' AND COLUMN_NAME='fecha_fin'");
        return (int)$s->fetchColumn()===1;
    }
    public static function end(PDO $db,string $alias='m'):string
    {
        return self::history($db)?"$alias.fecha_fin":'NULL';
    }
    public static function accountVersion(PDO $db):bool
    {
        $s=$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='usuarios' AND COLUMN_NAME='version_acceso'");
        return (int)$s->fetchColumn()===1;
    }
}
