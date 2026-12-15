<?php

foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $key) {
    if (getenv($key) === false || ($key !== 'DB_PASS' && getenv($key) === '')) throw new \RuntimeException('Missing database configuration');
}
return [
    'host' => getenv('DB_HOST'),
    'port' => getenv('DB_PORT'),
    'database' => getenv('DB_NAME'),
    'username' => getenv('DB_USER'),
    'password' => getenv('DB_PASS'),
    'charset' => 'utf8mb4',
    'options' => [
        // La asistencia y NOW()/CURRENT_DATE usan la hora civil de Perú.
        // El desplazamiento numérico no requiere tablas horarias de MySQL y se aplica en cada conexión.
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '-05:00'",
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ],
];
