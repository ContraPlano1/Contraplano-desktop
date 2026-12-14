# Contraplano Bandeja – Acceso (plugin de WordPress)

Traspaso verificable de identidad de WordPress a la Bandeja Editorial. La app nunca pide ni guarda la contraseña de WordPress,
y el plugin no crea contraseñas de aplicación ni otras credenciales de WordPress.

## Qué hace
1. `wp-admin/admin-post.php?action=cp_bandeja_acceso&state&challenge&port`: si no hay sesión, envía al acceso de WordPress
   (respeta WPS Hide Login mediante `wp_login_url`). Con sesión, muestra «Conectar Contraplano Desktop como <nombre>».
2. Al confirmar (POST con nonce) crea un código de un solo uso válido por 60 s, ligado al usuario y al challenge PKCE,
   y redirige **solo** a `http://127.0.0.1:<port>/bandeja/callback`.
3. `POST /wp-json/contraplano-bandeja/v1/redeem` (servicio → WordPress, firmado con HMAC-SHA256 y marca de tiempo de ±120 s):
   verifica PKCE, borra el código (también si falla) y devuelve el id y login de usuario, el nombre visible, los roles,
   las capacidades `publish_posts` y `edit_others_posts`, y los bloques principal y segundo de «Gestión de Practicantes».

## Instalación en el sitio real (PENDIENTE: coordinar con el responsable)
1. Generar el secreto: `php -r "echo bin2hex(random_bytes(32));"`.
2. En `wp-config.php` (cPanel > Administrador de archivos), antes de «That's all, stop editing»:
   `define('CONTRAPLANO_BANDEJA_SECRET', '<secreto>');`. El mismo valor va en `config.local.php` del servicio.
3. Subir la carpeta `contraplano-bandeja-acceso` a `wp-content/plugins/` (o el ZIP en Plugins > Añadir > Subir) y activarla.
4. Para desactivarlo, basta con desactivar el plugin. No crea tablas. Usa transients que vencen solos.

## Pendiente de verificar en contraplano.cl
Verificado el 2026-12-14 (solo lectura, sin el plugin instalado):
- `admin-post.php` sin sesión responde con `wp_die`, es decir, WordPress procesa la petición y WPS Hide Login no la bloquea.
- La tabla `{prefix}practicantes` usa `id`, `correo_wp`, `bloque_asignado` y `bloque_asignado_2`. Están fijadas en el plugin; si cambian,
  se detectan por nombre y, si no se encuentran, el canje responde `blocks.source = "unmapped"`. Ajuste manual con el filtro `cp_bandeja_practicantes_columns`.
- La API REST responde sin sesión (`/wp-json/` lista los namespaces).

Pendiente al instalar: probar el canje real servicio → WordPress (Cloudflare delante de contraplano.cl; usar `origin_ip` si hay bloqueo).
