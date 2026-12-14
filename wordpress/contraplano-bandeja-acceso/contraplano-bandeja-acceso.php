<?php
/**
 * Plugin Name: Contraplano Bandeja – Acceso
 * Description: Traspaso verificable de identidad de WordPress a la Bandeja Editorial de Contraplano Desktop (código de un solo uso + PKCE + canje firmado). No guarda contraseñas ni crea credenciales de WordPress.
 * Version: 0.1.0
 * Requires PHP: 8.1
 * Author: Equipo Bandeja Editorial
 * License: GPL2
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
 * Flujo:
 *  1. La app abre  wp-admin/admin-post.php?action=cp_bandeja_acceso&state=…&challenge=…&port=…
 *     Si no hay sesión, WordPress (y WPS Hide Login) llevan al acceso y vuelven aquí.
 *  2. El usuario confirma «Conectar». Se crea un código de un solo uso (60 s) ligado a su ID y al challenge PKCE.
 *  3. Redirección a http://127.0.0.1:<port>/bandeja/callback?code=…&state=…  (solo loopback).
 *  4. El servicio de la bandeja canjea el código en POST /wp-json/contraplano-bandeja/v1/redeem
 *     con el verifier PKCE y una firma HMAC (secreto compartido CONTRAPLANO_BANDEJA_SECRET en wp-config.php).
 *  5. Respuesta: identidad, capacidades efectivas y bloques de «Gestión de Practicantes».
 */

const CP_BANDEJA_CODE_TTL = 60;          // segundos de vida del código
const CP_BANDEJA_SIGNATURE_SKEW = 120;   // tolerancia de reloj para la firma

function cp_bandeja_secret(): ?string
{
    $secret = defined('CONTRAPLANO_BANDEJA_SECRET') ? (string) CONTRAPLANO_BANDEJA_SECRET : '';
    return strlen($secret) >= 32 ? $secret : null;
}

/** Parámetros de la solicitud de la app, validados. */
function cp_bandeja_request_params(array $src): ?array
{
    $state = isset($src['state']) ? (string) wp_unslash($src['state']) : '';
    $challenge = isset($src['challenge']) ? (string) wp_unslash($src['challenge']) : '';
    $port = isset($src['port']) ? (int) $src['port'] : 0;
    if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state)
        || !preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)      // base64url(sha256) sin relleno
        || $port < 1024 || $port > 65535) {
        return null;
    }
    return ['state' => $state, 'challenge' => $challenge, 'port' => $port];
}

// Sin sesión: enviar al acceso (respeta WPS Hide Login) y volver con los mismos parámetros.
add_action('admin_post_nopriv_cp_bandeja_acceso', function (): void {
    $params = cp_bandeja_request_params($_GET);
    if (!$params) {
        wp_die('Solicitud de acceso no válida.', 'Bandeja Editorial', ['response' => 400]);
    }
    $back = add_query_arg(['action' => 'cp_bandeja_acceso'] + $params, admin_url('admin-post.php'));
    wp_safe_redirect(wp_login_url($back));
    exit;
});

// Con sesión: pantalla de confirmación (GET) y emisión del código (POST con nonce).
add_action('admin_post_cp_bandeja_acceso', function (): void {
    nocache_headers();
    header('X-Frame-Options: DENY');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $params = cp_bandeja_request_params($method === 'POST' ? $_POST : $_GET);
    if (!$params) {
        wp_die('Solicitud de acceso no válida.', 'Bandeja Editorial', ['response' => 400]);
    }
    if (!cp_bandeja_secret()) {
        wp_die('La Bandeja Editorial no está configurada en este sitio.', 'Bandeja Editorial', ['response' => 503]);
    }
    $user = wp_get_current_user();

    if ($method !== 'POST') {
        cp_bandeja_render_confirm($user, $params);
        exit;
    }
    check_admin_referer('cp_bandeja_acceso');

    $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    set_transient('cp_bandeja_code_' . hash('sha256', $code), [
        'user_id'   => (int) $user->ID,
        'challenge' => $params['challenge'],
        'expires'   => time() + CP_BANDEJA_CODE_TTL,
    ], CP_BANDEJA_CODE_TTL);

    // Destino fijo en loopback: nunca un host recibido de fuera.
    $target = sprintf('http://127.0.0.1:%d/bandeja/callback?%s', $params['port'],
        http_build_query(['code' => $code, 'state' => $params['state']]));
    wp_redirect($target, 302, 'Contraplano Bandeja');
    exit;
});

function cp_bandeja_render_confirm(WP_User $user, array $params): void
{
    $name = esc_html($user->display_name ?: $user->user_login);
    $action = esc_url(admin_url('admin-post.php'));
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Conectar Bandeja Editorial</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:440px;margin:12vh auto;padding:0 20px;color:#1d2327}'
        . 'button{font:inherit;padding:10px 18px;border:0;border-radius:6px;background:#2271b1;color:#fff;cursor:pointer}p.small{color:#646970;font-size:14px}</style></head><body>'
        . '<h1>Bandeja Editorial</h1>'
        . "<p>Vas a conectar <strong>Contraplano Desktop</strong> como <strong>{$name}</strong>.</p>"
        . "<form method=\"post\" action=\"{$action}\">";
    wp_nonce_field('cp_bandeja_acceso');
    foreach (['action' => 'cp_bandeja_acceso'] + $params as $k => $v) {
        printf('<input type="hidden" name="%s" value="%s">', esc_attr($k), esc_attr((string) $v));
    }
    echo '<button type="submit">Conectar</button></form>'
        . '<p class="small">No se comparte tu contraseña. Si no abriste la Bandeja Editorial, cierra esta pestaña.</p></body></html>';
}

