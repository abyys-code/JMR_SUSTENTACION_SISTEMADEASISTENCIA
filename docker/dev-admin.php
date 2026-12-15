<?php
// Solo para desarrollo: no restablece credenciales ni crea cuentas en una base con usuarios.
require '/var/www/sigae/backend/bootstrap.php';
if (getenv('APP_ENV') !== 'development' || getenv('DB_HOST') !== 'db'
    || getenv('DB_NAME') === 'sigae_db' || getenv('SIGAE_TLS') !== 'off') {
    fwrite(STDERR, "Default administrator is restricted to the local development database.\n");
    exit(1);
}
try {
    $db = App\Core\Database::getConnection();
    $db->beginTransaction();
    $roles = $db->query("SELECT id FROM roles WHERE UPPER(nombre)='ADMINISTRADOR' FOR UPDATE")->fetchAll();
    if (count($roles) !== 1) throw new RuntimeException('Administrator role unavailable.');
    if ((int)$db->query('SELECT COUNT(*) FROM usuarios')->fetchColumn() === 0) {
        $person = $db->prepare('INSERT INTO personas (nombres,apellidos,tipo_documento,numero_documento) VALUES (?,?,?,?)');
        $person->execute(['Administrador', 'Local', 'PRUEBA', 'ADMIN-LOCAL']);
        $user = $db->prepare('INSERT INTO usuarios (persona_id,rol_id,username,password_hash,estado) VALUES (?,?,?,?,1)');
        $user->execute([(int)$db->lastInsertId(), (int)$roles[0]['id'], 'admin', password_hash('12345678', PASSWORD_DEFAULT)]);
        echo "Local default administrator created.\n";
    }
    $db->commit();
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Could not prepare local administrator; existing records were not changed.\n");
    exit(1);
}
