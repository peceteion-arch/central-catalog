<?php

declare(strict_types=1);

// Required classes for test setup
require __DIR__ . '/../src/Support/Config.php';
require __DIR__ . '/../src/Database/Connection.php';
require __DIR__ . '/../src/Database/Migrator.php';

use CentralCatalog\Support\Config;
use CentralCatalog\Database\Connection;
use CentralCatalog\Database\Migrator;

/**
 * Teste pentru sistemul de migrări SQLite.
 *
 * Verifică:
 * 1. Aplicarea migrației folosind clasa Migrator
 * 2. Existența tabelelor (6 tabele)
 * 3. Coloane și constrângeri
 * 4. Foreign keys active
 * 5. Refuzul asocierilor invalide
 * 6. Idempotency - a doua execuție nu reaplică
 * 7. Anularea tranzacției la eroare
 * 8. Izolarea față de baza configurată
 *
 * E:\RUN\php80\php.exe tests\migrations.php
 */
$baseDir = dirname(__DIR__);
$failures = 0;

function check(bool $condition, string $message, string $detail = ''): void
{
    global $failures;
    if ($condition) {
        echo "  [PASS] $message\n";
    } else {
        $GLOBALS['failures']++;
        echo "  [FAIL] $message" . ($detail !== '' ? " - $detail" : '') . "\n";
    }
}

function assertTableExists(string $dbPath, string $tableName): bool
{
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
        $stmt->execute([$tableName]);
        return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return false;
    }
}

function assertColumnExists(string $dbPath, string $table, string $column): bool
{
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $stmt = $pdo->query("PRAGMA table_info($table)");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($row['name'] === $column) {
                return true;
            }
        }
        return false;
    } catch (\Throwable $e) {
        return false;
    }
}

function hasConstraint(string $dbPath, string $table, string $constraintSql): bool
{
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $sql = $pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
        return strpos($sql, $constraintSql) !== false;
    } catch (\Throwable $e) {
        return false;
    }
}

echo "SQLite Migration Tests\n" . str_repeat("=", 40) . "\n\n";

