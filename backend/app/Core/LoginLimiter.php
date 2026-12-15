<?php
namespace App\Core;
// Los contadores permanecen aunque se borren las cookies; el bloqueo evita omisiones concurrentes.
class LoginLimiter
{
    public static function attempt(string $username): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        foreach (['ip:' . $ip => 30, 'account:' . strtolower($username) => 10] as $key => $limit) {
            $file = fopen(sys_get_temp_dir() . '/sigae-login-' . hash('sha256', __DIR__ . $key) . '.json', 'c+');
            if (!$file || !flock($file, LOCK_EX)) throw new \RuntimeException('Limiter unavailable');
            $data = json_decode(stream_get_contents($file), true);
            if (!is_array($data) || ($data['until'] ?? 0) <= time()) $data = ['count' => 0, 'until' => time() + 900];
            $blocked = $data['count'] >= $limit;
            if (!$blocked) {
                $data['count']++;
                $encoded = json_encode($data);
                if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $encoded) !== strlen($encoded) || !fflush($file)) {
                    flock($file, LOCK_UN); fclose($file);
                    throw new \RuntimeException('Limiter persistence failed');
                }
            }
            flock($file, LOCK_UN); fclose($file);
            if ($blocked) {
                header('Retry-After: ' . max(1, $data['until'] - time()));
                Response::error('Demasiados intentos. Espera 15 minutos antes de volver a intentarlo.', 429);
            }
        }
    }
}
