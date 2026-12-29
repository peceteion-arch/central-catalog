<?php

declare(strict_types=1);

namespace CentralCatalog\Database;

use PDO;
use RuntimeException;

/**
 * Migrații SQLite.
 *
 * Descoperă și execută fișierele SQL din database/migrations/ în ordine
 * alfabetică, folosind tabela schema_migrations pentru a ține evidența
 * migrărilor deja aplicate.
 */
class Migrator
{
    private Connection $connection;
    private string $migrationsDir;
    private string $migrationTable = 'schema_migrations';

    public function __construct(
        Connection $connection,
        string $migrationsDir = 'database/migrations'
    ) {
        $this->connection = $connection;
        $this->migrationsDir = rtrim($migrationsDir, DIRECTORY_SEPARATOR);
    }

    /**
     * Aplică toate migrările neaplicate.
     */
    public function migrate(): array
    {
        // Descoperă și validează lista migrațiilor înainte de a crea tabela schema_migrations
        $available = $this->discoverMigrations();
        
        // Dacă nu există nicio migrare, nu modificăm baza de date
        if (empty($available)) {
            return [];
        }
        
        $this->initializeMigrationTable();

        $applied = $this->getAppliedVersions();
        $executed = [];

        foreach ($available as $version => $path) {
            if (in_array($version, $applied, true)) {
                continue;
            }

            $this->runMigration($version, $path);
            $executed[] = $version;
        }

        return $executed;
    }

    private function initializeMigrationTable(): void
    {
        $this->connection->getPdo()->exec("
            CREATE TABLE IF NOT EXISTS {$this->migrationTable} (
                version TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL DEFAULT (datetime('now', 'utc'))
            )
        ");
    }

    private function getAppliedVersions(): array
    {
        $stmt = $this->connection->getPdo()->query("SELECT version FROM {$this->migrationTable} ORDER BY version ASC");
        return $stmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: [];
    }

    /**
     * @return array<string, string> version => fullPath
     */
    private function discoverMigrations(): array
    {
        // Verificare 1: Directorul trebuie să existe
        if (!is_dir($this->migrationsDir)) {
            throw new RuntimeException("Directorul de migrații nu există: {$this->migrationsDir}");
        }

        // Verificare 2: Directorul trebuie să fie citibil
        if (!is_readable($this->migrationsDir)) {
            throw new RuntimeException("Directorul de migrații nu poate fi citit: {$this->migrationsDir}");
        }

        // Verificare 3: Trebuie să existe fișiere .sql
        $files = glob($this->migrationsDir . DIRECTORY_SEPARATOR . '*.sql');
        if ($files === false) {
            throw new RuntimeException("Nu pot citi fișierele SQL din directorul de migrații: {$this->migrationsDir}");
        }
        
        if (empty($files)) {
            throw new RuntimeException("Nicio migrație SQL găsită în directorul de migrații: {$this->migrationsDir}");
        }

        // Verificare 4: Toate fișierele .sql trebuie să respectă convenția de numerotare
        $migrations = [];
        $invalidFiles = [];
        
        foreach ($files as $file) {
            $filename = basename($file, '.sql');
            // Format valid: 3 cifre, dash, apoi descriere (litere mici, cifre, dash, underscore)
            // Exemple valide: 001-initial-schema, 002-add-column, 003_rename
            // Exemple invalide: 01-add, migration1, 0001-fix
            if (preg_match('/^\d{3}-[a-z0-9_-]+$/', $filename)) {
                $migrations[$filename] = $file;
            } else {
                $invalidFiles[] = $filename . '.sql';
            }
        }
        
        // Dacă există fișiere cu nume invalide, raportează eroare explicită
        if (!empty($invalidFiles)) {
            throw new RuntimeException(
                "Fișiere cu nume invalide în directorul de migrații: " . implode(', ', $invalidFiles)
            );
        }

        ksort($migrations);
        return $migrations;
    }

    private function runMigration(string $version, string $path): void
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException("Nu s-a putut citi migrația '$path'");
        }

        $pdo = $this->connection->getPdo();

        // Reconstruirea unui tabel referit de chei străine cere foreign_keys = OFF, iar
        // PRAGMA-ul nu are efect în interiorul unei tranzacții.
        $disableForeignKeys = preg_match('/^-- migrator: foreign_keys=off\s*$/m', $sql) === 1;
        $previousForeignKeys = 0;
        if ($disableForeignKeys) {
            $previousForeignKeys = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn();
            $pdo->exec('PRAGMA foreign_keys = OFF');
        }

        try {
            $pdo->beginTransaction();

            $violationsBefore = $disableForeignKeys ? $this->foreignKeyViolations($pdo) : [];

            $pdo->exec($sql);

            // Migrarea nu are voie să rupă nicio relație (cele deja rupte nu o blochează).
            if ($disableForeignKeys
                && array_diff($this->foreignKeyViolations($pdo), $violationsBefore) !== []) {
                throw new RuntimeException('Migrarea ar lăsa chei străine invalide.');
            }

            $stmt = $pdo->prepare("INSERT INTO {$this->migrationTable} (version) VALUES (:version)");
            $stmt->execute([':version' => $version]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new RuntimeException("Migrația '$version' a eșuat: " . $e->getMessage(), 0, $e);
        } finally {
            if ($disableForeignKeys) {
                $pdo->exec('PRAGMA foreign_keys = ' . $previousForeignKeys);
            }
        }
    }

    /** @return string[] rândurile din PRAGMA foreign_key_check, serializate */
    private function foreignKeyViolations(PDO $pdo): array
    {
        return array_map(
            'serialize',
            $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM)
        );
    }
}
