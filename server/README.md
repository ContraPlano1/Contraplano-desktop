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
php app/bin/seed_dev.php                       # 5 participantes ficticios (wp_user_id 101-105; 105 = coordinación) + 1 fuera del piloto
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8099 -t public public/index.php
BASE=http://127.0.0.1:8099 php tests/api_test.php
BASE=http://127.0.0.1:8099 php tests/race_test.php 40
```
En Windows: PHP 8.3 de windows.php.net (habilitar extensiones en php.ini) y MariaDB o MySQL local.

## API (estado actual)
Autenticación: `Authorization: Bearer <token>` (la base solo guarda el sha256 del token).

| Método y ruta | Quién | Efecto |
|---|---|---|
| POST /api/dev/login `{wp_user_id}` | solo env=dev | Sesión para un usuario ficticio del piloto. En Fase 2 se reemplaza por el canje del código emitido por WordPress. |
| GET /api/me | participante | Usuario actual |
| GET /api/dashboard | participante | `sections`, `mine` (mi sección), `assigned`, `others`, `review` (solo coordinación). Gmail primero y luego lo más reciente. |
| POST /api/notes `{title, body, section_ids}` | participante | Nota manual. Queda tomada por su autor. |
| POST /api/notes/{id}/claim | participante | Toma atómica (409 si ya no está disponible) |
| POST /api/notes/{id}/release | responsable o coordinación | Vuelve a Disponible |
| POST /api/notes/{id}/assign `{user_id}` | coordinación | Asigna, también a alguien de otra sección |
| POST /api/notes/{id}/sections `{section_ids}` | coordinación | Corrige la sección y saca la nota de revisión |
| POST /api/logout | participante | Revoca el token |

## Decisiones
- Atomicidad: cada cambio de responsable es un `UPDATE ... WHERE state = ...` condicional y se comprueba `rowCount() === 1`.
- Una nota en varias secciones comparte responsable y estado (tabla `note_sections`).
- Los logs del servidor registran solo el tipo de error, archivo y línea. Nunca contenido, tokens ni credenciales.
- La bandeja no usa `Contraplano_Diagnostico` ni ntfy (opción A). Mover el diagnóstico a este servicio queda pendiente (opción B).
- Todo en UTC. La presentación convierte a America/Santiago.

## Despliegue (pendiente de HTTPS en desktop-test.contraplano.cl)
Se documentará en detalle al desbloquear la Fase 0: `public/` a la raíz del subdominio, `app/` y `config.local.php` fuera de ella,
migraciones mediante un Cron de una sola ejecución con `/usr/local/bin/ea-php83`.
