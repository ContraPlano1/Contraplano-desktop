<?php
declare(strict_types=1);

// Sincroniza la lista blanca del piloto desde config.local.php ('pilot' => [['login' => '...', 'coordinator' => bool], ...]).
// Quien no esté en la lista queda deshabilitado y pierde sus sesiones. Uso: php app/bin/pilot_users.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';
$config = bandeja_config();
$pilot = $config['pilot'] ?? [];
if (!is_array($pilot) || !$pilot) {
    fwrite(STDERR, "Falta 'pilot' en la configuración privada.\n");
    exit(1);
}
$pdo = Bandeja\Db::connect($config);
$pdo->beginTransaction();
$logins = [];
$up = $pdo->prepare('INSERT INTO users (wp_login, display_name, is_coordinator, pilot_enabled) VALUES (?, ?, ?, 1)
    ON DUPLICATE KEY UPDATE is_coordinator = VALUES(is_coordinator), pilot_enabled = 1');
foreach ($pilot as $p) {
    $login = trim((string) ($p['login'] ?? ''));
    if ($login === '') {
        continue;
    }
    $up->execute([$login, $login, !empty($p['coordinator']) ? 1 : 0]);
    $logins[] = $login;
}
$in = implode(',', array_fill(0, count($logins), '?'));
$pdo->prepare("UPDATE users SET pilot_enabled = 0 WHERE wp_login NOT IN ($in)")->execute($logins);
$pdo->exec('DELETE s FROM sessions s JOIN users u ON u.id = s.user_id WHERE u.pilot_enabled = 0');
$pdo->commit();
foreach ($pdo->query('SELECT wp_login, is_coordinator, pilot_enabled FROM users ORDER BY id') as $r) {
    printf("%-20s %s%s\n", $r['wp_login'], $r['pilot_enabled'] ? 'piloto' : 'fuera', $r['is_coordinator'] ? ' · coordinación' : '');
}
