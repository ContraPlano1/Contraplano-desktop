<?php
declare(strict_types=1);

namespace Bandeja;

use PDO;

// Migraciones versionadas: aplica en orden los .sql de app/migrations que no estén registrados.
final class Migrator
{
    public function __construct(private PDO $pdo, private string $dir) {}

    /** @return string[] migraciones aplicadas en esta ejecución */
    public function run(): array
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            name VARCHAR(190) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $done = $this->pdo->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $files = glob($this->dir . '/*.sql');
        sort($files, SORT_STRING);
        $applied = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            foreach (self::statements((string) file_get_contents($file)) as $sql) {
                $this->pdo->exec($sql);   // DDL en MySQL no es transaccional: cada migración debe ser pequeña
            }
            $this->pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)')->execute([$name]);
            $applied[] = $name;
        }
        return $applied;
    }

    /** @return string[] */
    private static function statements(string $sql): array
    {
        // Quita comentarios "-- ..." (también al final de línea). Las migraciones no deben usar "--" ni ";" dentro de literales.
        $sql = preg_replace('/--[^\n]*/', '', $sql);
        return array_values(array_filter(array_map('trim', explode(';', $sql)), fn ($s) => $s !== ''));
    }
}
