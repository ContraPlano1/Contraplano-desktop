# Bandeja Editorial — servicio central (PHP 8.3 + MySQL)

Servicio de la Bandeja Editorial para Contraplano Desktop. Sin dependencias externas ni Composer:
el hosting no tiene Terminal y todo debe poder desplegarse con el Administrador de archivos y Cron.

## Estructura
```
server/
  public/            -> lo único que va en la raíz web del subdominio (index.php = API)
  app/src/           -> código (fuera de la raíz web en el servidor)
  app/migrations/    -> migraciones SQL versionadas (001_, 002_, ...)
  app/bin/           -> tareas CLI: migrate.php, seed_dev.php (solo dev)
  tests/             -> pruebas de extremo a extremo
  config.example.php -> plantilla; la copia real (config.local.php) NUNCA se sube
```

## Entorno local (probado con PHP 8.3.6 y MariaDB 10.11)
Extensiones necesarias: pdo_mysql, curl, mbstring, fileinfo.
```bash
# base de datos
mysql -uroot -e "CREATE DATABASE bandeja_dev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER 'bandeja'@'localhost' IDENTIFIED BY 'dev-only'; GRANT ALL ON bandeja_dev.* TO 'bandeja'@'localhost';"
cp config.example.php config.local.php        # ajustar credenciales; env = 'dev'
php app/bin/migrate.php
php app/bin/pilot_users.php                    # lista blanca desde 'pilot' en config.local.php
php app/bin/seed_dev.php                       # SOLO en una base de pruebas: borra usuarios y notas y crea 5 ficticios (wp_user_id 101-105)
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8099 -t public public/index.php
BASE=http://127.0.0.1:8099 php tests/api_test.php
BASE=http://127.0.0.1:8099 php tests/race_test.php 40
```
En Windows: PHP 8.3 de windows.php.net (habilitar extensiones en php.ini) y MariaDB o MySQL local.

## API (estado actual)
Autenticación: `Authorization: Bearer <token>` (la base solo guarda el sha256 del token).

| Método y ruta | Quién | Efecto |
|---|---|---|
| POST /api/auth/redeem `{code, verifier}` | público | Canjea con WordPress el código del plugin «Contraplano Bandeja – Acceso» (HMAC + PKCE). Solo da sesión a la lista del piloto. Sincroniza el nombre, la capacidad de publicar y los bloques. |
| POST /api/dev/login `{wp_user_id}` | solo env=dev | Sesión para un usuario ficticio (pruebas sin WordPress). |
| GET /api/me | participante | Usuario actual |
| GET /api/dashboard | participante | `sections`, `mine` (mi sección), `assigned`, `others`, `review` (solo coordinación). Gmail primero y luego lo más reciente. |
| POST /api/notes `{title, body, section_ids}` | participante | Nota manual. Queda tomada por su autor. |
| POST /api/notes/{id}/claim | participante | Toma atómica (409 si ya no está disponible) |
| POST /api/notes/{id}/release | responsable o coordinación | Vuelve a Disponible |
| POST /api/notes/{id}/assign `{user_id}` | coordinación | Asigna, también a alguien de otra sección |
| POST /api/notes/{id}/sections `{section_ids}` | coordinación | Corrige la sección y saca la nota de revisión |
| POST /api/logout | participante | Revoca el token |

## Prueba del acceso con un WordPress local
1. WordPress 7.1.x local (p. ej. `git clone --depth 1 --branch 7.1.5 https://github.com/WordPress/WordPress.git`) con `php -S 127.0.0.1:8088`.
2. Enlazar `wordpress/contraplano-bandeja-acceso` en `wp-content/plugins/` y activarlo. Definir `CONTRAPLANO_BANDEJA_SECRET` en wp-config.
3. Crear usuarios de prueba con los logins del piloto, más uno fuera de él, y una tabla `wp_practicantes` ficticia (correo, bloque_asignado, segundo_bloque).
4. En `config.local.php`: `wordpress.base_url = http://127.0.0.1:8088`, el mismo secreto y `allow_http = true`.
5. `WP_BASE=http://127.0.0.1:8088 SERVICE=http://127.0.0.1:8100 WP_TEST_PASS=... WP_SECRET=... python -m unittest src/tests_bandeja/test_auth_e2e.py -v`

## Decisiones
- Atomicidad: cada cambio de responsable es un `UPDATE ... WHERE state = ...` condicional y se comprueba `rowCount() === 1`.
- Una nota en varias secciones comparte responsable y estado (tabla `note_sections`).
- Los logs del servidor registran solo el tipo de error, archivo y línea. Nunca contenido, tokens ni credenciales.
- La bandeja no usa `Contraplano_Diagnostico` ni ntfy (opción A). Mover el diagnóstico a este servicio queda pendiente (opción B).
- Todo en UTC. La presentación convierte a America/Santiago.

## Despliegue (pendiente de HTTPS en desktop-test.contraplano.cl)
Se documentará en detalle al desbloquear la Fase 0: `public/` a la raíz del subdominio, `app/` y `config.local.php` fuera de ella,
migraciones mediante un Cron de una sola ejecución con `/usr/local/bin/ea-php83`.
