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
 * E:\RUN\php80\php.exe tests\migrations.php
 */
$baseDir = dirname(__DIR__);
$failures = 0;
$tempDirs = [];
$tempDbPaths = [];
$tempConnections = []; // Connection objects
$tempConnectionEntries = []; // [Connection, string path]
$colInfoStmts = [];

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

function normalizePath(string $path): string
{
    // Normalize separators to DIRECTORY_SEPARATOR and lowercase on Windows
    $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    if (DIRECTORY_SEPARATOR === '\\') {
        $path = strtolower($path);
    }
    return $path;
}

function assertTableExists(string $dbPath, string $tableName, ?Connection $connection = null): bool
{
    try {
        if ($connection) {
            $stmt = $connection->getPdo()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$tableName]);
            $exists = (bool) $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt = null;
            return $exists;
        }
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

function assertFkConstraintsExist(string $dbPath, array $tables): int
{
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $count = 0;
        foreach ($tables as $table) {
            $stmt = $pdo->query("PRAGMA foreign_key_list($table)");
            $count += count($stmt->fetchAll(PDO::FETCH_ASSOC));
            $stmt = null;
        }
        $pdo = null;
        return $count;
    } catch (\Throwable $e) {
        return 0;
    }
}

function assertNoTablesCreated(string $dbPath, array $tables): bool
{
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $totalTables = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
        foreach ($tables as $table) {
            $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$table]);
            if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                $pdo = null;
                return false;
            }
            $stmt = null;
        }
        $pdo = null;
        return $totalTables === 0;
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

// 1. A. Imediat după Config::load(): salvează starea inițială a bazei reale
$config = Config::load();
$realDbPath = $config->get('db_path');
$realDbPathNormalized = normalizePath($realDbPath);
$realDbExistedBefore = file_exists($realDbPath);
$realDbSizeBefore = $realDbExistedBefore ? filesize($realDbPath) : null;
$realDbMTimeBefore = $realDbExistedBefore ? filemtime($realDbPath) : null;