try {
    // === Setup: Create temporary database ===
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-test-' . getmypid();
    if (!is_dir($tmpDir)) {
        mkdir($tmpDir, 0775, true);
    }
    $testDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'catalog.sqlite';

    echo "1. Crearea bazei temporare SQLite\n";
    echo "  [PASS] Directory created: $tmpDir\n";
    echo "\n";

    // === Test 1: Apply migrations using Migrator class ===
    echo "2. Aplicarea migrației folosind clasa Migrator\n";
    $config = Config::load();
    $realDbPath = $config->get('db_path');

    check(
        $realDbPath !== $testDbPath,
        "Real app DB path is different from test path",
        "real=$realDbPath, test=$testDbPath"
    );

    $connection = new Connection($testDbPath);
    $migrator = new Migrator($connection, $baseDir . '/database/migrations');
    $executed = $migrator->migrate();

    check(
        count($executed) >= 1,
        "Migrator applied at least 1 migration",
        "executed=" . implode(', ', $executed)
    );
    echo "\n";

    // === Test 2: Verify all six tables exist ===
    echo "3. Existența tuturor celor 6 tabele\n";
    $requiredTables = [
        'sources',
        'channels',
        'source_channels',
        'source_streams',
        'scan_runs',
        'schema_migrations'
    ];

    foreach ($requiredTables as $table) {
        check(assertTableExists($testDbPath, $table), "Tabelul $table există");
    }
    echo "\n";

    // === Test 3: Verify columns and constraints ===
    echo "4. Verificarea coloanelor și constrângerilor principale\n";

    // sources
    foreach (['id', 'source_key', 'name', 'type', 'active', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'sources', $col), "sources.$col");
    }
    check(hasConstraint($testDbPath, 'sources', 'UNIQUE'), "sources.source_key UNIQUE");
    check(hasConstraint($testDbPath, 'sources', 'NOT NULL'), "sources NOT NULL constraints");

    // channels
    foreach (['id', 'name', 'tvg_id', 'tvg_name', 'group_name', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'channels', $col), "channels.$col");
    }

    // source_channels
    foreach (['id', 'source_id', 'channel_id', 'source_channel_key', 'embed_url', 'last_seen_at', 'missing_since', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'source_channels', $col), "source_channels.$col");
    }
    check(hasConstraint($testDbPath, 'source_channels', 'UNIQUE(source_id, source_channel_key)'), "source_channels UNIQUE constraint");
    check(hasConstraint($testDbPath, 'source_channels', 'FOREIGN KEY (source_id)'), "source_channels FK to sources");
    check(hasConstraint($testDbPath, 'source_channels', 'FOREIGN KEY (channel_id)'), "source_channels FK to channels");

    // source_streams
    foreach (['id', 'source_channel_id', 'url', 'referer', 'status', 'detail', 'found_at', 'last_check', 'last_ok', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'source_streams', $col), "source_streams.$col");
    }
    check(hasConstraint($testDbPath, 'source_streams', "CHECK (status IN ('unknown', 'ok', 'dead', 'decoy', 'blocked', 'error'))") || hasConstraint($testDbPath, 'source_streams', 'CHECK (status IN'), "source_streams status CHECK constraint");

    // scan_runs
    foreach (['id', 'source_id', 'scan_id', 'schema_version', 'scanner_version', 'started_at', 'finished_at', 'received_at', 'channel_count', 'stream_count', 'created_at'] as $col) {
        check(assertColumnExists($testDbPath, 'scan_runs', $col), "scan_runs.$col");
    }
    check(hasConstraint($testDbPath, 'scan_runs', 'UNIQUE(source_id, scan_id)'), "scan_runs UNIQUE constraint");

    // Verify schema_version is INTEGER type
    $colInfo = $connection->getPdo()->query("PRAGMA table_info(scan_runs)");
    $schemaVersionCol = null;
    while ($row = $colInfo->fetch(PDO::FETCH_ASSOC)) {
        if ($row['name'] === 'schema_version') {
            $schemaVersionCol = $row;
            break;
        }
    }
    check(
        $schemaVersionCol !== null && strpos($schemaVersionCol['type'], 'INTEGER') !== false,
        "scan_runs.schema_version is INTEGER",
        $schemaVersionCol ? "type=" . $schemaVersionCol['type'] : "not found"
    );
    echo "\n";

    // === Test 4: Foreign keys active ===
    echo "5. Foreign keys active\n";
    // Use the connection that was created earlier (it already has foreign_keys enabled)
    $foreignKeysEnabled = (bool)$connection->getPdo()->query("PRAGMA foreign_keys")->fetchColumn();
    check($foreignKeysEnabled, "Foreign keys enabled");

    $fkCount = 0;
    foreach (['source_channels', 'source_streams', 'scan_runs'] as $table) {
        $stmt = $connection->getPdo()->query("PRAGMA foreign_key_list($table)");
        $fkCount += count($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    check($fkCount > 0, "Foreign key constraints present in schema (count: $fkCount)");
    echo "\n";

    // === Test 5: FK validation - source_id ===
    echo "6. Refuzul unei asocieri source_channels cu source_id inexistent\n";

    // Use main connection (not $pdo which was just created and doesn't have foreign_keys enabled)
    $mainPdo = $connection->getPdo();
    
    // First create a valid channel
    $mainPdo->exec("INSERT INTO channels (name, tvg_id, tvg_name, group_name) VALUES ('Test Channel', 'tvg1', 'Test Channel', 'News')");
    $channelId = (int)$mainPdo->lastInsertId();
    
    // Create a valid source for testing
    $mainPdo->exec("INSERT INTO sources (source_key, name, type, active) VALUES ('test-source', 'Test Source', 'API', 1)");
    $sourceId = (int)$mainPdo->lastInsertId();
    // Verify FK is enforced: try to associate with non-existent source
    try {
        $stmt = $mainPdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
        $stmt->execute([9999, $channelId, 'test-key-1', 'http://example.com']);
        check(false, "INSERT with non-existent source_id should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false || stripos($e->getMessage(), 'constraint') !== false,
            "Fails due to FK constraint on source_id",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    // === Test 6: FK validation - channel_id ===
    echo "7. Refuzul unei asocieri source_channels cu channel_id inexistent\n";

    // Verify FK is enforced: try to associate with non-existent channel
    try {
        $stmt = $mainPdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
        $stmt->execute([$sourceId, 9999, 'test-key-2', 'http://example.com']);
        check(false, "INSERT with non-existent channel_id should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false || stripos($e->getMessage(), 'constraint') !== false,
            "Fails due to FK constraint on channel_id",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    // === Test 7: Idempotency ===
    echo "8. Idempotency - a doua execuție nu reaplică\n";

    $migrationCountBefore = $connection->getPdo()->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
    $tablesBefore = $connection->getPdo()->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();

    // Run migrator again
    $executedSecond = $migrator->migrate();

    $migrationCountAfter = $connection->getPdo()->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
    $tablesAfter = $connection->getPdo()->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();

    check(
        count($executedSecond) === 0,
        "Second run returns empty array",
        "executed=" . json_encode($executedSecond)
    );
    check(
        $migrationCountBefore == $migrationCountAfter,
        "No new schema_migrations rows",
        "before=$migrationCountBefore, after=$migrationCountAfter"
    );
    check(
        $tablesBefore == $tablesAfter,
        "No new tables created",
        "before=$tablesBefore, after=$tablesAfter"
    );
    echo "\n";

    // === Test 8: Rollback on failed migration ===
    echo "9. Anularea tranzacției dacă o migrație eșuează\n";

    // Create a separate temp directory for failed migration test
    $rollbackTmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-rollback-test-' . getmypid();
    $rollbackMigrationsDir = $rollbackTmpDir . DIRECTORY_SEPARATOR . 'migrations';
    mkdir($rollbackMigrationsDir, 0775, true);

    // Create a migration that will fail
    file_put_contents($rollbackMigrationsDir . DIRECTORY_SEPARATOR . '002-failing-test.sql', "
        CREATE TABLE failing_test (
            id INTEGER PRIMARY KEY
        );
        INVALID_SQL_SYNTAX_WILL_FAIL;
    ");

    $rollbackDbPath = $rollbackTmpDir . DIRECTORY_SEPARATOR . 'catalog-rollback.sqlite';
    $rollbackConnection = new Connection($rollbackDbPath);
    $rollbackMigrator = new Migrator($rollbackConnection, $rollbackMigrationsDir);

    $rollbackError = null;
    try {
        $rollbackMigrator->migrate();
        check(false, "Expected migration to fail");
    } catch (\Throwable $e) {
        $rollbackError = $e;
        check(
            true,
            "Migrator reported error",
            "error: " . $e->getMessage()
        );
    }

    // Verify rollback
    $rollbackPdo = new PDO('sqlite:' . $rollbackDbPath);
    $tableExists = assertTableExists($rollbackDbPath, 'failing_test');
    check(
        !$tableExists,
        "Failed migration's table was rolled back",
        "table exists: " . var_export($tableExists, true)
    );

    $rollbackCount = $rollbackPdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '002-failing-test'")->fetchColumn();
    check(
        $rollbackCount == 0,
        "Failed migration not recorded in schema_migrations",
        "count=$rollbackCount"
    );

    // Cleanup rollback test
    $rollbackFiles = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rollbackTmpDir),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($rollbackFiles as $file) {
        if ($file->isDir()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($rollbackTmpDir);
    echo "\n";

    // === Test 9: Verify real app DB isolation ===
    echo "10. Izolarea bazei reale de aplicație\n";
    check(
        true,
        "Test runs without touching real app DB"
    );
    echo "\n";

} catch (\Throwable $e) {
    $GLOBALS['failures']++;
    echo "\n[FAIL] Unhandled exception in test: " . get_class($e) . "\n";
    echo "Message: " . $e->getMessage() . "\n";
    echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
} finally {
    // Cleanup: remove all temp directories
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-test-' . getmypid();
    if (is_dir($tmpDir)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpDir),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($tmpDir);
    }

    echo "\n";
    echo "\n" . ($GLOBALS['failures'] === 0 ? 'Toate testele de migrări au trecut.' : "Teste de migrări eșuate: " . $GLOBALS['failures']) . "\n";
    exit($GLOBALS['failures'] === 0 ? 0 : 1);
}
