<?php

declare(strict_types=1);

namespace CentralCatalog\Database;

use PDO;

/**
 * Conexiunea la baza de date SQLite prin PDO.
 *
 * Responsabilități:
 *  - deschide un PDO SQLite cu erori la modul excepție;
 *  - activează PRAGMA foreign_keys = ON la fiecare deschidere;
 *  - creează directorul bazei de date dacă nu există și se poate;
 *  - expone erori de conectare prin excepție, fără a le înghiți.
 *
 * Nu creează tabele de business în această etapă.
 */
class Connection
{
    private $pdo;

    /**
     * @param string $databasePath Calea absolută către fișierul .sqlite.
     */
    public function __construct(string $databasePath)
    {
        $this->pdo = $this->createPdo($databasePath);
        $this->pdo->exec('PRAGMA foreign_keys = ON;');
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function isForeignKeysEnabled(): bool
    {
        $row = $this->pdo->query('PRAGMA foreign_keys;')->fetch(PDO::FETCH_ASSOC);
        return ($row['foreign_keys'] ?? '0') === '1';
    }

    private function createPdo(string $databasePath): PDO
    {
        $dir = dirname($databasePath);
        if (!is_dir($dir)) {
            // Creează directorul doar dacă aplicația are permisiuni.
            // Nu este o eroare fatală dacă nu poate (de ex. CI în test).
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
            // DSN-urile pentru SQLite nu necesită user/password.
            $pdo = new PDO('sqlite:' . $databasePath, null, null, $options);
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                'Conectarea la baza de date SQLite a eșuat.',
                0,
                $e
            );
        }

        return $pdo;
    }
}
