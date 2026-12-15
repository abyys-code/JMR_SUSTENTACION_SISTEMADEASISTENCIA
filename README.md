# SIGAE — aplicación actual

La aplicación operativa está en `frontend/` (JavaScript, Vite y Tailwind) y `backend/` (PHP MVC/PDO). Los prototipos Figma/React se retiraron.

El despliegue definitivo utiliza **una única Amazon EC2 Linux con Docker Compose**: frontend compilado y PHP/Apache en `app`, MySQL en `db` y respaldos en `backup`. Docker está implementado para desarrollo, pruebas y producción; la creación de recursos y publicación en AWS siguen pendientes. Consulta la [guía EC2 + Docker](docs/despliegue/guia_ec2_docker.md), el [análisis de despliegue](Analisis%20despliege.md) y el [plan Docker](docs/despliegue/plan-docker.md).

### Ejecución con Docker

Requiere Docker Engine/Desktop con contenedores Linux y Docker Compose. Desde la raíz:

La única configuración editable es `.env` en la raíz y su única plantilla es [`.env.example`](.env.example). PHP, Vite y Compose leen ese archivo. El generador completa secretos vacíos y conserva las contraseñas y claves QR; `docker/private/` contiene únicamente artefactos SQL derivados para Compose.

Hay dos archivos Compose independientes: `compose.yaml` para desarrollo local y `compose.prod.yaml` para producción en EC2.

```powershell
node docker/setup.mjs --env development
docker compose up -d --build
```

