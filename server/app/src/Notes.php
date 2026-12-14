<?php
declare(strict_types=1);

namespace Bandeja;

use PDO;

final class Conflict extends \RuntimeException {}
final class Forbidden extends \RuntimeException {}
final class NotFound extends \RuntimeException {}

// Operaciones sobre fichas. Cada cambio de responsable es un UPDATE condicional (atómico en InnoDB):
// si dos usuarios toman la misma nota, solo uno afecta la fila.
final class Notes
{
    public function __construct(private PDO $pdo) {}

    public function claim(int $noteId, array $user): void
    {
        $stmt = $this->pdo->prepare("UPDATE notes
            SET state = 'taken', owner_user_id = ?, assigned_by = NULL,
                last_activity_at = UTC_TIMESTAMP(), version = version + 1
            WHERE id = ? AND state = 'available' AND needs_review = 0");
        $stmt->execute([$user['id'], $noteId]);
        if ($stmt->rowCount() !== 1) {
            $this->assertExists($noteId);
            throw new Conflict('La nota ya no está disponible.');
        }
        $this->event($noteId, (int) $user['id'], 'claim');
    }

    public function release(int $noteId, array $user): void
    {
        // El practicante libera lo que tomó; coordinación puede liberar cualquier nota tomada o asignada.
        $sql = "UPDATE notes SET state = 'available', owner_user_id = NULL, assigned_by = NULL,
                    last_activity_at = UTC_TIMESTAMP(), version = version + 1
                WHERE id = ? AND state IN ('taken','assigned')";
        $params = [$noteId];
        if (!$user['is_coordinator']) {
            $sql .= " AND state = 'taken' AND owner_user_id = ?";
            $params[] = $user['id'];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) {
            $this->assertExists($noteId);
            throw new Conflict('No puedes liberar esta nota.');
        }
        $this->event($noteId, (int) $user['id'], 'release');
    }

    public function assign(int $noteId, int $targetUserId, array $coordinator): void
    {
        $this->requireCoordinator($coordinator);
        $target = $this->pdo->prepare('SELECT 1 FROM users WHERE id = ? AND pilot_enabled = 1');
        $target->execute([$targetUserId]);
        if (!$target->fetchColumn()) {
            throw new NotFound('Usuario de destino no habilitado.');
        }
        $stmt = $this->pdo->prepare("UPDATE notes SET state = 'assigned', owner_user_id = ?, assigned_by = ?,
                needs_review = 0, last_activity_at = UTC_TIMESTAMP(), version = version + 1
            WHERE id = ? AND state <> 'published'");
        $stmt->execute([$targetUserId, $coordinator['id'], $noteId]);
        if ($stmt->rowCount() !== 1) {
            $this->assertExists($noteId);
            throw new Conflict('La nota ya fue publicada.');
        }
        $this->event($noteId, (int) $coordinator['id'], 'assign');
    }

    /** @param int[] $sectionIds */
    public function setSections(int $noteId, array $sectionIds, array $coordinator): void
    {
        $this->requireCoordinator($coordinator);
        $this->assertExists($noteId);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM note_sections WHERE note_id = ?')->execute([$noteId]);
            $ins = $this->pdo->prepare('INSERT INTO note_sections (note_id, section_id) VALUES (?, ?)');
            foreach (array_unique(array_map('intval', $sectionIds)) as $sid) {
                $ins->execute([$noteId, $sid]);
            }
            $this->pdo->prepare('UPDATE notes SET needs_review = 0, version = version + 1 WHERE id = ?')->execute([$noteId]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->event($noteId, (int) $coordinator['id'], 'set_sections');
    }

    /** Nota manual: título y cuerpo obligatorios; sin enlace ni fuente externa. Queda tomada por su autor. */
    public function createManual(array $user, string $title, string $body, array $sectionIds): int
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '' || mb_strlen($title) > 500 || strlen($body) > 2_000_000) {
            throw new \InvalidArgumentException('Título y cuerpo son obligatorios.');
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("INSERT INTO notes (origin, title, body, state, owner_user_id, origin_at, last_activity_at, created_by)
                VALUES ('manual', ?, ?, 'taken', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?)")
                ->execute([$title, $body, $user['id'], $user['id']]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO note_sources (note_id, kind, label) VALUES (?, 'manual', ?)")
                ->execute([$id, $user['display_name']]);
            $ins = $this->pdo->prepare('INSERT INTO note_sections (note_id, section_id) VALUES (?, ?)');
            foreach (array_unique(array_map('intval', $sectionIds)) as $sid) {
                $ins->execute([$id, $sid]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->event($id, (int) $user['id'], 'create_manual');
        return $id;
    }

    /**
     * Dashboard en el orden acordado: sección del usuario, asignados, otras notas.
     * Gmail primero; dentro de cada origen, lo más reciente primero.
     */
    public function dashboard(array $user): array
    {
        $sec = $this->pdo->prepare('SELECT s.id, s.slug, s.name, us.is_primary FROM user_sections us
            JOIN sections s ON s.id = us.section_id WHERE us.user_id = ? ORDER BY us.is_primary DESC, s.name');
        $sec->execute([$user['id']]);
        $sections = $sec->fetchAll();
        $mySectionIds = array_map(fn ($s) => (int) $s['id'], $sections);

        $reviewFilter = $user['is_coordinator'] ? '' : 'AND n.needs_review = 0';
        $rows = $this->pdo->query("SELECT n.id, n.origin, n.title, n.state, n.owner_user_id, n.needs_review,
                n.has_attachments, n.origin_at, n.wp_post_id, n.version, u.display_name AS owner_name,
                GROUP_CONCAT(DISTINCT ns.section_id) AS section_ids,
                GROUP_CONCAT(DISTINCT src.kind) AS source_kinds
            FROM notes n
            LEFT JOIN users u ON u.id = n.owner_user_id
            LEFT JOIN note_sections ns ON ns.note_id = n.id
            LEFT JOIN note_sources src ON src.note_id = n.id
            WHERE 1=1 $reviewFilter
            GROUP BY n.id
            ORDER BY (n.origin = 'gmail') DESC, n.origin_at DESC, n.id DESC
            LIMIT 500")->fetchAll();

        $out = ['user' => $user, 'sections' => $sections, 'mine' => [], 'assigned' => [], 'others' => [], 'review' => []];
        foreach ($rows as $r) {
            $r['section_ids'] = $r['section_ids'] ? array_map('intval', explode(',', $r['section_ids'])) : [];
            $r['source_kinds'] = $r['source_kinds'] ? explode(',', $r['source_kinds']) : [];
            if ($r['needs_review']) {
                $out['review'][] = $r;
            } elseif ($r['state'] === 'assigned' && (int) $r['owner_user_id'] === (int) $user['id']) {
                $out['assigned'][] = $r;
            } elseif (array_intersect($r['section_ids'], $mySectionIds)) {
                $out['mine'][] = $r;
            } else {
                $out['others'][] = $r;
            }
        }
        return $out;
    }

    private function requireCoordinator(array $user): void
    {
        if (empty($user['is_coordinator'])) {
            throw new Forbidden('Solo coordinación puede hacer esto.');
        }
    }

    private function assertExists(int $noteId): void
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM notes WHERE id = ?');
        $stmt->execute([$noteId]);
        if (!$stmt->fetchColumn()) {
            throw new NotFound('Nota no encontrada.');
        }
    }

    private function event(int $noteId, int $userId, string $action): void
    {
        $this->pdo->prepare('INSERT INTO note_events (note_id, user_id, action) VALUES (?, ?, ?)')
            ->execute([$noteId, $userId, $action]);
    }
}
