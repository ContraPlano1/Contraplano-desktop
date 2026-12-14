<?php
declare(strict_types=1);

namespace Bandeja;

use PDO;

final class AuthFailed extends \RuntimeException {}

// Canje del código emitido por el plugin «Contraplano Bandeja – Acceso» y sincronización de identidad y bloques.
final class WordPress
{
    public function __construct(private PDO $pdo, private array $config) {}

    /** Llamada servidor a servidor, firmada con HMAC. Devuelve la identidad verificada. */
    public function redeem(string $code, string $verifier): array
    {
        $wp = $this->config['wordpress'] ?? [];
        $base = rtrim((string) ($wp['base_url'] ?? ''), '/');
        $secret = (string) ($wp['secret'] ?? '');
        if ($base === '' || strlen($secret) < 32) {
            throw new \RuntimeException('WordPress no configurado');
        }
        $body = json_encode(['code' => $code, 'verifier' => $verifier]);
        $ts = (string) time();
        $ch = curl_init($base . '/wp-json/contraplano-bandeja/v1/redeem');
        // Opcional: llamar al WordPress directo en el servidor de origen (sin pasar por Cloudflare),
        // p. ej. 'origin_ip' => '216.185.51.20'. TLS se sigue validando contra el nombre del sitio.
        $originIp = (string) ($wp['origin_ip'] ?? '');
        if ($originIp !== '' && filter_var($originIp, FILTER_VALIDATE_IP)) {
            $host = (string) parse_url($base, PHP_URL_HOST);
            $port = (int) (parse_url($base, PHP_URL_PORT) ?: (str_starts_with($base, 'https:') ? 443 : 80));
            curl_setopt($ch, CURLOPT_RESOLVE, ["$host:$port:$originIp"]);
        }
        curl_setopt_array($ch, [
            CURLOPT_USERAGENT => 'ContraplanoBandeja/0.1 (+servicio de la Bandeja Editorial)',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (($wp['allow_http'] ?? false) ? CURLPROTO_HTTP : 0),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Bandeja-Timestamp: ' . $ts,
                'X-Bandeja-Signature: ' . hash_hmac('sha256', $ts . "\n" . $body, $secret),
            ],
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status !== 200 || !is_array($data) || !is_int($data['wp_user_id'] ?? null) || !is_string($data['login'] ?? null)) {
            throw new AuthFailed('Canje rechazado por WordPress (HTTP ' . $status . ')');
        }
        return $data;
    }

    /**
     * Vincula la identidad con la lista del piloto (por login) y actualiza bloques.
     * @return int|null id interno, o null si no está en el piloto
     */
    public function syncPilotUser(array $identity): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id, wp_user_id FROM users WHERE wp_login = ? AND pilot_enabled = 1');
        $stmt->execute([$identity['login']]);
        $row = $stmt->fetch();
        if (!$row || ($row['wp_user_id'] !== null && (int) $row['wp_user_id'] !== $identity['wp_user_id'])) {
            return null;   // fuera del piloto, o el login cambió de dueño en WordPress
        }
        $id = (int) $row['id'];
        $this->pdo->prepare('UPDATE users SET wp_user_id = ?, display_name = ?, can_publish = ?, last_login_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([$identity['wp_user_id'], mb_substr((string) ($identity['display_name'] ?? $identity['login']), 0, 250),
                       !empty($identity['capabilities']['publish_posts']) ? 1 : 0, $id]);

        $blocks = $identity['blocks'] ?? [];
        if (($blocks['source'] ?? '') === 'gestion-practicantes') {
            $this->pdo->beginTransaction();
            try {
            $this->pdo->prepare("DELETE FROM user_sections WHERE user_id = ? AND source = 'wordpress'")->execute([$id]);
            foreach (['primary' => 1, 'secondary' => 0] as $key => $isPrimary) {
                $name = $blocks[$key] ?? null;
                if (!is_string($name) || $name === '') {
                    continue;
                }
                $sectionId = $this->sectionId($name);
                if ($isPrimary) {
                    $this->pdo->prepare('UPDATE user_sections SET is_primary = 0 WHERE user_id = ?')->execute([$id]);
                }
                $this->pdo->prepare("INSERT INTO user_sections (user_id, section_id, is_primary, source) VALUES (?, ?, ?, 'wordpress')
                    ON DUPLICATE KEY UPDATE is_primary = VALUES(is_primary), source = 'wordpress'")
                    ->execute([$id, $sectionId, $isPrimary]);
            }
            $this->pdo->commit();
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        }
        return $id;
    }

    /** Busca la sección por slug normalizado; la crea si el bloque es nuevo en WordPress. */
    private function sectionId(string $name): int
    {
        $slug = self::slug($name);
        $stmt = $this->pdo->prepare('SELECT id FROM sections WHERE slug = ?');
        $stmt->execute([$slug]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        $this->pdo->prepare('INSERT INTO sections (slug, name) VALUES (?, ?)')->execute([$slug, mb_substr($name, 0, 120)]);
        return (int) $this->pdo->lastInsertId();
    }

    public static function slug(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name;
        return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
    }
}