Abre [SIGAE local](http://localhost:3000). Si la base local no tiene cuentas, se crea `admin` con contraseña `12345678`. El arranque no modifica cuentas existentes; esta cuenta predeterminada es exclusiva de desarrollo. Para conectar un cliente SQL usa `DB_NAME`, `DB_USER` y `DB_PASS` del `.env` raíz, host `127.0.0.1` y puerto `3307`. No editar manualmente los artefactos de `docker/private/`.

| Servicio local | Acceso desde el host | Variable del puerto |
| --- | --- | --- |
| Frontend | `http://localhost:3000` | `SIGAE_DEV_PORT` |
| Backend | `http://localhost:8000/api` | `SIGAE_BACKEND_PORT` |
| MySQL | `127.0.0.1:3307` | `SIGAE_DB_PORT` |

Los puertos se publican solo en localhost y se ajustan en `.env`. Dentro de Docker se conservan `app:80` y `db:3306`.

```powershell
# Detener desarrollo conservando los datos
docker compose down
```

Producción usa `compose.prod.yaml`, Cloudflare Tunnel para `jmr.yumito.fun`, HTTPS público, MySQL sin puerto publicado y volúmenes externos con nombres fijos. La guía explica preparación, alta inicial, respaldo y recuperación. No ejecutar limpiezas de volúmenes ni la suite de pruebas contra producción.

- Instalación: `npm run install:frontend`. Desarrollo: `npm run dev`; compilación: `npm run build`.
- API local: `php -S 127.0.0.1:8000 -t backend/public backend/public/index.php` (detener antes `app` si ocupa ese puerto). PHP y Vite leen exclusivamente el `.env` raíz. Las variables del proceso tienen prioridad y solo `VITE_*` se expone al frontend. `DB_HOST=127.0.0.1` y `DB_PORT=3307` conectan PHP nativo al MySQL Docker; Compose adapta esa conexión a `db:3306`.
- PHP 8.1+ requiere PDO MySQL, mbstring, ZIP, SimpleXML, zlib e iconv; los requisitos están en `backend/composer.json`.
- Instalación nueva: selecciona una base **vacía** e importa `database/sigae_db_actualizada.sql`; no ejecutarlo sobre la base institucional existente. Incluye los niveles/grados fijos y roles, sin cuentas ni datos personales.
- Actualización existente: `database/migrations/20261027_simplificacion.sql` contiene los cambios separados, instrucciones y precauciones. Se probó con datos ficticios; no se aplicó sobre `sigae_db`. Requiere también `20261016_asignaciones_finalizacion.sql` si la instalación todavía no tiene esa columna.
- La nueva versión mantiene consultas compatibles con la base anterior; las funciones que dependen de la estructura nueva requieren activar esa migración. Se conservan cursos/asignaciones/horarios de clase como historial; los permisos docentes dependen únicamente de tutorías vigentes. Las secciones se habilitan por periodo. Discapacidad queda nullable cuando no se conoce.
- Los Excel institucionales en `docs/datos_de_estudiantes/` se leen solo cuando se seleccionan para importar. No forman parte de la aplicación compilada. Los archivos admiten encabezados repetidos por aula y los formatos reales de Primaria/Secundaria. Las discrepancias entre código y DNI se rechazan por fila.
- Sesiones: se retiró el cierre por inactividad. Se mantiene el límite absoluto previo de ocho horas, pendiente de aprobación para retirarlo.
- Reportes: administrador consolidado por nivel/aula; auxiliar planilla por estudiante y fecha. Ambos exportan Excel/PDF respetando filtros. El total de registros y el número de estudiantes son medidas diferentes.

---

## Propuesta inicial (contexto histórico)

# Propuesta de proyecto

## Sistema de Gestión de Asistencia Escolar

### Nombre corto

**SIGACE** — *Sistema de Gestión de Asistencia Escolar*

---

# 1. Descripción general

El proyecto consiste en desarrollar un sistema web orientado a mejorar y digitalizar el control de asistencia de los estudiantes de la institución educativa.

El sistema tendrá como elemento principal la información de los estudiantes, ya que los registros de asistencia se generan a partir de ellos. Además, permitirá gestionar la información básica de padres, madres o apoderados como información complementaria.

Una característica importante del proyecto es que el control de asistencia se adaptará a la forma en que actualmente trabaja la institución, considerando que **Primaria y Secundaria utilizan procesos diferentes para registrar la asistencia**.

En Primaria, la asistencia es registrada por el docente responsable de cada grado y sección. El docente podrá registrar el estado de cada estudiante como presente, tardanza, falta o justificado. Esta información quedará almacenada en el sistema y podrá ser consultada posteriormente por la auxiliar.

En Secundaria, el control de ingreso se realiza principalmente en la entrada de la institución. En este caso, se utilizará un código QR asociado a cada estudiante, el cual podrá estar colocado en su agenda escolar. Al presentar la agenda, el código QR será escaneado para identificar al estudiante y registrar automáticamente la hora de ingreso.

Cuando un estudiante no pueda presentar su código QR, por ejemplo, porque olvidó su agenda, el personal autorizado podrá realizar el registro de manera manual.

El sistema también contemplará diferentes modalidades de jornada. En los días presenciales se utilizarán los mecanismos de asistencia correspondientes a cada nivel. En los días virtuales, los docentes registrarán la asistencia directamente desde el sistema. En los días establecidos como sin clases, no se generarán registros de asistencia ni faltas automáticas.

Asimismo, el sistema permitirá consultar, filtrar y generar reportes de asistencia, así como exportar la información a Excel para facilitar el trabajo administrativo de la auxiliar.

---

# 2. Problema identificado

Actualmente, el control de asistencia requiere diferentes procedimientos dependiendo del nivel educativo y de la modalidad en la que se desarrollen las clases.

En Primaria, los docentes realizan el registro de asistencia de sus estudiantes y posteriormente esta información debe ser comunicada o revisada por la auxiliar. En Secundaria, el control se realiza principalmente en la entrada de la institución y posteriormente se debe revisar a los estudiantes que no registraron su ingreso.

Además, cuando un estudiante presenta posteriormente una justificación, la información debe ser actualizada. El manejo de estos registros puede generar trabajo adicional cuando se necesita consultar información de fechas anteriores, revisar la asistencia de un estudiante o preparar reportes.

Por otro lado, pueden existir días en los que la institución no tenga clases presenciales, como feriados, vacaciones, suspensiones u otras fechas establecidas por la institución. También pueden presentarse situaciones en las que las clases pasen a modalidad virtual. Por ello, el sistema debe considerar la jornada correspondiente para evitar generar faltas en días donde no corresponde y permitir que los docentes registren la asistencia cuando las clases sean virtuales.

En Secundaria, el registro de ingreso puede realizarse de manera más rápida mediante la identificación con código QR, aprovechando que los estudiantes ya utilizan una agenda que puede contener dicho código.

Por ello, se propone desarrollar un sistema que centralice la información de los estudiantes y sus registros de asistencia, automatice el registro de ingreso mediante QR en Secundaria, permita el registro por docentes y facilite la consulta y generación de reportes para el personal autorizado.

---

# 3. Objetivo general

**Desarrollar un sistema web para gestionar la información de los estudiantes y digitalizar el control de asistencia de la institución educativa, considerando los procesos diferenciados de Primaria y Secundaria, las modalidades presencial y virtual, mediante el registro por docentes, el uso de códigos QR y herramientas de consulta y generación de reportes.**

---

# 4. Objetivos específicos

- Centralizar la información básica de los estudiantes.
- Registrar información básica de padres, madres o apoderados.
- Crear cuentas de acceso para los docentes de Primaria y Secundaria.
- Permitir a los docentes registrar la asistencia de los estudiantes de Primaria.
- Permitir a los docentes registrar asistencia durante las jornadas virtuales.
- Implementar el registro de ingreso mediante códigos QR para los estudiantes de Secundaria durante las jornadas presenciales.
- Permitir el registro manual cuando un estudiante no pueda utilizar su código QR.
- Registrar automáticamente la hora de ingreso en los registros realizados mediante QR.
- Determinar el estado de asistencia de acuerdo con el horario configurado por la institución.
- Configurar una hora de cierre para generar automáticamente las faltas de estudiantes que no tengan registro.
- Permitir actualizar una falta cuando posteriormente sea justificada.
- Permitir configurar los días de clases, días sin clases y modalidad de la jornada.
- Facilitar la consulta de asistencia por estudiante, grado, sección y fecha.
- Generar reportes de asistencia.
- Permitir exportar los registros a archivos Excel.
- Mantener un historial de asistencia para posteriores consultas.

---

# 5. Usuarios del sistema

El sistema contará con **tres perfiles principales de usuario**:

1. Administrador.
2. Auxiliar.
3. Docente.

Además, existirá una pantalla especial para el control de ingreso mediante QR, pero esta no representará un perfil adicional.

## 5.1 Administrador

Será el responsable de la administración general del sistema.

Entre sus principales funciones estarán:

- Gestionar usuarios del sistema.
- Crear y administrar las cuentas de los docentes.
- Registrar y administrar estudiantes.
- Gestionar niveles, grados y secciones.
- Gestionar los años escolares.
- Registrar y actualizar información básica de padres, madres o apoderados.
- Generar y administrar códigos QR de los estudiantes.
- Configurar el horario de ingreso de Secundaria.
- Configurar la hora de cierre para la generación automática de faltas.
- Gestionar el calendario escolar.
- Definir si una fecha corresponde a clases presenciales, clases virtuales o día sin clases.
- Consultar la información general del sistema.
- Acceder a los registros de asistencia.
- Administrar las configuraciones necesarias para el funcionamiento del sistema.

El administrador tendrá acceso a las principales funciones de configuración y administración.

---

## 5.2 Auxiliar

La auxiliar será uno de los principales usuarios del sistema debido a que tendrá a su cargo la revisión y seguimiento de la asistencia.

Sus funciones principales serán:

- Consultar la asistencia de los estudiantes.
- Revisar la asistencia de Primaria y Secundaria.
- Registrar asistencias manualmente cuando corresponda.
- Utilizar la pantalla de control de ingreso mediante QR.
- Revisar estudiantes que no registraron su ingreso.
- Revisar las faltas generadas automáticamente.
- Registrar faltas cuando corresponda.
- Actualizar una falta cuando sea justificada.
- Consultar tardanzas.
- Consultar el historial de asistencia.
- Filtrar información por nivel, grado, sección y fecha.
- Generar reportes.
- Exportar información a Excel.

---

## 5.3 Docente

Todos los docentes de la institución, tanto de **Primaria como de Secundaria**, tendrán una cuenta de acceso al sistema.

Esto será necesario porque los docentes no solamente registrarán asistencia en determinadas situaciones, sino que también deberán hacerlo cuando la institución trabaje en modalidad virtual.

El docente utilizará el sistema principalmente para registrar la asistencia de los estudiantes que tiene a su cargo.

Sus funciones serán:

- Iniciar sesión con su cuenta.
- Consultar los grados o secciones asignadas.
- Visualizar la lista de estudiantes.
- Registrar la asistencia.
- Registrar presente.
- Registrar tardanza.
- Registrar falta.
- Registrar justificado.
- Consultar los registros correspondientes a sus estudiantes.

El docente tendrá acceso únicamente a la información necesaria para realizar sus funciones.

En jornadas presenciales, el mecanismo de registro dependerá del nivel educativo. En Primaria, el docente realizará directamente el registro de asistencia. En Secundaria, el registro principal será mediante el control de ingreso con QR, por lo que el docente no necesariamente realizará el registro de entrada.

En jornadas virtuales, tanto los docentes de Primaria como de Secundaria utilizarán sus cuentas para registrar manualmente la asistencia de sus estudiantes.

---

# 6. Núcleo del sistema: gestión de estudiantes

La información de los estudiantes será la base del sistema, debido a que los registros de asistencia estarán relacionados directamente con ellos.

El sistema permitirá gestionar información como:

- Nombres y apellidos.
- DNI o código de estudiante.
- Nivel educativo.
- Grado.
- Sección.
- Año escolar.
- Estado del estudiante.
- Código QR.
- Información básica del padre, madre o apoderado.

La información del estudiante estará relacionada con el año escolar, grado y sección correspondiente, permitiendo mantener organizada la información durante cada periodo académico.

## 6.1 Información de padres, madres o apoderados

La información familiar tendrá un carácter complementario y no constituirá el núcleo del proyecto.

Se podrá almacenar información básica como:

- Nombres y apellidos.
- DNI.
- Parentesco.
- Número de teléfono.

Su finalidad será mantener actualizada la información básica asociada al estudiante.

El sistema no contemplará una plataforma de acceso para padres o apoderados.

---

# 7. Gestión de códigos QR

Cada estudiante de Secundaria tendrá un código QR asociado a su identificación dentro del sistema.

El código QR no almacenará todos los datos personales del estudiante. Contendrá únicamente la información necesaria para identificarlo y permitir que el sistema consulte sus datos.

El funcionamiento será:

```text
Código QR
    ↓
Identificación del estudiante
    ↓
Consulta en el sistema
    ↓
Registro de asistencia
```

El código QR podrá estar colocado en la agenda escolar del estudiante.

El sistema permitirá:

- Generar códigos QR.
- Asociar un QR a un estudiante.
- Activar o desactivar un código QR.
- Regenerar un código cuando sea necesario.
- Descargar o imprimir el código QR.

El código QR estará asociado al estudiante y no dependerá directamente de su grado o sección. De esta manera, si el estudiante cambia de grado o sección, no será necesario generar un nuevo código únicamente por dicho cambio.

---

# 8. Calendario escolar y modalidad de la jornada

El sistema contará con una configuración de calendario escolar para determinar si en una fecha corresponde realizar el control de asistencia.

El administrador podrá configurar cada fecha de acuerdo con la situación establecida por la institución.

Las opciones principales serán:

- **Presencial**
- **Virtual**
- **Sin clases**

## 8.1 Jornada presencial

Cuando la fecha esté configurada como presencial, el sistema utilizará los mecanismos de asistencia correspondientes a cada nivel.

```text
Fecha
  ↓
Presencial
  ↓
┌───────────────────┬────────────────────┐
│     Primaria      │     Secundaria     │
│                   │                    │
│ Registro docente  │      Código QR     │
└───────────────────┴────────────────────┘
```

## 8.2 Jornada virtual

Cuando la institución determine que las clases se realizarán de manera virtual, no se utilizará el control de ingreso mediante QR.

En este caso, los docentes de Primaria y Secundaria ingresarán al sistema con sus cuentas y registrarán manualmente la asistencia de los estudiantes que tienen asignados.

```text
Fecha
  ↓
Virtual
  ↓
Docente inicia sesión
  ↓
Selecciona su sección
  ↓
Visualiza estudiantes
  ↓
Registra asistencia
  ↓
Guarda los registros
```

Esto permitirá que el sistema continúe funcionando para el control de asistencia aunque las clases no sean presenciales.

## 8.3 Día sin clases

Cuando una fecha sea configurada como **Sin clases**, el sistema no generará registros de asistencia ni faltas automáticas.

Esta opción podrá utilizarse para:

- Feriados.
- Vacaciones.
- Suspensión de clases.
- Días establecidos por la institución.
- Otras situaciones en las que no corresponda realizar clases.

De esta manera, el sistema no generará faltas incorrectamente en fechas donde los estudiantes no debían asistir.

## 8.4 Situaciones de paro o suspensión

En caso de presentarse un paro, suspensión u otra situación extraordinaria, la institución podrá determinar la modalidad correspondiente.

Si se decide no realizar clases, la fecha podrá configurarse como **Sin clases**.

Si se decide realizar clases virtuales, la fecha podrá configurarse como **Virtual**, permitiendo que los docentes registren manualmente la asistencia desde sus cuentas.

---

# 9. Control de asistencia en Primaria

La asistencia de Primaria seguirá el procedimiento utilizado actualmente por la institución.

El docente de cada grado y sección será responsable de registrar la asistencia de sus estudiantes.

Los estados disponibles serán:

- Presente.
- Tardanza.
- Falta.
- Justificado.

El proceso será:

```text
Docente
    ↓
Selecciona su sección
    ↓
Visualiza sus estudiantes
    ↓
Registra la asistencia
    ↓
Presente / Tardanza / Falta / Justificado
    ↓
El sistema guarda la información
    ↓
La auxiliar puede consultar los registros
```

En este nivel no será necesario utilizar el código QR como mecanismo principal de asistencia.

---

# 10. Control de asistencia en Secundaria

En Secundaria se implementará el registro de asistencia mediante código QR durante las jornadas presenciales, debido a que actualmente los estudiantes presentan su agenda en la entrada de la institución.

El proceso será:

```text
                 CONTROL DE INGRESO
                         │
              ¿Desde qué dispositivo?
                 ┌───────┼────────┐
                 ↓       ↓        ↓
                PC     Lector   Celular
                 │      QR        │
              Cámara             Cámara
                 │       │        │
                 └───────┼────────┘
                         ↓
                    Código QR
                         ↓
                 Identificar alumno
                         ↓
        Registra automáticamente la hora
                         ↓
               Determina el estado
```

Por ejemplo:

```text
Horario configurado:
07:30 → 08:00

07:45 → Presente
07:58 → Presente
08:03 → Tardanza
```

La hora utilizada para determinar la tardanza no estará fija dentro del código del sistema.

El administrador podrá modificar el horario según las necesidades de la institución.

Por ejemplo:

```text
Horario habitual:
07:30 → 08:00

Horario de invierno:
07:45 → 08:15
```

De esta manera, el sistema podrá adaptarse a los cambios de horario establecidos por la institución.

---

# 11. Horario de ingreso y cierre de asistencia

El sistema diferenciará entre el horario utilizado para determinar la tardanza y la hora de cierre para generar automáticamente las faltas.

Por ejemplo:

```text
Horario de ingreso:
07:30 → 08:00

07:30 - 08:00 → Presente
Después de 08:00 → Tardanza
```

Además, el administrador podrá configurar una **hora de cierre de asistencia**, por ejemplo, las 11:00 a. m.

Hasta antes de la hora de cierre, los estudiantes que todavía no tengan un registro podrán permanecer sin un estado definitivo de falta.

A las 11:00 a. m., el sistema podrá revisar automáticamente los estudiantes que no tengan ningún registro de asistencia y generarles el estado **Falta**.

```text
Inicio de jornada
      ↓
Registro mediante QR o manual
      ↓
Presente / Tardanza
      ↓
Hasta la hora de cierre
      ↓
¿Tiene registro?
   ┌──────┴──────┐
   Sí            No
   ↓              ↓
Mantener       Generar
registro        Falta
```

Si posteriormente el estudiante presenta una justificación, la auxiliar podrá actualizar el estado de **Falta** a **Justificado**.

La hora de cierre también será configurable, ya que la institución podría modificarla según sus necesidades.

---

# 12. Pantalla de control de ingreso

El sistema contará con una interfaz específica para el control de ingreso mediante QR.

Esta pantalla no representará un cuarto perfil de usuario ni será una plataforma para estudiantes.

Será una **interfaz operativa destinada al registro de ingreso**, que podrá utilizarse desde la laptop disponible en la entrada.

Su función será permitir que el personal encargado mantenga abierta la pantalla y registre rápidamente los códigos QR de los estudiantes.

Un ejemplo de funcionamiento sería:

```text
              SIGACE

        CONTROL DE INGRESO

             ESCANEAR QR

       Presente su agenda

────────────────────────────

Ingresos: 183
Presentes: 165
Tardanzas: 18
```

Después del escaneo, el sistema podrá mostrar información como:

```text
REGISTRO REALIZADO

Ana Pérez López
3.º Secundaria A

Hora: 07:48
Estado: PRESENTE
```

Esta pantalla permitirá realizar el proceso de entrada de una manera más rápida sin que el personal tenga que navegar por las demás funciones del sistema.

---

# 13. Registro manual de asistencia

El sistema contará con un mecanismo de contingencia para los casos en los que no pueda utilizarse el código QR.

Por ejemplo:

- El estudiante olvidó su agenda.
- El código QR no puede ser leído.
- La agenda se encuentra dañada.
- Existe algún inconveniente con el código.

En estos casos, el personal autorizado podrá buscar al estudiante y registrar su asistencia manualmente.

El proceso será:

```text
QR no disponible
       ↓
Buscar estudiante
       ↓
Seleccionar estudiante
       ↓
Registrar hora
       ↓
Guardar asistencia
```

El sistema podrá registrar también el método utilizado:

```text
Método:
QR / Manual
```

Esto permitirá diferenciar los registros realizados mediante el mecanismo principal y aquellos realizados como contingencia.

---

# 14. Gestión de faltas y justificaciones

El sistema permitirá manejar el proceso posterior al registro de asistencia.

En Secundaria, una vez alcanzada la hora de cierre configurada, el sistema podrá identificar automáticamente a los estudiantes que no tengan registro y generar su falta.

El proceso será:

```text
Hora de cierre
      ↓
Sistema revisa estudiantes
      ↓
¿Tiene registro?
   ┌──────┴──────┐
   Sí            No
   ↓              ↓
Mantener       Generar
registro        Falta
```

Si posteriormente el estudiante presenta una justificación dentro del plazo establecido por la institución, el registro podrá actualizarse:

```text
Falta
  ↓
Se presenta justificación
  ↓
Justificado
```

El sistema conservará el registro de la asistencia y permitirá consultar su estado actualizado.

---

# 15. Consultas y reportes

Las consultas y reportes serán una de las funciones principales para facilitar el trabajo de la auxiliar.

El sistema permitirá consultar los registros de asistencia mediante diferentes filtros.

Se podrá filtrar por:

- Nivel educativo.
- Grado.
- Sección.
- Estudiante.
- Fecha.
- Rango de fechas.
- Estado de asistencia.

Los estados podrán incluir:

- Presente.
- Tardanza.
- Falta.
- Justificado.

También será posible consultar:

- Asistencia de un estudiante.
- Asistencia de un salón.
- Asistencia de un grado.
- Asistencia por nivel.
- Historial de asistencia.

---

# 16. Reportes de asistencia

El sistema permitirá generar reportes de acuerdo con las necesidades de la institución.

Entre ellos:

- Reporte diario.
- Reporte mensual.
- Reporte bimestral.
- Reporte por rango de fechas.

Por ejemplo:

```text
REPORTE DE ASISTENCIA

Nivel:       [ Secundaria ]
Grado:       [ 3.º ]
Sección:     [ A ]

Desde:       [ 01/09/2026 ]
Hasta:       [ 30/09/2026 ]

[ Consultar ]    [ Exportar Excel ]
```

La información obtenida podrá ser exportada a un archivo Excel para facilitar su almacenamiento, revisión o utilización en otros procesos administrativos.

---

# 17. Dashboard

El sistema contará con un dashboard que permitirá visualizar de manera resumida la información más importante.

El contenido podrá variar de acuerdo con el perfil del usuario.

Para la auxiliar, por ejemplo, podría mostrar:

```text
┌──────────────────────────────────────────┐
│              ASISTENCIA DE HOY           │
├────────────┬────────────┬────────────────┤
│ PRESENTES  │ TARDANZAS │    FALTAS      │
│    780     │     35     │      25        │
└────────────┴────────────┴────────────────┘
```

También podrá mostrar información general como:

- Cantidad de estudiantes.
- Cantidad de registros realizados.
- Tardanzas del día.
- Faltas del día.
- Justificaciones pendientes de revisión.

El dashboard tendrá como finalidad facilitar la visualización rápida de información, mientras que los reportes permitirán realizar consultas más específicas.

---

# 18. Vistas principales del sistema

El sistema tendrá **tres perfiles de usuario**, pero no se limitará a tener únicamente tres vistas.

Las vistas se organizarán de acuerdo con las funciones de cada perfil.

## Administrador

Entre sus principales vistas estarán:

1. Dashboard.
2. Gestión de estudiantes.
3. Gestión de niveles, grados y secciones.
4. Gestión de usuarios.
5. Gestión de docentes.
6. Gestión de códigos QR.
7. Configuración del horario de ingreso.
8. Calendario escolar.
9. Configuración de modalidad de jornada.
10. Consulta general de asistencia.

## Auxiliar

Sus principales vistas serán:

1. Dashboard de asistencia.
2. Control de asistencia.
3. Registro manual.
4. Consulta de estudiantes.
5. Reportes.
6. Exportación a Excel.
7. Pantalla de control de ingreso mediante QR.

## Docente

Sus principales vistas serán:

1. Dashboard o inicio.
2. Mis secciones.
3. Registro de asistencia.
4. Consulta de asistencia de sus estudiantes.

### Pantalla especial de ingreso

Adicionalmente, existirá una interfaz específica:

**Control de ingreso mediante QR**

Esta pantalla no tendrá un perfil de "Alumno". Los estudiantes no iniciarán sesión ni tendrán acceso al sistema. Su participación se limitará principalmente a presentar su agenda con el código QR para registrar su ingreso en Secundaria.

---

# 19. Flujo general del sistema

El funcionamiento general considerará primero el calendario y la modalidad de la jornada.

```text
                         SIGACE
                            │
                            ↓
                     Fecha actual
                            │
                    ¿Hay clases?
                    ┌───────┴───────┐
                    │               │
                   NO               SÍ
                    ↓               ↓
               Sin registros    ¿Modalidad?
                                ┌────┴────┐
                                ↓         ↓
                           Presencial   Virtual
                                │         │
                         ┌──────┴─────┐   │
                         ↓            ↓   ↓
                     Primaria    Secundaria
                         │            │   │
                      Docente         QR  Docente
                         │            │   │
                         └──────┬─────┘   │
                                ↓         │
                         REGISTRO DE ←────┘
                          ASISTENCIA
                                ↓
                         CONSULTAS
                                ↓
                          REPORTES
                                ↓
                            EXCEL
```

El flujo de información parte de los estudiantes y se adapta a la modalidad establecida para cada fecha.

En una jornada presencial, Primaria utilizará el registro por docente y Secundaria utilizará principalmente el código QR en la entrada.

En una jornada virtual, los docentes de ambos niveles registrarán manualmente la asistencia desde sus cuentas.

En una fecha configurada como sin clases, el sistema no generará asistencia ni faltas.

---

# 20. Alcance del proyecto

## El sistema sí contempla

### Gestión de estudiantes

- Registro de estudiantes.
- Edición de información.
- DNI o código de estudiante.
- Nivel educativo.
- Grado.
- Sección.
- Año escolar.
- Estado del estudiante.
- Información básica del padre, madre o apoderado.
- Generación y gestión de códigos QR.

### Gestión de usuarios

- Creación de cuentas de administrador.
- Creación de cuentas de auxiliares.
- Creación de cuentas para docentes de Primaria y Secundaria.
- Asignación de docentes a grados o secciones.
- Control de acceso según perfil.

### Asistencia de Primaria

- Registro por docente.
- Presente.
- Tardanza.
- Falta.
- Justificado.
- Consulta por parte de la auxiliar.

### Asistencia de Secundaria

- Registro mediante QR.
- Registro automático de hora.
- Determinación de presente o tardanza.
- Registro manual de contingencia.
- Consulta de estudiantes sin registro.
- Generación automática de faltas a la hora de cierre.
- Actualización a justificado.

### Calendario y jornada

- Gestión de fechas escolares.
- Configuración de días presenciales.
- Configuración de días virtuales.
- Configuración de días sin clases.
- Registro de motivo cuando corresponda.
- Evitar generación de faltas en días sin clases.

### Configuración

- Configuración del horario de ingreso.
- Configuración de la hora de cierre de asistencia.
- Gestión de niveles.
- Gestión de grados.
- Gestión de secciones.
- Gestión de usuarios.

### Consultas y reportes

- Consulta por estudiante.
- Consulta por nivel.
- Consulta por grado.
- Consulta por sección.
- Consulta por fecha.
- Reportes diarios.
- Reportes mensuales.
- Reportes bimestrales.
- Reportes por rango de fechas.
- Exportación a Excel.

### Visualización

- Dashboard administrativo.
- Dashboard de asistencia.
- Pantalla de control de ingreso mediante QR.

---

# 21. Fuera del alcance

Para mantener el proyecto enfocado en su objetivo principal, no se contemplarán inicialmente:

- Plataforma para padres.
- Plataforma para estudiantes.
- Mensajería instantánea.
- Comunicados digitales.
- Distribución de comunicados físicos.
- Gestión de notas.
- Matrícula completa.
- Gestión de pensiones o pagos.
- Gestión de biblioteca.
- Inventario general.
- Gestión de recursos escolares.
- Control de asistencia de docentes.
- Seguimiento individual de entrega de documentos.

Estas funcionalidades podrían evaluarse posteriormente como ampliaciones del sistema, pero no forman parte del alcance inicial.

---

# 22. Resumen del proyecto

SIGACE será un sistema web enfocado principalmente en **la gestión y control de asistencia de los estudiantes**.

La propuesta considera las diferencias existentes entre los niveles educativos y las distintas situaciones de la jornada escolar. En Primaria, la asistencia será registrada directamente por los docentes de cada grado y sección. En Secundaria, durante las jornadas presenciales, se implementará un mecanismo de registro de ingreso mediante códigos QR colocados en las agendas de los estudiantes, permitiendo registrar automáticamente la hora de llegada y determinar si corresponde una asistencia normal o una tardanza.

Todos los docentes de Primaria y Secundaria contarán con una cuenta de acceso al sistema. Esto permitirá que, cuando la institución trabaje en modalidad virtual, los docentes puedan registrar manualmente la asistencia de sus estudiantes desde el sistema.

Asimismo, el sistema contará con un calendario escolar que permitirá definir si una fecha corresponde a una jornada presencial, virtual o sin clases. En los días sin clases no se generarán registros ni faltas automáticas.

El sistema también permitirá realizar registros manuales cuando el código QR no pueda utilizarse, gestionar faltas y justificaciones, configurar horarios de ingreso y una hora de cierre para generar automáticamente las faltas de estudiantes sin registro, consultar el historial de asistencia y generar reportes que podrán ser exportados a Excel.

La información de los estudiantes será la base del sistema, mientras que los datos de padres, madres o apoderados tendrán un carácter complementario.

De esta manera, el proyecto se concentra en una necesidad concreta de la institución: **mejorar, centralizar y facilitar el control de asistencia de los estudiantes, reduciendo el trabajo manual y facilitando el acceso a la información para docentes, auxiliares y administradores.**

---

# 23. Descripción corta

> **SIGACE es un sistema web administrativo orientado a la gestión de estudiantes y al control de asistencia escolar, adaptado a los procesos de Primaria y Secundaria mediante el registro por docentes, códigos QR, calendario escolar y herramientas de consulta y generación de reportes.**
