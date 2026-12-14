<?php
declare(strict_types=1);

// Uso: php app/bin/migrate.php   (en cPanel, desde Trabajos de Cron una sola vez: /usr/local/bin/ea-php83 <ruta>/app/bin/migrate.php)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$pdo = Bandeja\Db::connect(bandeja_config());
$applied = (new Bandeja\Migrator($pdo, dirname(__DIR__) . '/migrations'))->run();
echo $applied ? 'Aplicadas: ' . implode(', ', $applied) . PHP_EOL : 'Sin migraciones pendientes.' . PHP_EOL;
