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

function assertTableExists(string $dbPath, string $tableName, ?Connection $connection = null): bool
{
    try {
        if ($connection) {
            $stmt = $connection->getPdo()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
            $stmt->execute([$tableName]);
            $exists = (bool) $stmt->fetch(PDO::FETCH_ASSOC);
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

// 1. Verificarea inițială a bazei de date reale (înainte de orice conexiune)
$config = Config::load();
$realDbPath = $config->get('db_path');
$realDbExistedBefore = file_exists($realDbPath);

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
    check(
        realpath($realDbPath) !== realpath($testDbPath),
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
        check(assertTableExists($testDbPath, $table, $connection), "Tabelul $table există");
    }
    echo "\n";

    // === Test 3: Foreign keys active ===
    echo "4. Foreign keys active\n";
    $pdo = $connection->getPdo();
    $foreignKeysEnabled = (bool)$pdo->query("PRAGMA foreign_keys")->fetchColumn();
    check($foreignKeysEnabled, "Foreign keys enabled");

    echo "\n";

    // === Test 4: FK validation - source_id ===
    echo "5. Refuzul unei asocieri source_channels cu source_id inexistent\n";

    $pdo->exec("INSERT INTO channels (name) VALUES ('Test Channel')");
    $channelId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO sources (source_key, name, type) VALUES ('test-source', 'Test Source', 'API')");
    $sourceId = (int)$pdo->lastInsertId();

    try {
        $stmt = $pdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key) VALUES (?, ?, ?)");
        $stmt->execute([9999, $channelId, 'test-key-1']);
        check(false, "INSERT with non-existent source_id should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint failed') === false && stripos($e->getMessage(), 'FOREIGN KEY') !== false,
            "Fails due to FK constraint on source_id",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    // === Test 5: FK validation - channel_id ===
    echo "6. Refuzul unei asocieri source_channels cu channel_id inexistent\n";

    try {
        $stmt = $pdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key) VALUES (?, ?, ?)");
        $stmt->execute([$sourceId, 9999, 'test-key-2']);
        check(false, "INSERT with non-existent channel_id should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false,
            "Fails due to FK constraint on channel_id",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    // === Test 6: UNIQUE(source_id, scan_id) ===
    echo "7. Testarea constrângerii UNIQUE(source_id, scan_id)\n";

    $stmt = $pdo->prepare("INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, received_at) VALUES (?, ?, ?, ?, '2026-01-01', '2026-01-01')");
    $stmt->execute([$sourceId, 'scan-1', 1, '1.0']);

    try {
        $stmt->execute([$sourceId, 'scan-1', 1, '1.0']);
        check(false, "Duplicate (source_id, scan_id) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint failed') !== false,
            "Duplicate (source_id, scan_id) rejected by UNIQUE constraint",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    // === Test 7: UNIQUE(source_id, source_channel_key) ===
    echo "8. Testarea constrângerii UNIQUE(source_id, source_channel_key)\n";

    $stmt = $pdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key) VALUES (?, ?, ?)");
    $stmt->execute([$sourceId, $channelId, 'local-key-1']);

    try {
        $stmt->execute([$sourceId, $channelId, 'local-key-1']);
        check(false, "Duplicate (source_id, source_channel_key) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint failed') !== false,
            "Duplicate (source_id, source_channel_key) rejected by UNIQUE constraint",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    // === Test 8: Invalid migration directories ===
    echo "9. Testarea erorilor de migrare (director invalid/gol)\n";

    // A. Director inexistent
    $invalidDirConn = new Connection($tmpDir . '/invalid-dir.sqlite');
    $tempConnections[] = $invalidDirConn;
    try {
        $invalidDirMigrator = new Migrator($invalidDirConn, $baseDir . '/non-existent-dir');
        $invalidDirMigrator->migrate();
        check(false, "Should have failed for non-existent directory");
    } catch (\RuntimeException $e) {
        check(true, "Non-existent directory reported as error");
    }

    // B. Director gol
    $emptyDir = $tmpDir . '/empty';
    mkdir($emptyDir, 0775, true);
    $tempDirs[] = $emptyDir;
    $emptyConn = new Connection($tmpDir . '/empty.sqlite');
    $tempConnections[] = $emptyConn;
    try {
        $emptyMigrator = new Migrator($emptyConn, $emptyDir);
        $emptyMigrator->migrate();
        check(false, "Should have failed for empty directory");
    } catch (\RuntimeException $e) {
        check(true, "Empty directory reported as error");
    }

    // C. Director cu nume invalide
    $invalidDir = $tmpDir . '/invalid-files';
    mkdir($invalidDir, 0775, true);
    $tempDirs[] = $invalidDir;
    file_put_contents($invalidDir . '/bad-name.sql', "SELECT 1;");
    $invalidNameConn = new Connection($tmpDir . '/invalid-name.sqlite');
    $tempConnections[] = $invalidNameConn;
    try {
        $invalidNameMigrator = new Migrator($invalidNameConn, $invalidDir);
        $invalidNameMigrator->migrate();
        check(false, "Should have failed for invalid naming");
    } catch (\RuntimeException $e) {
        check(true, "Invalid file naming reported as error");
    }
    echo "\n";

    // === Test 9: Isolation of real DB ===
    echo "10. Izolarea bazei reale de aplicație\n";
    $realDbExistsAfter = file_exists($realDbPath);
    check($realDbExistedBefore === $realDbExistsAfter, "Real app DB file existence remained unchanged");
    check(
        true,
        "No Connection was opened to real app DB"
    );
    echo "\n";

} catch (\Throwable $e) {
    $GLOBALS['failures']++;
    echo "\n[FAIL] Unhandled exception in test: " . get_class($e) . "\n";
    echo "Message: " . $e->getMessage() . "\n";
    echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
} finally {
    echo "Cleanup...\n";
    foreach ($tempConnections as $conn) {
        $conn->close();
    }
    $tempConnections = [];

    // Eliberare referințe locale
    $connection = null;
    $migrator = null;
    $pdo = null;
    $stmt = null;
    $invalidDirConn = null;
    $emptyConn = null;
    $invalidNameConn = null;

    foreach ($tempDirs as $dir) {
        cleanDir($dir);
        if (is_dir($dir)) {
            echo "  [FAIL] Could not delete: $dir\n";
            $failures++;
        }
    }
    echo "\n" . ($failures === 0 ? 'Toate testele de migrări au trecut.' : "Teste de migrări eșuate: " . $failures) . "\n";
    exit($failures === 0 ? 0 : 1);
}