add_action('rest_api_init', function (): void {
    register_rest_route('contraplano-bandeja/v1', '/redeem', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true',   // la autorización es la firma HMAC + PKCE
        'callback'            => 'cp_bandeja_redeem',
    ]);
});

function cp_bandeja_redeem(WP_REST_Request $request)
{
    $secret = cp_bandeja_secret();
    if (!$secret) {
        return new WP_Error('cp_bandeja_not_configured', 'No configurado', ['status' => 503]);
    }
    $ts = (string) $request->get_header('x_bandeja_timestamp');
    $sig = (string) $request->get_header('x_bandeja_signature');
    $body = (string) $request->get_body();
    if (!ctype_digit($ts) || abs(time() - (int) $ts) > CP_BANDEJA_SIGNATURE_SKEW
        || !hash_equals(hash_hmac('sha256', $ts . "\n" . $body, $secret), $sig)) {
        return new WP_Error('cp_bandeja_bad_signature', 'Firma no válida', ['status' => 401]);
    }
    $data = json_decode($body, true);
    $code = is_array($data) ? (string) ($data['code'] ?? '') : '';
    $verifier = is_array($data) ? (string) ($data['verifier'] ?? '') : '';
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $code) || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $verifier)) {
        return new WP_Error('cp_bandeja_bad_request', 'Solicitud no válida', ['status' => 400]);
    }
    $key = 'cp_bandeja_code_' . hash('sha256', $code);
    $entry = get_transient($key);
    delete_transient($key);   // un solo uso, también si falla la verificación
    if (!is_array($entry) || ($entry['expires'] ?? 0) < time()) {
        return new WP_Error('cp_bandeja_invalid_code', 'Código vencido o ya usado', ['status' => 400]);
    }
    $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    if (!hash_equals($entry['challenge'], $expected)) {
        return new WP_Error('cp_bandeja_invalid_code', 'Código vencido o ya usado', ['status' => 400]);
    }
    $user = get_userdata((int) $entry['user_id']);
    if (!$user) {
        return new WP_Error('cp_bandeja_invalid_code', 'Código vencido o ya usado', ['status' => 400]);
    }
    return rest_ensure_response([
        'wp_user_id'    => (int) $user->ID,
        'login'         => $user->user_login,
        'display_name'  => $user->display_name,
        'roles'         => array_values($user->roles),
        'capabilities'  => [
            'publish_posts'     => user_can($user, 'publish_posts'),
            'edit_others_posts' => user_can($user, 'edit_others_posts'),
        ],
        'blocks'        => cp_bandeja_blocks_for($user),
    ]);
}

/**
 * Bloques de «Gestión de Practicantes - Contra Plano» (tabla {prefix}practicantes), por correo del usuario.
 * Detecta las columnas por nombre porque el plugin no documenta su esquema; el filtro
 * 'cp_bandeja_practicantes_columns' permite fijarlas: ['email' => '...', 'primary' => '...', 'secondary' => '...'].
 */
function cp_bandeja_blocks_for(WP_User $user): array
{
    global $wpdb;
    $result = ['source' => 'none', 'primary' => null, 'secondary' => null];
    $table = $wpdb->prefix . 'practicantes';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        return $result;
    }
    $columns = apply_filters('cp_bandeja_practicantes_columns', cp_bandeja_columns($table));
    if (empty($columns['email']) || empty($columns['primary'])) {
        $result['source'] = 'unmapped';
        return $result;
    }
    $select = '`' . esc_sql($columns['primary']) . '` AS p'
        . (!empty($columns['secondary']) ? ', `' . esc_sql($columns['secondary']) . '` AS s' : ', NULL AS s');
    $order = !empty($columns['id']) ? ' ORDER BY `' . esc_sql($columns['id']) . '` DESC' : '';   // si hay varias fichas, la más reciente
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT $select FROM `$table` WHERE LOWER(`" . esc_sql($columns['email']) . '`) = LOWER(%s)' . $order . ' LIMIT 1',
        $user->user_email
    ), ARRAY_A);
    $result['source'] = 'gestion-practicantes';
    if ($row) {
        $clean = fn ($v) => (is_string($v) && trim($v) !== '') ? trim($v) : null;
        $result['primary'] = $clean($row['p']);
        $result['secondary'] = $clean($row['s']);
    }
    return $result;
}

/** Esquema conocido de Gestión de Practicantes 1.7.1 (verificado en contraplano.cl el 2026-12-14); si cambia, se detecta por nombre. */
function cp_bandeja_columns(string $table): array
{
    global $wpdb;
    $names = $wpdb->get_col("SHOW COLUMNS FROM `$table`");
    $known = ['id' => 'id', 'email' => 'correo_wp', 'primary' => 'bloque_asignado', 'secondary' => 'bloque_asignado_2'];
    if (!array_diff(array_values($known), $names)) {
        return $known;
    }
    return cp_bandeja_detect_columns($names);
}

function cp_bandeja_detect_columns(array $names): array
{
    $found = ['id' => null, 'email' => null, 'primary' => null, 'secondary' => null];
    foreach ($names as $name) {
        $n = strtolower($name);
        if ($n === 'id') {
            $found['id'] = $name;
        } elseif (!$found['email'] && (str_contains($n, 'correo') || str_contains($n, 'email'))) {
            $found['email'] = $name;
        } elseif (str_contains($n, 'bloque')) {
            if (preg_match('/segund|secund|2/', $n)) {
                $found['secondary'] ??= $name;
            } else {
                $found['primary'] ??= $name;
            }
        }
    }
    return $found;
}
