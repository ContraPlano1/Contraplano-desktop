-- Bandeja Editorial: esquema inicial (MySQL/MariaDB, InnoDB, utf8mb4).
-- Solo datos temporales de fichas + metadatos mínimos de coordinación. Sin histórico.

CREATE TABLE users (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  wp_user_id       BIGINT UNSIGNED NOT NULL,
  wp_login         VARCHAR(60)  NOT NULL,
  display_name     VARCHAR(250) NOT NULL,
  is_coordinator   TINYINT(1)   NOT NULL DEFAULT 0,  -- rol de la bandeja, distinto de publicar en WP
  pilot_enabled    TINYINT(1)   NOT NULL DEFAULT 0,  -- lista blanca del piloto, validada en el servidor
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_wp (wp_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sections (
  id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug  VARCHAR(80)  NOT NULL,
  name  VARCHAR(120) NOT NULL,
  UNIQUE KEY uq_sections_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Asignación provisional usuario-sección (punto de conexión con el origen real en WordPress).
CREATE TABLE user_sections (
  user_id     INT UNSIGNED NOT NULL,
  section_id  INT UNSIGNED NOT NULL,
  is_primary  TINYINT(1)   NOT NULL DEFAULT 0,
  source      ENUM('provisional','wordpress') NOT NULL DEFAULT 'provisional',
  PRIMARY KEY (user_id, section_id),
  CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_us_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sessions (
  token_hash  CHAR(64)     NOT NULL PRIMARY KEY,     -- sha256 del token; el token en claro nunca se guarda
  user_id     INT UNSIGNED NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at  DATETIME     NOT NULL,
  KEY ix_sessions_exp (expires_at),
  CONSTRAINT fk_sess_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ficha de nota. Un único responsable y estado aunque aparezca en varias secciones.
CREATE TABLE notes (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  origin            ENUM('gmail','web','manual') NOT NULL,
  title             VARCHAR(500)  NOT NULL,
  body              MEDIUMTEXT    NOT NULL,
  state             ENUM('available','taken','assigned','published') NOT NULL DEFAULT 'available',
  owner_user_id     INT UNSIGNED  NULL,
  assigned_by       INT UNSIGNED  NULL,
  needs_review      TINYINT(1)    NOT NULL DEFAULT 0,  -- dudosa / no editorial: solo coordinación
  has_attachments   TINYINT(1)    NOT NULL DEFAULT 0,  -- PDF/Word etc. para revisión manual
  origin_at         DATETIME      NOT NULL,            -- recepción Gmail / primera detección web / creación manual
  last_activity_at  DATETIME      NULL,                -- solo acciones editoriales la renuevan
  wp_post_id        BIGINT UNSIGNED NULL,
  created_by        INT UNSIGNED  NULL,
  version           INT UNSIGNED  NOT NULL DEFAULT 0,
  created_at        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ix_notes_state (state),
  KEY ix_notes_origin_at (origin_at),
  KEY ix_notes_owner (owner_user_id),
  CONSTRAINT fk_notes_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_notes_assigner FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_notes_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE note_sections (
  note_id     BIGINT UNSIGNED NOT NULL,
  section_id  INT UNSIGNED    NOT NULL,
  PRIMARY KEY (note_id, section_id),
  KEY ix_ns_section (section_id),
  CONSTRAINT fk_ns_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE,
  CONSTRAINT fk_ns_section FOREIGN KEY (section_id) REFERENCES sections(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Orígenes de una ficha (Gmail y web pueden coincidir en la misma nota).
CREATE TABLE note_sources (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  note_id      BIGINT UNSIGNED NOT NULL,
  kind         ENUM('gmail','web','manual') NOT NULL,
  external_key CHAR(64)       NULL,        -- sha256(id de mensaje Gmail o URL canónica)
  url          VARCHAR(2000)  NULL,        -- enlace al original (Gmail o web), conserva atribución
  label        VARCHAR(250)   NULL,        -- remitente o medio
  UNIQUE KEY uq_source_ext (kind, external_key),
  CONSTRAINT fk_src_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE note_images (
  id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  note_id   BIGINT UNSIGNED NOT NULL,
  stored_as VARCHAR(120)    NOT NULL,      -- nombre generado por el servidor, nunca el original
  mime      ENUM('image/jpeg','image/webp') NOT NULL,
  bytes     INT UNSIGNED    NOT NULL,
  sha256    CHAR(64)        NOT NULL,
  CONSTRAINT fk_img_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Evita reimportar elementos vencidos sin guardar contenido: solo hash y fecha de caducidad.
CREATE TABLE seen_items (
  kind          ENUM('gmail','web') NOT NULL,
  external_key  CHAR(64)  NOT NULL,
  forget_after  DATETIME  NOT NULL,
  PRIMARY KEY (kind, external_key),
  KEY ix_seen_forget (forget_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Estado de sincronización y exclusión mutua por origen.
CREATE TABLE sync_state (
  source_key     VARCHAR(120) NOT NULL PRIMARY KEY,   -- 'gmail' o 'web:<slug>'
  cursor_value   VARCHAR(500) NULL,
  interval_min   SMALLINT UNSIGNED NOT NULL DEFAULT 10,
  locked_until   DATETIME     NULL,
  lock_owner     CHAR(32)     NULL,
  last_run_at    DATETIME     NULL,
  last_ok_at     DATETIME     NULL,
  last_error     VARCHAR(500) NULL,                    -- código/mensaje técnico, sin contenido
  manual_requested_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bitácora mínima de acciones (sin texto de comunicados).
CREATE TABLE note_events (
  id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  note_id   BIGINT UNSIGNED NOT NULL,
  user_id   INT UNSIGNED    NULL,
  action    VARCHAR(40)     NOT NULL,
  at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ev_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
