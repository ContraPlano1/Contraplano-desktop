<?php
declare(strict_types=1);

namespace Bandeja;

use PDO;

final class Db
{
    public static function connect(array $config): PDO
    {
        $db = $config['db'];
        $pdo = new PDO($db['dsn'], $db['user'], $db['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // Todo el servicio trabaja en UTC; la presentación convierte a America/Santiago.
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
}
