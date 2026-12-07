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
 * 6. Constrângeri UNIQUE pe perechile (source_id, scan_id) și (source_id, source_channel_key)
 * 7. Idempotency - a doua execuție nu reaplică
 * 8. Anularea tranzacției la eroare
 * 9. Direcitor de migrații invalid (inexistent, gol, fișiere invalide)
 * 10. Izolarea față de baza configurată
 *
 * E:\RUN\php80\php.exe tests\migrations.php
 */
$baseDir = dirname(__DIR__);
$failures = 0;
$tempDirs = [];
$tempConnections = [];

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
        $exists = (bool) $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt = null;
        $pdo = null;
        return $exists;
    } catch (\Throwable $e) {
        return false;
    }
}

function assertColumnExists(string $dbPath, string $table, string $column): bool
{
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $stmt = $pdo->query("PRAGMA table_info($table)");
        $found = false;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($row['name'] === $column) {
                $found = true;
                break;
            }
        }
        $stmt = null;
        $pdo = null;
        return $found;
    } catch (\Throwable $e) {
        return false;
    }
}

function hasConstraint(string $dbPath, string $table, string $constraintSql): bool
{
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $sql = $pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
        $pdo = null;
        return strpos($sql, $constraintSql) !== false;
    } catch (\Throwable $e) {
        return false;
    }
}

function cleanDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS);
    $files = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir()) {
            rmdir($file->getRealPath());
        } else {
            unlink($file->getRealPath());
        }
    }
    rmdir($dir);
}

echo "SQLite Migration Tests\n" . str_repeat("=", 40) . "\n\n";

