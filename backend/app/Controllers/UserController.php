<?php
namespace App\Controllers;
use App\Core\Response;
use App\Models\User;
use App\Middleware\RoleMiddleware;
use App\Services\StudentInput;

class UserController extends BaseController
{
    public function pdf(bool $teachers=false):void
    {
        RoleMiddleware::handle(['ADMINISTRADOR']);
        $bytes=\App\Services\DirectoryPdf::users((new User())->directory($_GET,$teachers),$teachers);
        header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="directorio-'.($teachers?'docentes':'usuarios').'.pdf"');header('Content-Length: '.strlen($bytes));echo $bytes;exit;
    }
    public function read(string $action, bool $teachers = false): void
    {
        RoleMiddleware::handle(['ADMINISTRADOR']);
        $model=new User();
        if ($action==='roles') Response::success(['roles'=>$model->roles()]);
        if ($action==='person') Response::success(['persona'=>$model->person(StudentInput::text($_GET,'tipo_documento',20),StudentInput::text($_GET,'numero_documento',20))]);
        if ($action==='recover') Response::success($model->detail(StudentInput::id($_GET['id']??null,'usuario'),false,true));
        if ($action==='detail') Response::success($model->detail(StudentInput::id($_GET['id']??null,'usuario'),$teachers));
        Response::success($model->listing($_GET,$teachers));
    }
    public function write(string $action, bool $teachers = false): void
    {
        $actor=RoleMiddleware::handle(['ADMINISTRADOR']);
        $input=$this->getJsonInput(); $model=new User();
        if ($action==='create') Response::success($model->create($input,$actor['id'],$teachers),'Cuenta registrada.',201);
        $id=StudentInput::id($_GET['id']??null,'usuario');
        if ($action==='activate') Response::success($model->activate($id,$input,$actor['id']),'Cuenta activada. Datos e historial conservados.');
        if ($action==='reactivate') Response::success($model->reactivate($id,$input,$actor['id']),'Cuenta reactivada. Identidad e historial conservados.');
        if ($action==='archive') Response::success($model->archive($id,$input,$actor['id'],$teachers),'Cuenta eliminada de la gestión operativa.');
        $data=$action==='update' ? $model->update($id,$input,$actor['id'],$teachers) : $model->setState($id,$input,$actor['id'],$teachers);
        if ($id===$actor['id'] && !empty($input['password'])) {
            // Cambiar la contraseña invalida todas las sesiones, incluida la actual.
            \App\Core\Session::destroy();
            Response::success(['requiere_login'=>true],'Contraseña actualizada. Inicia sesión nuevamente.');
        }
        Response::success($data,$action==='update' ? 'Cuenta actualizada.' : 'Estado de cuenta actualizado.');
    }
}
