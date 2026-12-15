<?php
// Solo la configuración del backend llega a www-data; las claves SQL de root y respaldo permanecen privadas.
umask(0077);
$settings = [];
foreach (file('/opt/sigae/private/environment', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    if (!preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=(.*)$/', $line, $match)) continue;
    $settings[$match[1]] = trim($match[2]);
}
if (getenv('SIGAE_ENV_MODE') === 'test') {
    $settings['DB_HOST'] = 'db-test';
    $settings['DB_PORT'] = '3306';
    $settings['DB_NAME'] = 'sigae_test_bootstrap';
    $settings['DB_USER'] = 'sigae_test';
    $settings['DB_PASS'] = $settings['SIGAE_TEST_DB_PASS'] ?? '';
    $settings['QR_TOKEN_KEY'] = $settings['SIGAE_TEST_QR_TOKEN_KEY'] ?? '';
    $settings['APP_ENV'] = 'development';
    $settings['SESSION_SECURE'] = 'false';
}
$content = '';
foreach ($settings as $key => $value) {
    if (preg_match('/^(DB_|APP_|SESSION_|QR_)/', $key)) $content .= "$key=$value\n";
}
if ($content === '' || file_put_contents('/run/sigae/backend-config', $content) === false) {
    fwrite(STDERR, "Could not load the root environment configuration.\n");
    exit(1);
}