try {
    // === Setup: Create temporary database ===
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-test-' . getmypid();
    if (!is_dir($tmpDir)) {
        mkdir($tmpDir, 0775, true);
    }
    $tempDirs[] = $tmpDir;
    $testDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'catalog.sqlite';
    $tempDbPaths[] = $testDbPath;

    echo "1. Crearea bazei temporare SQLite\n";
    echo "  [PASS] Directory created: $tmpDir\n";
    echo "\n";

    // === Test 1: Apply migrations using Migrator class ===
    echo "2. Aplicarea migrației folosind clasa Migrator\n";

    $connection = new Connection($testDbPath);
    $tempConnections[] = $connection;
    $tempConnectionEntries[] = [$connection, $testDbPath];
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
        check(assertTableExists($testDbPath, $table, $connection), "Tabelul $table există");
    }
    echo "\n";

    // === Test 3: Verify columns and constraints ===
    echo "4. Verificarea coloanelor și constrângerilor\n";

    $colChecks = [
        'sources' => ['id', 'source_key', 'name', 'type', 'active', 'created_at', 'updated_at'],
        'channels' => ['id', 'name', 'tvg_id', 'tvg_name', 'group_name', 'created_at', 'updated_at'],
        'source_channels' => ['id', 'source_id', 'channel_id', 'source_channel_key', 'embed_url', 'last_seen_at', 'missing_since', 'created_at', 'updated_at'],
        'source_streams' => ['id', 'source_channel_id', 'url', 'referer', 'status', 'detail', 'found_at', 'last_check', 'last_ok', 'created_at', 'updated_at'],
        'scan_runs' => ['id', 'source_id', 'scan_id', 'schema_version', 'scanner_version', 'started_at', 'finished_at', 'received_at', 'channel_count', 'stream_count', 'created_at'],
        'schema_migrations' => ['version', 'applied_at'],
    ];
    foreach ($colChecks as $table => $cols) {
        foreach ($cols as $col) {
            check(assertColumnExists($testDbPath, $table, $col), "$table.$col există");
        }
    }
    echo "\n";

    // Verify schema_version is INTEGER type
    $pdo = $connection->getPdo();
    $stmt = $pdo->query("PRAGMA table_info(scan_runs)");
    $GLOBALS['colInfoStmts'][] = $stmt;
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
        "scan_runs.schema_version este INTEGER",
        $schemaVersionCol ? "type=" . $schemaVersionCol['type'] : "not found"
    );

    // Foreign keys presence
    $fkCount = assertFkConstraintsExist($testDbPath, ['source_channels', 'source_streams', 'scan_runs']);
    check($fkCount > 0, "Foreign key constraints exist in schema (count: $fkCount)");
    echo "\n";

    // === Test 4: Foreign keys active ===
    echo "5. Foreign keys active\n";
    $foreignKeysEnabled = (bool)$pdo->query("PRAGMA foreign_keys")->fetchColumn();
    check($foreignKeysEnabled, "Foreign keys enabled");
    echo "\n";

    // === Test 5: FK validation - source_id ===
    echo "6. Refuzul unei asocieri source_channels cu source_id inexistent\n";

    $mainPdo = $pdo;
    $mainPdo->exec("INSERT INTO channels (name) VALUES ('Test Channel')");
    $channelId = (int)$mainPdo->lastInsertId();
    $mainPdo->exec("INSERT INTO sources (source_key, name, type) VALUES ('test-source', 'Test Source', 'API')");
    $sourceId = (int)$mainPdo->lastInsertId();

    try {
        $stmt = $mainPdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key) VALUES (?, ?, ?)");
        $stmt->execute([9999, $channelId, 'test-key-1']);
        check(false, "INSERT with non-existent source_id should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false,
            "Fails due to FK constraint on source_id",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    $stmt = null;
    echo "\n";

    // === Test 6: FK validation - channel_id ===
    echo "7. Refuzul unei asocieri source_channels cu channel_id inexistent\n";

    try {
        $stmt = $mainPdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key) VALUES (?, ?, ?)");
        $stmt->execute([$sourceId, 9999, 'test-key-2']);
        check(false, "INSERT with non-existent channel_id should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false,
            "Fails due to FK constraint on channel_id",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    $stmt = null;
    echo "\n";

    // === Test 7: UNIQUE(source_id, scan_id) ===
    echo "8. Testarea constrângerii UNIQUE(source_id, scan_id)\n";

    $mainPdo->exec("INSERT INTO sources (source_key, name, type) VALUES ('source-1', 'Source 1', 'API')");
    $source1Id = (int)$mainPdo->lastInsertId();
    $mainPdo->exec("INSERT INTO sources (source_key, name, type) VALUES ('source-2', 'Source 2', 'API')");
    $source2Id = (int)$mainPdo->lastInsertId();

    $stmt = $mainPdo->prepare("INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, received_at) VALUES (?, ?, ?, ?, '2026-01-01', '2026-01-01')");
    $stmt->execute([$source1Id, 'scan-1', 1, '1.0']);
    $stmt->execute([$source2Id, 'scan-1', 1, '1.0']);

    $count = $mainPdo->query("SELECT COUNT(*) FROM scan_runs WHERE scan_id = 'scan-1'")->fetchColumn();
    check($count == 2, "Same scan_id accepted for two different sources", "count=$count");

    try {
        $stmt->execute([$source1Id, 'scan-1', 1, '1.0']);
        check(false, "Duplicate (source_id, scan_id) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint failed') !== false,
            "Duplicate (source_id, scan_id) rejected by UNIQUE constraint",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    $stmt = null;
    echo "\n";

    // === Test 8: UNIQUE(source_id, source_channel_key) ===
    echo "9. Testarea constrângerii UNIQUE(source_id, source_channel_key)\n";

    $stmt = $mainPdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key) VALUES (?, ?, ?)");
    $stmt->execute([$source1Id, $channelId, 'local-key-1']);

    try {
        $stmt->execute([$source1Id, $channelId, 'local-key-1']);
        check(false, "Duplicate (source_id, source_channel_key) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint failed') !== false,
            "Duplicate (source_id, source_channel_key) rejected by UNIQUE constraint",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }

    $stmt->execute([$source2Id, $channelId, 'local-key-1']);
    $count = $mainPdo->query("SELECT COUNT(*) FROM source_channels WHERE source_channel_key = 'local-key-1'")->fetchColumn();
    check($count == 2, "Same source_channel_key accepted for different sources", "count=$count");
    $stmt = null;
    echo "\n";

    // === Test 9: Idempotency ===
    echo "10. Idempotency - a doua execuție a Migrator nu reaplică\n";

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
    echo "11. Anularea tranzacției dacă o migrare eșuează\n";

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
    $tempDbPaths[] = $rollbackDbPath;
    $rollbackConnection = new Connection($rollbackDbPath);
    $tempConnections[] = $rollbackConnection;
    $tempConnectionEntries[] = [$rollbackConnection, $rollbackDbPath];
    $rollbackMigrator = new Migrator($rollbackConnection, $rollbackMigrationsDir);

    $rollbackErrorCaught = false;
    $rollbackErrorContext = '';
    try {
        $rollbackMigrator->migrate();
    } catch (\Throwable $e) {
        $rollbackErrorCaught = true;
        $rollbackErrorContext = $e->getMessage();
    }
    check(
        $rollbackErrorCaught && stripos($rollbackErrorContext, "a eșuat") !== false && stripos($rollbackErrorContext, "002-failing-test") !== false,
        "Exception is produced by the failing migration",
        "error: " . substr($rollbackErrorContext, 0, 100)
    );

    check(!assertTableExists($rollbackDbPath, 'failing_test'), "Failed migration's table was rolled back");
    check(!assertTableExists($rollbackDbPath, 'sources'), "No business table created after rollback");
    // Verify the specific failed version was not recorded in schema_migrations
    $rollbackPdo = new PDO('sqlite:' . $rollbackDbPath);
    $stmt = $rollbackPdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '002-failing-test'");
    $failedVersionCount = (int)$stmt->fetchColumn();
    $stmt = null;
    $rollbackPdo = null;
    check(
        $failedVersionCount === 0,
        "Failed migration was not recorded in schema_migrations"
    );

    $rollbackMigrator = null;
    $rollbackConnection = null;
    echo "\n";

    // === Test 11: Invalid migration directories ===
    echo "12. Testarea directorului de migrații invalid\n";

    $businessTables = [
        'schema_migrations',
        'sources',
        'channels',
        'source_channels',
        'source_streams',
        'scan_runs',
    ];

    // A. Director inexistent
    $invalidDirDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'invalid-dir.sqlite';
    $tempDbPaths[] = $invalidDirDbPath;
    $invalidDirConn = new Connection($invalidDirDbPath);
    $tempConnections[] = $invalidDirConn;
    $tempConnectionEntries[] = [$invalidDirConn, $invalidDirDbPath];
    try {
        $invalidDirMigrator = new Migrator($invalidDirConn, $baseDir . '/non-existent-dir');
        $invalidDirMigrator->migrate();
        check(false, "Should have failed for non-existent directory");
    } catch (\RuntimeException $e) {
        check(
            stripos($e->getMessage(), 'nu există') !== false,
            "Non-existent directory reported as error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    check(
        assertNoTablesCreated($invalidDirDbPath, $businessTables),
        "No tables created for non-existent directory (total tables = 0)"
    );

    $invalidDirMigrator = null;
    $invalidDirConn = null;

    // B. Director gol
    $emptyDir = $tmpDir . DIRECTORY_SEPARATOR . 'empty';
    mkdir($emptyDir, 0775, true);
    $tempDirs[] = $emptyDir;
    $emptyDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'empty.sqlite';
    $tempDbPaths[] = $emptyDbPath;
    $emptyConn = new Connection($emptyDbPath);
    $tempConnections[] = $emptyConn;
    $tempConnectionEntries[] = [$emptyConn, $emptyDbPath];
    try {
        $emptyMigrator = new Migrator($emptyConn, $emptyDir);
        $emptyMigrator->migrate();
        check(false, "Should have failed for empty directory");
    } catch (\RuntimeException $e) {
        check(
            stripos($e->getMessage(), 'Nicio migratie') !== false || stripos($e->getMessage(), 'Nicio migrație') !== false,
            "Empty directory reported as error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    check(
        assertNoTablesCreated($emptyDbPath, $businessTables),
        "No tables created for empty directory (total tables = 0)"
    );

    $emptyMigrator = null;
    $emptyConn = null;

    // C. Director cu nume invalide
    $invalidDir = $tmpDir . DIRECTORY_SEPARATOR . 'invalid-files';
    mkdir($invalidDir, 0775, true);
    $tempDirs[] = $invalidDir;
    file_put_contents($invalidDir . DIRECTORY_SEPARATOR . 'bad-name.sql', "SELECT 1;");
    $invalidNameDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'invalid-name.sqlite';
    $tempDbPaths[] = $invalidNameDbPath;
    $invalidNameConn = new Connection($invalidNameDbPath);
    $tempConnections[] = $invalidNameConn;
    $tempConnectionEntries[] = [$invalidNameConn, $invalidNameDbPath];
    try {
        $invalidNameMigrator = new Migrator($invalidNameConn, $invalidDir);
        $invalidNameMigrator->migrate();
        check(false, "Should have failed for invalid naming");
    } catch (\RuntimeException $e) {
        check(
            stripos($e->getMessage(), 'invalide') !== false,
            "Invalid file naming reported as error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    check(
        assertNoTablesCreated($invalidNameDbPath, $businessTables),
        "No tables created for invalid naming (total tables = 0)"
    );

    $invalidNameMigrator = null;
    $invalidNameConn = null;
    echo "\n";

    // === Test 12: Verify real app DB isolation ===
    echo "13. Izolarea bazei reale de aplicație\n";

    // B. & D: Nicio cale temporară nu coincide cu db_path
    $allTempPaths = array_merge($tempDbPaths, [$tmpDir]);
    $usingReal = false;
    foreach ($allTempPaths as $path) {
        if (normalizePath($path) === $realDbPathNormalized) {
            $usingReal = true;
            break;
        }
    }
    check(!$usingReal, "All temporary database paths are different from real db_path");

    // C. Nicio Connection nu folosește calea reală
    $connUsingReal = false;
    foreach ($tempConnectionEntries as $entry) {
        if (normalizePath($entry[1]) === $realDbPathNormalized) {
            $connUsingReal = true;
            break;
        }
    }
    check(!$connUsingReal, "No Connection object uses the real app DB path");

    // E. Fișierul real nu a fost modificat
    $realDbExistsAfter = file_exists($realDbPath);
    check($realDbExistedBefore === $realDbExistsAfter, "Real app DB file existence remained unchanged");
    if ($realDbExistedBefore) {
        $realDbSizeAfter = filesize($realDbPath);
        $realDbMTimeAfter = filemtime($realDbPath);
        check($realDbSizeBefore === $realDbSizeAfter, "Real app DB size unchanged");
        check($realDbMTimeBefore === $realDbMTimeAfter, "Real app DB mtime unchanged");
    }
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
        $conn->close();
    }
    $tempConnections = [];

    // 2. Eliberează referințele PDO și PDOStatement
    $pdo = null;
    $mainPdo = null;
    $stmt = null;
    $connection = null;
    $migrator = null;
    foreach ($GLOBALS['colInfoStmts'] as $s) {
        $s = null;
    }
    $GLOBALS['colInfoStmts'] = [];

    // 3. Șterge directoarele temporare
    foreach ($tempDirs as $dir) {
        cleanDir($dir);
        if (is_dir($dir)) {
            echo "  [FAIL] Could not delete directory: $dir\n";
            $failures++;
        } else {
            echo "  [PASS] Deleted directory: $dir\n";
        }
    }

    echo "\n" . ($failures === 0 ? 'Toate testele de migrări au trecut.' : "Teste de migrări eșuate: " . $failures) . "\n";
    exit($failures === 0 ? 0 : 1);
}
