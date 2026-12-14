-- Lista del piloto por usuario de WordPress: el ID numérico se conoce en el primer acceso.
ALTER TABLE users MODIFY wp_user_id BIGINT UNSIGNED NULL;
ALTER TABLE users ADD UNIQUE KEY uq_users_login (wp_login);
ALTER TABLE users ADD COLUMN can_publish TINYINT(1) NOT NULL DEFAULT 0 AFTER is_coordinator;
ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL;
