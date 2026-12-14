<?php
declare(strict_types=1);

namespace Bandeja;

use PDO;

// Sesiones de la bandeja. El token se entrega una vez al cliente; en la base solo queda su sha256.
final class Auth
{
    public const SESSION_HOURS = 12;

    public function __construct(private PDO $pdo) {}

    public function issueSession(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO sessions (token_hash, user_id, expires_at)
                             VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . self::SESSION_HOURS . ' HOUR)')
                  ->execute([hash('sha256', $token), $userId]);
        return $token;
    }

    /** Usuario autenticado y habilitado en el piloto, o null. */
    public function userFromToken(?string $token): ?array
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT u.id, u.wp_user_id, u.wp_login, u.display_name, u.is_coordinator
            FROM sessions s JOIN users u ON u.id = s.user_id
            WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP() AND u.pilot_enabled = 1');
        $stmt->execute([hash('sha256', $token)]);
        $user = $stmt->fetch();
        return $user ?: null;
    }

    public function revoke(string $token): void
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    }

    /**
     * Traspaso de identidad ya verificada (Fase 2: canje del código de un solo uso emitido por WordPress).
     * Solo crea sesión si el usuario de WP está en la lista blanca del piloto.
     */
    public function sessionForVerifiedWpUser(int $wpUserId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE wp_user_id = ? AND pilot_enabled = 1');
        $stmt->execute([$wpUserId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : $this->issueSession((int) $id);
    }
}
