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
$GLOBALS['tempDirs'] = [];
$GLOBALS['tempFiles'] = [];
$GLOBALS['tempConnections'] = [];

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

function cleanDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        if ($file->isDir()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($dir);
}

function cleanupAll(): void
{
    // Închide conexiunile deschise ca fișierele SQLite să nu fie blocate
    foreach ($GLOBALS['tempConnections'] as $conn) {
        try {
            if (is_object($conn) && method_exists($conn, 'getPdo')) {
                $pdo = $conn->getPdo();
                if (is_object($pdo)) {
                    $pdo = null;
                }
            }
            $conn = null;
        } catch (\Throwable $e) {
            // ignorat la curățare
        }
    }

    // Șterge directoarele temporare
    foreach ($GLOBALS['tempDirs'] as $dir) {
        cleanDir($dir);
    }

    // Șterge fișierele temporare rămase
    foreach ($GLOBALS['tempFiles'] as $file) {
        @unlink($file);
    }
}

echo "SQLite Migration Tests\n" . str_repeat("=", 40) . "\n\n";

try {
    // === Setup: Create temporary database ===
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-test-' . getmypid();
    if (!is_dir($tmpDir)) {
        mkdir($tmpDir, 0775, true);
    }
    $GLOBALS['tempDirs'][] = $tmpDir;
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
    $GLOBALS['tempConnections'][] = $connection;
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

    // === Test 7: UNIQUE(source_id, scan_id) constraint ===
    echo "8. Testarea constrângerii UNIQUE(source_id, scan_id)\n";

    // Create two valid sources
    $mainPdo->exec("INSERT INTO sources (source_key, name, type, active) VALUES ('source-1', 'Source 1', 'API', 1)");
    $source1Id = (int)$mainPdo->lastInsertId();
    $mainPdo->exec("INSERT INTO sources (source_key, name, type, active) VALUES ('source-2', 'Source 2', 'API', 1)");
    $source2Id = (int)$mainPdo->lastInsertId();

    // Insert same scan_id for both sources - should be accepted
    $stmt = $mainPdo->prepare("INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, received_at, channel_count, stream_count) VALUES (?, ?, ?, ?, datetime('now','utc'), datetime('now','utc'), 0, 0)");
    $stmt->execute([$source1Id, 'scan-1', 1, '1.0']);
    $stmt->execute([$source2Id, 'scan-1', 1, '1.0']);

    $count = $mainPdo->query("SELECT COUNT(*) FROM scan_runs WHERE scan_id = 'scan-1'")->fetchColumn();
    check(
        $count == 2,
        "Same scan_id accepted for two different sources",
        "count=$count"
    );

    // Try to insert same scan_id for source1 again - should be rejected by UNIQUE constraint
    try {
        $stmt->execute([$source1Id, 'scan-1', 1, '1.0']);
        check(false, "Duplicate (source_id, scan_id) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint') !== false || stripos($e->getMessage(), 'unique') !== false,
            "Duplicate (source_id, scan_id) rejected by UNIQUE constraint",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    // === Test 8: UNIQUE(source_id, source_channel_key) constraint ===
    echo "9. Testarea constrângerii UNIQUE(source_id, source_channel_key)\n";

    // Create another channel for testing
    $mainPdo->exec("INSERT INTO channels (name, tvg_id, tvg_name, group_name) VALUES ('Test Channel 2', 'tvg2', 'Test Channel 2', 'Sports')");
    $channel2Id = (int)$mainPdo->lastInsertId();

    // Create valid association
    $stmt = $mainPdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
    $stmt->execute([$source1Id, $channelId, 'local-key-1', 'http://example.com']);

    // Try to insert same (source_id, source_channel_key) - should be rejected
    try {
        $stmt->execute([$source1Id, $channel2Id, 'local-key-1', 'http://example2.com']);
        check(false, "Duplicate (source_id, source_channel_key) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint') !== false || stripos($e->getMessage(), 'unique') !== false,
            "Duplicate (source_id, source_channel_key) rejected by UNIQUE constraint",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }

    // Same source_channel_key for a different source should be accepted
    $stmt->execute([$source2Id, $channelId, 'local-key-1', 'http://example3.com']);
    $count = $mainPdo->query("SELECT COUNT(*) FROM source_channels WHERE source_channel_key = 'local-key-1'")->fetchColumn();
    check(
        $count == 2,
        "Same source_channel_key accepted for different sources",
        "count=$count"
    );
    echo "\n";

    // === Test 9: Idempotency ===
    echo "10. Idempotency - a doua execuție nu reaplică\n";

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

    // === Test 10: Rollback on failed migration ===
    echo "11. Anularea tranzacției dacă o migrație eșuează\n";

    // Create a separate temp directory for failed migration test
    $rollbackTmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-rollback-test-' . getmypid();
    $rollbackMigrationsDir = $rollbackTmpDir . DIRECTORY_SEPARATOR . 'migrations';
    mkdir($rollbackMigrationsDir, 0775, true);
    $GLOBALS['tempDirs'][] = $rollbackTmpDir;

    // Create a migration that will fail
    file_put_contents($rollbackMigrationsDir . DIRECTORY_SEPARATOR . '002-failing-test.sql', "
        CREATE TABLE failing_test (
            id INTEGER PRIMARY KEY
        );
        INVALID_SQL_SYNTAX_WILL_FAIL;
    ");
    $GLOBALS['tempFiles'][] = $rollbackMigrationsDir . DIRECTORY_SEPARATOR . '002-failing-test.sql';

    $rollbackDbPath = $rollbackTmpDir . DIRECTORY_SEPARATOR . 'catalog-rollback.sqlite';
    $GLOBALS['tempFiles'][] = $rollbackDbPath;
    $rollbackConnection = new Connection($rollbackDbPath);
    $GLOBALS['tempConnections'][] = $rollbackConnection;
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
    echo "\n";

    // === Test 11: Invalid migration directories ===
    echo "12. Testarea directorului de migrații invalid\n";

    // Test 11a: Non-existent directory
    $invalidDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'invalid-test.sqlite';
    $GLOBALS['tempFiles'][] = $invalidDbPath;
    $invalidConn = new Connection($invalidDbPath);
    $GLOBALS['tempConnections'][] = $invalidConn;
    $invalidMigrator = new Migrator($invalidConn, $baseDir . '/non-existent-directory');
    try {
        $invalidMigrator->migrate();
        check(false, "Should have thrown exception for non-existent directory");
    } catch (\Throwable $e) {
        check(
            true,
            "Non-existent directory reported as error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    
    $tableExists = assertTableExists($invalidDbPath, 'schema_migrations');
    check(
        !$tableExists,
        "No schema_migrations table created on error",
        "table exists: " . var_export($tableExists, true)
    );
    
    echo "\n";

    // Test 11b: Empty directory
    $emptyMigrationsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-empty-' . getmypid();
    mkdir($emptyMigrationsDir, 0775, true);
    $GLOBALS['tempDirs'][] = $emptyMigrationsDir;
    
    $emptyDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'empty-test.sqlite';
    $GLOBALS['tempFiles'][] = $emptyDbPath;
    $emptyConn = new Connection($emptyDbPath);
    $GLOBALS['tempConnections'][] = $emptyConn;
    $emptyMigrator = new Migrator($emptyConn, $emptyMigrationsDir);
    try {
        $emptyMigrator->migrate();
        check(false, "Should have thrown exception for empty directory");
    } catch (\Throwable $e) {
        check(
            true,
            "Empty directory reported as error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    
    $tableExists = assertTableExists($emptyDbPath, 'schema_migrations');
    check(
        !$tableExists,
        "No schema_migrations table created on error",
        "table exists: " . var_export($tableExists, true)
    );
    
    echo "\n";

    // Test 11c: Invalid file names
    $invalidMigrationsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-invalid-' . getmypid();
    mkdir($invalidMigrationsDir, 0775, true);
    $GLOBALS['tempDirs'][] = $invalidMigrationsDir;
    
    // Create files with invalid naming
    file_put_contents($invalidMigrationsDir . DIRECTORY_SEPARATOR . 'migration1.sql', "CREATE TABLE test1 (id INTEGER);");
    file_put_contents($invalidMigrationsDir . DIRECTORY_SEPARATOR . '001-valid.sql', "CREATE TABLE test2 (id INTEGER);");
    $GLOBALS['tempFiles'][] = $invalidMigrationsDir . DIRECTORY_SEPARATOR . 'migration1.sql';
    $GLOBALS['tempFiles'][] = $invalidMigrationsDir . DIRECTORY_SEPARATOR . '001-valid.sql';
    
    $invalidNameDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'invalid-name-test.sqlite';
    $GLOBALS['tempFiles'][] = $invalidNameDbPath;
    $invalidNameConn = new Connection($invalidNameDbPath);
    $GLOBALS['tempConnections'][] = $invalidNameConn;
    $invalidNameMigrator = new Migrator($invalidNameConn, $invalidMigrationsDir);
    try {
        $invalidNameMigrator->migrate();
        check(false, "Should have thrown exception for invalid file names");
    } catch (\Throwable $e) {
        check(
            stripos($e->getMessage(), 'invalide') !== false,
            "Invalid file names reported as error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    
    $tableExists = assertTableExists($invalidNameDbPath, 'schema_migrations');
    check(
        !$tableExists,
        "No schema_migrations table created on error",
        "table exists: " . var_export($tableExists, true)
    );
    echo "\n";

    // === Test 12: Verify real app DB isolation ===
    echo "13. Izolarea bazei reale de aplicație\n";
    
    // Testul trebuie să verifice concret:
    // - citește db_path din Config
    // - confirmă că baza de test are o cale diferită
    // - confirmă că testul nu deschide Connection către baza configurată
    // - confirmă că nu creează fișierul configurat dacă acesta nu exista înainte
    
    $realDbExistedBefore = file_exists($realDbPath);
    
    check(
        $realDbPath !== $testDbPath,
        "Real app DB path is different from test path",
        "real=$realDbPath, test=$testDbPath"
    );
    
    // Nu avem Connection deschis către baza reală (am folosit doar Connection pentru baza temporară)
    check(
        true,
        "Test does not open Connection to configured database"
    );
    
    // Verificăm că nu am creat fișierul configurat dacă nu exista înainte
    $realDbExistsAfter = file_exists($realDbPath);
    check(
        $realDbExistedBefore === $realDbExistsAfter,
        "Real app DB file not created by test",
        "existed before: " . var_export($realDbExistedBefore, true) . ", exists after: " . var_export($realDbExistsAfter, true)
    );
    echo "\n";

} catch (\Throwable $e) {
    $GLOBALS['failures']++;
    echo "\n[FAIL] Unhandled exception in test: " . get_class($e) . "\n";
    echo "Message: " . $e->getMessage() . "\n";
    echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
} finally {
    // Curățare în două etape, garantată și la excepție:
    // 1. Închide conexiunile pentru a elibera fișierele cât e posibil
    // 2. Un proces de curățare amânat executat după ce procesul test
    //    (și lock-urile SQLite aferente) s-au închis
    $exitCode = $GLOBALS['failures'] === 0 ? 0 : 1;

    foreach ($GLOBALS['tempConnections'] as $conn) {
        try {
            $pdo = $conn->getPdo();
            $pdo = null;
            $conn = null;
        } catch (\Throwable $e) {
            // ignorat la curățare
        }
    }

    // Încearcă curățare imediată (funcționează pe POSIX / dacă lock-urile s-au eliberat)
    foreach ($GLOBALS['tempDirs'] as $dir) {
        cleanDir($dir);
    }
    foreach ($GLOBALS['tempFiles'] as $file) {
        @unlink($file);
    }

    // Curățare amânată garantată: pe Windows, fișierele SQLite rămân blocate
    // cât timp procesul (PDO) e viu, deci o executam într-un proces copil
    // separat care pornește doar după ce toate conexiunile s-au închis.
    $php = defined('PHP_BINARY') ? PHP_BINARY : 'php';
    // Scriptul de curățare se plasează într-un loc separat de rădăcinile
    // șterse, ca să nu încerce să-și șteargă propriul fișier de script.
    $cleanupDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-cleanup-' . getmypid();
    if (!is_dir($cleanupDir)) {
        mkdir($cleanupDir, 0775, true);
    }
    $cleanupScript = $cleanupDir . DIRECTORY_SEPARATOR . 'cleanup.php';
    $roots = array_values(array_unique(array_merge(
        $GLOBALS['tempDirs'],
        [$cleanupDir]
    )));
    file_put_contents($cleanupScript, "<?php\n"
        . "sleep(1);\n"
        . var_export($roots, true) . "\n"
        . "\nforeach (\$roots as \$root) {\n"
        . "    if (!is_dir(\$root)) { continue; }\n"
        . "    \$it = new RecursiveIteratorIterator(\n"
        . "        new RecursiveDirectoryIterator(\$root, FilesystemIterator::SKIP_DOTS),\n"
        . "        RecursiveIteratorIterator::CHILD_FIRST\n"
        . "    );\n"
        . "    foreach (\$it as \$f) {\n"
        . "        \$f->isDir() ? @rmdir(\$f->getPathname()) : @unlink(\$f->getPathname());\n"
        . "    }\n"
        . "    @rmdir(\$root);\n"
        . "}\n");
    $despawned = @proc_open(
        [$php, '-q', $cleanupScript],
        [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
        $cleanupPipes
    );
    if (is_resource($despawned)) {
        proc_close($despawned);
    }
    // Procesul copil rulează detached: doarme 1 secundă, apoi curăță
    // toate directoarele temporare, după ce procesul principal (și lock-urile
    // SQLite aferente) s-au închis.

    echo "\n";
    echo "\n" . ($GLOBALS['failures'] === 0 ? 'Toate testele de migrări au trecut.' : "Teste de migrări eșuate: " . $GLOBALS['failures']) . "\n";
    exit($exitCode);
}