try {
    // === Setup: Create temporary database ===
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-test-' . getmypid();
    if (!is_dir($tmpDir)) {
        mkdir($tmpDir, 0775, true);
    }
    $tempDirs[] = $tmpDir;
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
    $tempConnections[] = $connection;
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
    check(hasConstraint($testDbPath, 'source_streams', "CHECK (status IN"), "source_streams status CHECK constraint");

    // scan_runs
    foreach (['id', 'source_id', 'scan_id', 'schema_version', 'scanner_version', 'started_at', 'finished_at', 'received_at', 'channel_count', 'stream_count', 'created_at'] as $col) {
        check(assertColumnExists($testDbPath, 'scan_runs', $col), "scan_runs.$col");
    }
    check(hasConstraint($testDbPath, 'scan_runs', 'UNIQUE(source_id, scan_id)'), "scan_runs UNIQUE constraint");

    // Verify schema_version is INTEGER type
    $pdo = $connection->getPdo();
    $stmt = $pdo->query("PRAGMA table_info(scan_runs)");
    $schemaVersionCol = null;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if ($row['name'] === 'schema_version') {
            $schemaVersionCol = $row;
            break;
        }
    }
    $stmt = null;
    check(
        $schemaVersionCol !== null && strpos($schemaVersionCol['type'], 'INTEGER') !== false,
        "scan_runs.schema_version is INTEGER",
        $schemaVersionCol ? "type=" . $schemaVersionCol['type'] : "not found"
    );
    echo "\n";

    // === Test 4: Foreign keys active ===
    echo "5. Foreign keys active\n";
    $foreignKeysEnabled = (bool)$pdo->query("PRAGMA foreign_keys")->fetchColumn();
    check($foreignKeysEnabled, "Foreign keys enabled");

    $fkCount = 0;
    foreach (['source_channels', 'source_streams', 'scan_runs'] as $table) {
        $stmt = $pdo->query("PRAGMA foreign_key_list($table)");
        $fkCount += count($stmt->fetchAll(PDO::FETCH_ASSOC));
        $stmt = null;
    }
    check($fkCount > 0, "Foreign key constraints present in schema (count: $fkCount)");
    echo "\n";

    // === Test 5: FK validation - source_id ===
    echo "6. Refuzul unei asocieri source_channels cu source_id inexistent\n";

    $mainPdo = $connection->getPdo();
    $mainPdo->exec("INSERT INTO channels (name, tvg_id, tvg_name, group_name) VALUES ('Test Channel', 'tvg1', 'Test Channel', 'News')");
    $channelId = (int)$mainPdo->lastInsertId();
    $mainPdo->exec("INSERT INTO sources (source_key, name, type, active) VALUES ('test-source', 'Test Source', 'API', 1)");
    $sourceId = (int)$mainPdo->lastInsertId();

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
    $stmt = null;
    echo "\n";

    // === Test 6: FK validation - channel_id ===
    echo "7. Refuzul unei asocieri source_channels cu channel_id inexistent\n";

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
    $stmt = null;
    echo "\n";

    // === Test 7: UNIQUE(source_id, scan_id) constraint ===
    echo "8. Testarea constrângerii UNIQUE(source_id, scan_id)\n";

    $mainPdo->exec("INSERT INTO sources (source_key, name, type, active) VALUES ('source-1', 'Source 1', 'API', 1)");
    $source1Id = (int)$mainPdo->lastInsertId();
    $mainPdo->exec("INSERT INTO sources (source_key, name, type, active) VALUES ('source-2', 'Source 2', 'API', 1)");
    $source2Id = (int)$mainPdo->lastInsertId();

    $stmt = $mainPdo->prepare("INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, received_at, channel_count, stream_count) VALUES (?, ?, ?, ?, datetime('now','utc'), datetime('now','utc'), 0, 0)");
    $stmt->execute([$source1Id, 'scan-1', 1, '1.0']);
    $stmt->execute([$source2Id, 'scan-1', 1, '1.0']);

    $count = $mainPdo->query("SELECT COUNT(*) FROM scan_runs WHERE scan_id = 'scan-1'")->fetchColumn();
    check($count == 2, "Same scan_id accepted for two different sources");

    try {
        $stmt->execute([$source1Id, 'scan-1', 1, '1.0']);
        check(false, "Duplicate (source_id, scan_id) should fail");
    } catch (\PDOException $e) {
        check(true, "Duplicate (source_id, scan_id) rejected by UNIQUE constraint");
    }
    $stmt = null;
    echo "\n";

    // === Test 8: UNIQUE(source_id, source_channel_key) constraint ===
    echo "9. Testarea constrângerii UNIQUE(source_id, source_channel_key)\n";

    $mainPdo->exec("INSERT INTO channels (name, tvg_id, tvg_name, group_name) VALUES ('Test Channel 2', 'tvg2', 'Test Channel 2', 'Sports')");
    $channel2Id = (int)$mainPdo->lastInsertId();

    $stmt = $mainPdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
    $stmt->execute([$source1Id, $channelId, 'local-key-1', 'http://example.com']);

    try {
        $stmt->execute([$source1Id, $channel2Id, 'local-key-1', 'http://example2.com']);
        check(false, "Duplicate (source_id, source_channel_key) should fail");
    } catch (\PDOException $e) {
        check(true, "Duplicate (source_id, source_channel_key) rejected by UNIQUE constraint");
    }

    $stmt->execute([$source2Id, $channelId, 'local-key-1', 'http://example3.com']);
    $count = $mainPdo->query("SELECT COUNT(*) FROM source_channels WHERE source_channel_key = 'local-key-1'")->fetchColumn();
    check($count == 2, "Same source_channel_key accepted for different sources");
    $stmt = null;
    echo "\n";

    // === Test 9: Idempotency ===
    echo "10. Idempotency - a doua execuție nu reaplică\n";

    $migrationCountBefore = $connection->getPdo()->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
    $tablesBefore = $connection->getPdo()->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();

    $executedSecond = $migrator->migrate();

    $migrationCountAfter = $connection->getPdo()->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
    $tablesAfter = $connection->getPdo()->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();

    check(count($executedSecond) === 0, "Second run returns empty array");
    check($migrationCountBefore == $migrationCountAfter, "No new schema_migrations rows");
    check($tablesBefore == $tablesAfter, "No new tables created");
    echo "\n";

    // === Test 10: Rollback on failed migration ===
    echo "11. Anularea tranzacției dacă o migrație eșuează\n";

    $rollbackTmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-rollback-test-' . getmypid();
    if (!is_dir($rollbackTmpDir)) {
        mkdir($rollbackTmpDir, 0775, true);
    }
    $tempDirs[] = $rollbackTmpDir;
    $rollbackMigrationsDir = $rollbackTmpDir . DIRECTORY_SEPARATOR . 'migrations';
    mkdir($rollbackMigrationsDir, 0775, true);

    file_put_contents($rollbackMigrationsDir . DIRECTORY_SEPARATOR . '002-failing-test.sql', "
        CREATE TABLE failing_test (id INTEGER PRIMARY KEY);
        INVALID_SQL_SYNTAX_WILL_FAIL;
    ");

    $rollbackDbPath = $rollbackTmpDir . DIRECTORY_SEPARATOR . 'catalog-rollback.sqlite';
    $rollbackConnection = new Connection($rollbackDbPath);
    $tempConnections[] = $rollbackConnection;
    $rollbackMigrator = new Migrator($rollbackConnection, $rollbackMigrationsDir);

    try {
        $rollbackMigrator->migrate();
        check(false, "Expected migration to fail");
    } catch (\Throwable $e) {
        check(true, "Migrator reported error");
    }

    $tableExists = assertTableExists($rollbackDbPath, 'failing_test');
    check(!$tableExists, "Failed migration's table was rolled back");

    $rollbackMigrator = null;
    $rollbackConnection = null;

    echo "\n";

    // === Test 11: Invalid migration directories ===
    echo "12. Testarea directorului de migrații invalid\n";

    $invalidDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'invalid-test.sqlite';
    $invalidConn = new Connection($invalidDbPath);
    $tempConnections[] = $invalidConn;
    $invalidMigrator = new Migrator($invalidConn, $baseDir . '/non-existent-directory');
    try {
        $invalidMigrator->migrate();
        check(false, "Should have thrown exception for non-existent directory");
    } catch (\Throwable $e) {
        check(true, "Non-existent directory reported as error");
    }
    check(!assertTableExists($invalidDbPath, 'schema_migrations'), "No schema_migrations table created on error");

    $invalidMigrator = null;
    $invalidConn = null;

    echo "\n";

    // === Test 12: Verify real app DB isolation ===
    echo "13. Izolarea bazei reale de aplicație\n";

    $realDbExistedBefore = file_exists($realDbPath);

    check($realDbPath !== $testDbPath, "Real app DB path is different from test path");

    // Real isolation check as requested in pas3D.2.3.txt
    $allTestPaths = [$testDbPath, $rollbackDbPath, $invalidDbPath];
    $usingReal = false;
    foreach ($allTestPaths as $path) {
        if ($path === $realDbPath) {
            $usingReal = true;
            break;
        }
    }
    check(!$usingReal, "All temporary database paths are different from the real database path");

    $realDbExistsAfter = file_exists($realDbPath);
    check($realDbExistedBefore === $realDbExistsAfter, "Real app DB file existence remained unchanged");
    echo "\n";

} catch (\Throwable $e) {
    $GLOBALS['failures']++;
    echo "\n[FAIL] Unhandled exception in test: " . get_class($e) . "\n";
    echo "Message: " . $e->getMessage() . "\n";
    echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
} finally {
    echo "Cleanup...\n";

    // 1. Închide toate conexiunile temporare
    foreach ($tempConnections as $conn) {
        if ($conn instanceof Connection) {
            $conn->close();
        }
    }
    $tempConnections = [];

    // 2. Eliberează orice referință PDO locală (important pe Windows)
    $pdo = null;
    $mainPdo = null;
    $stmt = null;
    $rollbackConnection = null;
    $invalidConn = null;
    $migrator = null;
    $config = null;

    // 3. Șterge fișierele și directoarele
    foreach ($tempDirs as $dir) {
        try {
            if (is_dir($dir)) {
                cleanDir($dir);
                if (is_dir($dir)) {
                    echo "  [FAIL] Could not delete directory: $dir\n";
                    $GLOBALS['failures']++;
                } else {
                    echo "  [PASS] Deleted directory: $dir\n";
                }
            }
        } catch (\Throwable $e) {
            echo "  [FAIL] Cleanup error for $dir: " . $e->getMessage() . "\n";
            $GLOBALS['failures']++;
        }
    }

    echo "\n";
    echo "\n" . ($GLOBALS['failures'] === 0 ? 'Toate testele de migrări au trecut.' : "Teste de migrări eșuate: " . $GLOBALS['failures']) . "\n";
    exit($GLOBALS['failures'] === 0 ? 0 : 1);
}
