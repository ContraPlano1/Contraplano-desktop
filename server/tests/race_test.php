<?php
declare(strict_types=1);

// Estrés de toma simultánea: N notas nuevas, 5 usuarios las intentan tomar a la vez. Debe haber 1 ganador por nota.
// Uso: BASE=http://127.0.0.1:8099 BANDEJA_CONFIG=... php tests/race_test.php [rondas]
require __DIR__ . '/../app/src/bootstrap.php';
$base = getenv('BASE') ?: 'http://127.0.0.1:8099';
$rounds = (int) ($argv[1] ?? 40);
$pdo = Bandeja\Db::connect(bandeja_config());

$tokens = [];
foreach ([101, 102, 103, 104, 105] as $wp) {
    $ch = curl_init("$base/api/dev/login");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['wp_user_id' => $wp])]);
    $tokens[$wp] = json_decode((string) curl_exec($ch), true)['token'];
}

$bad = 0;
$winsBy = [];
for ($i = 0; $i < $rounds; $i++) {
    $pdo->exec("INSERT INTO notes (origin, title, body, origin_at) VALUES ('web', 'Carrera $i (ficticio)', 'x', UTC_TIMESTAMP())");
    $id = (int) $pdo->lastInsertId();
    $mh = curl_multi_init();
    $hs = [];
    foreach (array_keys($tokens) as $wp) {
        $ch = curl_init("$base/api/notes/$id/claim");
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => '{}',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$tokens[$wp]}"]]);
        curl_multi_add_handle($mh, $ch);
        $hs[$wp] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run);
    $ok = array_keys(array_filter($hs, fn ($h) => curl_getinfo($h, CURLINFO_RESPONSE_CODE) === 200));
    $owner = (int) $pdo->query("SELECT u.wp_user_id FROM notes n JOIN users u ON u.id = n.owner_user_id WHERE n.id = $id")->fetchColumn();
    if (count($ok) !== 1 || $ok[0] !== $owner) {
        $bad++;
    }
    $winsBy[$ok[0] ?? 0] = ($winsBy[$ok[0] ?? 0] ?? 0) + 1;
}
ksort($winsBy);
echo "Rondas: $rounds · rondas con error: $bad · ganadores por usuario: " . json_encode($winsBy) . PHP_EOL;
exit($bad === 0 ? 0 : 1);
