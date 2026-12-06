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
        $this->initializeMigrationTable();

        $applied = $this->getAppliedVersions();
        $available = $this->discoverMigrations();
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
        if (!is_dir($this->migrationsDir)) {
            throw new RuntimeException("Directorul de migrații nu există: {$this->migrationsDir}");
        }

        if (!is_readable($this->migrationsDir)) {
            throw new RuntimeException("Directorul de migrații nu poate fi citit: {$this->migrationsDir}");
        }

        $files = glob($this->migrationsDir . DIRECTORY_SEPARATOR . '*.sql');
        if ($files === false) {
            throw new RuntimeException("Nu pot citi fișierele SQL din directorul de migrații: {$this->migrationsDir}");
        }

        $migrations = [];
        foreach ($files as $file) {
            $filename = basename($file, '.sql');
            // Formate: 001-initial-schema.sql -> 001
            if (preg_match('/^(\d{3})/', $filename, $matches)) {
                $migrations[$filename] = $file;
            }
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
        try {
            $pdo->beginTransaction();

            $pdo->exec($sql);

            $stmt = $pdo->prepare("INSERT INTO {$this->migrationTable} (version) VALUES (:version)");
            $stmt->execute([':version' => $version]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new RuntimeException("Migrația '$version' a eșuat: " . $e->getMessage(), 0, $e);
        }
    }
}
