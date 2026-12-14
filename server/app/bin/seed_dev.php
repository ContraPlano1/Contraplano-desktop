<?php
declare(strict_types=1);

// Datos ficticios para desarrollo local. Se niega a correr si env != dev.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';
$config = bandeja_config();
if (($config['env'] ?? 'prod') !== 'dev') {
    fwrite(STDERR, "seed_dev solo corre con env=dev\n");
    exit(1);
}
$pdo = Bandeja\Db::connect($config);
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['note_events','note_images','note_sources','note_sections','notes','seen_items','sync_state','sessions','user_sections','sections','users'] as $t) {
    $pdo->exec("TRUNCATE TABLE $t");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

$sections = ['zapallar' => 'Zapallar', 'quintero' => 'Quintero', 'renaca' => 'Reñaca', 'ciencia-tecnologia' => 'Ciencia y Tecnología', 'ambiental' => 'Ambiental'];
$ins = $pdo->prepare('INSERT INTO sections (slug, name) VALUES (?, ?)');
foreach ($sections as $slug => $name) {
    $ins->execute([$slug, $name]);
}
$sid = $pdo->query('SELECT slug, id FROM sections')->fetchAll(PDO::FETCH_KEY_PAIR);

// Cinco participantes ficticios (wp_user_id 101–105) + uno fuera del piloto (106).
$users = [
    [101, 'practicante1', 'Practicante Uno',  0, 1, 'zapallar'],
    [102, 'practicante2', 'Practicante Dos',  0, 1, 'quintero'],
    [103, 'practicante3', 'Practicante Tres', 0, 1, 'renaca'],
    [104, 'practicante4', 'Practicante Cuatro', 0, 1, 'ciencia-tecnologia'],
    [105, 'coordinador',  'Coordinación',     1, 1, 'ambiental'],
    [106, 'externo',      'Usuario fuera del piloto', 0, 0, 'zapallar'],
];
$u = $pdo->prepare('INSERT INTO users (wp_user_id, wp_login, display_name, is_coordinator, pilot_enabled) VALUES (?,?,?,?,?)');
$us = $pdo->prepare("INSERT INTO user_sections (user_id, section_id, is_primary) VALUES (?, ?, 1)");
foreach ($users as [$wp, $login, $name, $coord, $pilot, $sec]) {
    $u->execute([$wp, $login, $name, $coord, $pilot]);
    $us->execute([(int) $pdo->lastInsertId(), $sid[$sec]]);
}

$notes = [
    ['gmail', 'Municipalidad de Zapallar anuncia operativo de verano (ficticio)', 'zapallar', 0, 2],
    ['web',   'Quintero inaugura nueva sede vecinal (ficticio)', 'quintero', 0, 5],
    ['gmail', 'Comunicado con adjunto PDF sobre ciencia escolar (ficticio)', 'ciencia-tecnologia', 1, 1],
    ['web',   'Reñaca: cierre temporal de calle (ficticio)', 'renaca', 0, 30],
    ['gmail', 'Correo dudoso sin sección clara (ficticio)', null, 0, 10],
];
$n = $pdo->prepare("INSERT INTO notes (origin, title, body, has_attachments, needs_review, origin_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP() - INTERVAL ? HOUR)");
$ns = $pdo->prepare('INSERT INTO note_sections (note_id, section_id) VALUES (?, ?)');
$src = $pdo->prepare('INSERT INTO note_sources (note_id, kind, external_key, label) VALUES (?, ?, ?, ?)');
foreach ($notes as $i => [$origin, $title, $sec, $att, $hours]) {
    $n->execute([$origin, $title, "Cuerpo de prueba de la nota $i. Texto ficticio.", $att, $sec === null ? 1 : 0, $hours]);
    $id = (int) $pdo->lastInsertId();
    if ($sec) {
        $ns->execute([$id, $sid[$sec]]);
    }
    $src->execute([$id, $origin, hash('sha256', "seed-$i"), $origin === 'gmail' ? 'remitente@ejemplo.cl' : 'ejemplo.cl']);
}
// Una nota que aparece en dos secciones (un solo responsable y estado).
$ns->execute([1, $sid['ambiental']]);
echo "Datos ficticios cargados.\n";
