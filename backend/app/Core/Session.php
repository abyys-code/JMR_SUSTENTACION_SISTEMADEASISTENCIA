<?php
namespace App\Core;
class Session
{
    public static function start(): void
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        // Conservar los archivos privados de sesión durante toda la jornada, incluso con pestañas suspendidas.
        // AuthMiddleware controla por separado la duración de la autenticación.
        $directory=dirname(__DIR__,2).'/storage/sessions';
        if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new \RuntimeException('Session storage unavailable');
        session_save_path($directory);
        ini_set('session.gc_maxlifetime','604800');
        session_name('SIGAE_SESSION');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true,
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || getenv('SESSION_SECURE') === 'true', 'samesite' => 'Lax']);
        if (!session_start()) throw new \RuntimeException('Session unavailable');
    }
    public static function token(): string
    {
        if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf'];
    }
    public static function checkCsrf(): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) Response::error('La solicitud de seguridad expiró. Recarga la página.', 419);
    }
    public static function destroy(): void
    {
        $_SESSION = [];
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        session_destroy();
    }
}
