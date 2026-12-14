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
    // Plugin «Contraplano Bandeja – Acceso». El secreto es el mismo valor que CONTRAPLANO_BANDEJA_SECRET en wp-config.php
    // (mínimo 32 caracteres; generar con: php -r "echo bin2hex(random_bytes(32));").
    'wordpress' => [
        'base_url'   => 'https://contraplano.cl',
        'secret'     => 'cambia-esto',
        'allow_http' => false,       // solo true para el WordPress local de pruebas
        'origin_ip'  => '',          // opcional: '216.185.51.20' para no pasar por Cloudflare (mismo hosting)
    ],
    // Lista blanca del piloto por usuario de WordPress (se aplica con app/bin/pilot_users.php).
    'pilot' => [
        ['login' => 'usuario.uno'],
        ['login' => 'coordinacion', 'coordinator' => true],
    ],
];
