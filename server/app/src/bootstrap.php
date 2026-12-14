<?php
declare(strict_types=1);

// Carga la configuración privada. Ruta: variable BANDEJA_CONFIG o ../config.local.php
// (fuera de la raíz web y fuera del repositorio; ver config.example.php).
function bandeja_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $path = getenv('BANDEJA_CONFIG') ?: dirname(__DIR__, 2) . '/config.local.php';
    if (!is_file($path)) {
        throw new RuntimeException('Falta la configuración privada de la bandeja.');
    }
    $config = require $path;
    return $config;
}

spl_autoload_register(function (string $class): void {
    $prefix = 'Bandeja\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set('UTC');
