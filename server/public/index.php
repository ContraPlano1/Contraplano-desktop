<?php
declare(strict_types=1);

// Front controller de la API de la bandeja. Esta carpeta es la única expuesta en la raíz web;
// el código vive en ../app (o en la ruta indicada por BANDEJA_APP) y la configuración fuera de ambos.
$appDir = getenv('BANDEJA_APP') ?: dirname(__DIR__) . '/app';
require $appDir . '/src/bootstrap.php';

use Bandeja\{Auth, AuthFailed, Conflict, Db, Forbidden, Notes, NotFound, WordPress};

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 4_000_000);
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) {
        respond(400, ['error' => 'JSON no válido']);
    }
    return $data;
}

try {
    $config = bandeja_config();
    $pdo = Db::connect($config);
    $auth = new Auth($pdo);
    $notes = new Notes($pdo);

    $method = $_SERVER['REQUEST_METHOD'];
    $path = '/' . trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
    $path = preg_replace('#^.*?/api#', '/api', $path);

    // Canje del código de un solo uso emitido por WordPress (plugin «Contraplano Bandeja – Acceso»).
    if ($method === 'POST' && $path === '/api/auth/redeem') {
        $body = json_body();
        $code = (string) ($body['code'] ?? '');
        $verifier = (string) ($body['verifier'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $code) || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $verifier)) {
            respond(400, ['error' => 'Solicitud no válida']);
        }
        $wp = new WordPress($pdo, $config);
        try {
            $identity = $wp->redeem($code, $verifier);
        } catch (AuthFailed) {
            respond(401, ['error' => 'No se pudo verificar el acceso con WordPress. Vuelve a intentarlo.']);
        }
        $userId = $wp->syncPilotUser($identity);
        if ($userId === null) {
            respond(403, ['error' => 'Tu cuenta de WordPress no está habilitada para el piloto de la Bandeja Editorial.']);
        }
        respond(200, ['token' => $auth->issueSession($userId)]);
    }

    // Inicio de sesión solo para desarrollo local (datos ficticios). Desactivado fuera de env=dev.
    if ($method === 'POST' && $path === '/api/dev/login') {
        if (($config['env'] ?? 'prod') !== 'dev') {
            respond(404, ['error' => 'No encontrado']);
        }
        $body = json_body();
        $token = $auth->sessionForVerifiedWpUser((int) ($body['wp_user_id'] ?? 0));
        $token ? respond(200, ['token' => $token]) : respond(403, ['error' => 'Usuario fuera del piloto']);
    }

    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = str_starts_with($header, 'Bearer ') ? substr($header, 7) : null;
    $user = $auth->userFromToken($token);
    if (!$user) {
        respond(401, ['error' => 'Sesión no válida']);
    }
    $user['id'] = (int) $user['id'];
    $user['is_coordinator'] = (bool) $user['is_coordinator'];

    if ($method === 'GET' && $path === '/api/me') {
        respond(200, ['user' => $user]);
    }
    if ($method === 'GET' && $path === '/api/dashboard') {
        respond(200, $notes->dashboard($user));
    }
    if ($method === 'POST' && $path === '/api/logout') {
        $auth->revoke($token);
        respond(200, ['ok' => true]);
    }
    if ($method === 'POST' && $path === '/api/notes') {
        $b = json_body();
        $id = $notes->createManual($user, (string) ($b['title'] ?? ''), (string) ($b['body'] ?? ''), (array) ($b['section_ids'] ?? []));
        respond(201, ['id' => $id]);
    }
    if ($method === 'POST' && preg_match('#^/api/notes/(\d+)/(claim|release|assign|sections)$#', $path, $m)) {
        $id = (int) $m[1];
        match ($m[2]) {
            'claim'    => $notes->claim($id, $user),
            'release'  => $notes->release($id, $user),
            'assign'   => $notes->assign($id, (int) (json_body()['user_id'] ?? 0), $user),
            'sections' => $notes->setSections($id, (array) (json_body()['section_ids'] ?? []), $user),
        };
        respond(200, ['ok' => true]);
    }
    respond(404, ['error' => 'No encontrado']);
} catch (Conflict $e) {
    respond(409, ['error' => $e->getMessage()]);
} catch (Forbidden $e) {
    respond(403, ['error' => $e->getMessage()]);
} catch (NotFound $e) {
    respond(404, ['error' => $e->getMessage()]);
} catch (InvalidArgumentException $e) {
    respond(422, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    // Solo el tipo de error al log; nunca contenido de notas, tokens ni credenciales.
    error_log('bandeja: ' . get_class($e) . ' en ' . basename($e->getFile()) . ':' . $e->getLine());
    respond(500, ['error' => 'Error interno']);
}
