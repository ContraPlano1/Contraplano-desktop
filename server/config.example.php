<?php
// Copia este archivo como config.local.php FUERA de la raíz web (en cPanel, p. ej. /home/<cuenta>/bandeja/config.local.php)
// o define BANDEJA_CONFIG con su ruta. config.local.php está en .gitignore: nunca se sube.
return [
    'env' => 'dev',            // 'dev' habilita /api/dev/login con usuarios ficticios. En el servidor: 'prod'.
    'db' => [
        'dsn'      => 'mysql:host=localhost;dbname=bandeja_dev;charset=utf8mb4',
        'user'     => 'bandeja',
        'password' => 'cambia-esto',
    ],
];
