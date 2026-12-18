<?php

declare(strict_types=1);

namespace CentralCatalog\Database;

use PDO;

/**
 * Conexiunea la baza de date SQLite prin PDO.
 */
class Connection
{
    private ?PDO $pdo;

    /**
     * @param string $databasePath Calea absolută către fișierul .sqlite.
     */
    public function __construct(string $databasePath)
    {
        $this->pdo = $this->createPdo($databasePath);
        $this->pdo->exec('PRAGMA foreign_keys = ON;');
        $this->pdo->exec('PRAGMA busy_timeout = 10000;'); // 10 secunde pentru shared hosting
    }

    public function getPdo(): PDO
    {
        if ($this->pdo === null) {
            throw new \RuntimeException('Conexiunea a fost închisă.');
        }
        return $this->pdo;
    }

    /**
     * Eliberează referința către obiectul PDO.
     */
    public function close(): void
    {
        $this->pdo = null;
    }

    public function isForeignKeysEnabled(): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        $row = $this->pdo->query('PRAGMA foreign_keys;')->fetch(PDO::FETCH_ASSOC);
        return ($row['foreign_keys'] ?? '0') === '1';
    }

    private function createPdo(string $databasePath): PDO
    {
        $dir = dirname($databasePath);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException(sprintf(
                    'Directorul bazei de date nu poate fi creat: %s',
                    $dir
                ));
            }
        }

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];

        try {
            return new PDO('sqlite:' . $databasePath, null, null, $options);
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                'Conectarea la baza de date SQLite a eșuat.',
                0,
                $e
            );
        }
    }
}
