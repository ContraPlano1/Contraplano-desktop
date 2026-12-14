<?php
declare(strict_types=1);

// Prueba de extremo a extremo contra la API local.
// Uso: BASE=http://127.0.0.1:8099 php tests/api_test.php   (con migrate + seed_dev ya ejecutados y servidor con varios workers)
$base = getenv('BASE') ?: 'http://127.0.0.1:8099';
$fails = 0;

function req(string $method, string $url, ?string $token = null, ?array $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_filter(['Content-Type: application/json', $token ? "Authorization: Bearer $token" : null]),
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body)]);
    $out = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode((string) $out, true)];
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'OK   ' : 'FALLA') . "  $name" . ($detail !== '' ? "  ($detail)" : '') . PHP_EOL;
    $fails += $ok ? 0 : 1;
}

$login = fn (int $wp) => req('POST', "$base/api/dev/login", null, ['wp_user_id' => $wp]);

// 1. Acceso: solo participantes del piloto
[$c, $r] = $login(106);
check('Usuario fuera del piloto rechazado', $c === 403, "HTTP $c");
[$c] = req('GET', "$base/api/dashboard", null);
check('Dashboard sin sesión rechazado', $c === 401, "HTTP $c");
[$c] = req('GET', "$base/api/dashboard", str_repeat('a', 64));
check('Token inventado rechazado', $c === 401, "HTTP $c");
$t = [];
foreach ([101, 102, 103, 104, 105] as $wp) {
    [$c, $r] = $login($wp);
    $t[$wp] = $r['token'] ?? null;
    check("Login participante $wp", $c === 200 && is_string($t[$wp]));
}

// 2. Dashboard: orden y bloques
[$c, $d] = req('GET', "$base/api/dashboard", $t[101]);
check('Dashboard practicante 101', $c === 200);
check('Bloque de sección = Zapallar', ($d['sections'][0]['name'] ?? '') === 'Zapallar');
$zapallarId = (int) ($d['sections'][0]['id'] ?? 0);
check('Nota de Zapallar en su bloque', count($d['mine']) === 1 && $d['mine'][0]['id'] === 1);
check('Practicante no ve notas en revisión', count($d['review']) === 0);
$origins = array_column($d['others'], 'origin');
$firstWeb = array_search('web', $origins, true);
check('Gmail antes que web en Otras notas', $firstWeb === false || !in_array('gmail', array_slice($origins, $firstWeb), true), implode(',', $origins));
[$c, $dc] = req('GET', "$base/api/dashboard", $t[105]);
check('Coordinación ve la nota dudosa', count($dc['review']) === 1);
check('Nota en dos secciones también en bloque de coordinación (Ambiental)', in_array(1, array_column($dc['mine'], 'id'), true));

// 3. Carrera: los cinco intentan tomar la nota 2 a la vez
$mh = curl_multi_init();
$handles = [];
foreach ([101, 102, 103, 104, 105] as $wp) {
    $ch = curl_init("$base/api/notes/2/claim");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => '{}',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$t[$wp]}"]]);
    curl_multi_add_handle($mh, $ch);
    $handles[$wp] = $ch;
}
do {
    curl_multi_exec($mh, $running);
    curl_multi_select($mh);
} while ($running);
$codes = array_map(fn ($ch) => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $handles);
$winners = array_keys(array_filter($codes, fn ($c) => $c === 200));
check('Toma simultánea: exactamente un ganador', count($winners) === 1, json_encode($codes));
check('Los demás reciben 409', count(array_filter($codes, fn ($c) => $c === 409)) === 4);
$winner = $winners[0] ?? 0;
$loser = $winner === 101 ? 102 : 101;

// 4. Liberación
[$c] = req('POST', "$base/api/notes/2/release", $t[$loser]);
check('Otro practicante no puede liberar', $c === 409, "HTTP $c");
[$c] = req('POST', "$base/api/notes/2/release", $t[$winner]);
check('El responsable libera', $c === 200);
[$c] = req('POST', "$base/api/notes/2/claim", $t[$loser]);
check('Tras liberar, otro puede tomarla', $c === 200);

// 5. Asignación por coordinación a otra sección
[$c] = req('POST', "$base/api/notes/4/assign", $t[101], ['user_id' => 2]);
check('Practicante no puede asignar', $c === 403, "HTTP $c");
[$c] = req('POST', "$base/api/notes/4/assign", $t[105], ['user_id' => 1]);   // Reñaca -> practicante de Zapallar
check('Coordinación asigna nota de Reñaca a 101', $c === 200);
[$c, $d] = req('GET', "$base/api/dashboard", $t[101]);
check('Aparece en Asignados de 101', in_array(4, array_column($d['assigned'], 'id'), true));
[$c] = req('POST', "$base/api/notes/4/claim", $t[103]);
check('Nota asignada no se puede tomar', $c === 409, "HTTP $c");
[$c] = req('POST', "$base/api/notes/5/sections", $t[105], ['section_ids' => [$zapallarId]]);
check('Coordinación corrige sección de nota dudosa', $c === 200);
[$c, $d] = req('GET', "$base/api/dashboard", $t[101]);
check('La nota corregida aparece en Zapallar', in_array(5, array_column($d['mine'], 'id'), true));

// 6. Nota manual
[$c] = req('POST', "$base/api/notes", $t[102], ['title' => '', 'body' => 'x']);
check('Nota manual sin título rechazada', $c === 422, "HTTP $c");
$quinteroId = (int) (req('GET', "$base/api/dashboard", $t[102])[1]['sections'][0]['id'] ?? 0);
[$c, $r] = req('POST', "$base/api/notes", $t[102], ['title' => 'Nota manual de prueba', 'body' => 'Cuerpo manual.', 'section_ids' => [$quinteroId]]);
check('Nota manual creada sin enlace', $c === 201 && is_int($r['id'] ?? null));
[$c, $d] = req('GET', "$base/api/dashboard", $t[102]);
$manual = array_values(array_filter($d['mine'], fn ($n) => $n['id'] === ($r['id'] ?? -1)))[0] ?? null;
check('Nota manual tomada por su autor', ($manual['state'] ?? '') === 'taken' && ($manual['origin'] ?? '') === 'manual');

// 7. Cierre de sesión
req('POST', "$base/api/logout", $t[104]);
[$c] = req('GET', "$base/api/me", $t[104]);
check('Token revocado tras logout', $c === 401);

echo PHP_EOL . ($fails === 0 ? 'TODAS LAS PRUEBAS PASARON' : "$fails PRUEBA(S) FALLARON") . PHP_EOL;
exit($fails === 0 ? 0 : 1);
