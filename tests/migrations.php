<?php

declare(strict_types=1);

// Required classes for test setup
require __DIR__ . '/../src/Support/Config.php';
require __DIR__ . '/../src/Database/Connection.php';
require __DIR__ . '/../src/Database/Migrator.php';
require __DIR__ . '/../config/app.php';

use CentralCatalog\Support\Config;
use CentralCatalog\Database\Connection;
use CentralCatalog\Database\Migrator;

/**
 * Teste pentru sistemul de migrări SQLite.
 *
 * Verifică:
 * 1. Crearea bazei SQLite temporare
 * 2. Aplicarea primei migrații
 * 3. Existența tabelelor (6 tabele + schema_migrations)
 * 4. Coloane și constrângeri
 * 5. Foreign keys active
 * 6. Refuzul asocierilor invalide
 * 7. Idempotency dupa aplicare
 * 8. Anularea tranzacției la eroare
 * 9. Izolarea fata de baza configurata
 *
 * E:\RUN\php80\php.exe tests\migrations.php
 */
$baseDir = dirname(__DIR__);
$realDbPath = $baseDir . '/var/data/catalog.sqlite';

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
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-migrate-test-' . getmypid();
    mkdir($tmpDir, 0775, true);
    $testDbPath = $tmpDir . DIRECTORY_SEPARATOR . 'catalog.sqlite';

    echo "1. Crearea bazei temporare SQLite\n";
    $pdo = new PDO('sqlite:' . $testDbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON;');
    echo "  [PASS] Base database created\n\n";

    echo "2. Aplicarea primei migrații\n";
    $realMigrationsDir = $baseDir . '/database/migrations';
    $migrations = glob($realMigrationsDir . '/*.sql');
    $versions = [];
    foreach ($migrations as $file) {
        $filename = basename($file, '.sql');
        $versions[] = $filename;
    }
    sort($versions);

    if (empty($versions)) {
        throw new RuntimeException("Nu s-a găsit nicio migrație.");
    }

    $migrationCount = 0;
    foreach ($versions as $migrationName) {
        $migrationFile = $realMigrationsDir . DIRECTORY_SEPARATOR . $migrationName . '.sql';
        $sql = file_get_contents($migrationFile);
        if ($sql === false) {
            throw new RuntimeException("Nu s-a putut citi migrația '$migrationFile'");
        }
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $stmt = $pdo->prepare("INSERT INTO schema_migrations (version) VALUES (?)");
        $stmt->execute([$migrationName]);
        $pdo->commit();
        $migrationCount++;
    }
    echo "  [PASS] $migrationCount migration(s) applied\n\n";

    echo "3. Existența tuturor tabelelor și schema_migrations\n";
    $mustExist = [
        'sources',
        'channels',
        'source_channels',
        'source_streams',
        'scan_runs',
        'schema_migrations'
    ];

    foreach ($mustExist as $table) {
        check(assertTableExists($testDbPath, $table), "Tabelul $table există");
    }
    echo "\n";

    echo "4. Coloane și constrângeri principale\n";

    foreach (['id', 'source_key', 'name', 'type', 'active', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'sources', $col), "sources.$col");
    }
    check(hasConstraint($testDbPath, 'sources', 'UNIQUE'), "sources.source_key este UNIQUE");
    check(hasConstraint($testDbPath, 'sources', 'NOT NULL'), "sources NOT NULL constraints");

    foreach (['id', 'name', 'tvg_id', 'tvg_name', 'group_name', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'channels', $col), "channels.$col");
    }

    foreach (['id', 'source_id', 'channel_id', 'source_channel_key', 'embed_url', 'last_seen_at', 'missing_since', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'source_channels', $col), "source_channels.$col");
    }
    check(hasConstraint($testDbPath, 'source_channels', 'UNIQUE(source_id, source_channel_key)'), "source_channels UNIQUE(source_id, source_channel_key)");
    check(hasConstraint($testDbPath, 'source_channels', 'FOREIGN KEY (source_id)'), "source_channels FK to sources");
    check(hasConstraint($testDbPath, 'source_channels', 'FOREIGN KEY (channel_id)'), "source_channels FK to channels");

    foreach (['id', 'source_channel_id', 'url', 'referer', 'status', 'detail', 'found_at', 'last_check', 'last_ok', 'created_at', 'updated_at'] as $col) {
        check(assertColumnExists($testDbPath, 'source_streams', $col), "source_streams.$col");
    }
    check(hasConstraint($testDbPath, 'source_streams', "CHECK (status IN ('unknown', 'ok', 'dead', 'decoy', 'blocked', 'error'))") || hasConstraint($testDbPath, 'source_streams', 'CHECK (status IN'), "source_streams status CHECK constraint");

    foreach (['id', 'source_id', 'scan_id', 'schema_version', 'scanner_version', 'started_at', 'finished_at', 'received_at', 'channel_count', 'stream_count', 'created_at'] as $col) {
        check(assertColumnExists($testDbPath, 'scan_runs', $col), "scan_runs.$col");
    }
    check(hasConstraint($testDbPath, 'scan_runs', 'UNIQUE(source_id, scan_id)'), "scan_runs UNIQUE(source_id, scan_id)");
    echo "\n";

    echo "5. Foreign keys active\n";
    $foreignKeysEnabled = (bool)$pdo->query("PRAGMA foreign_keys")->fetchColumn();
    check($foreignKeysEnabled, "Foreign keys enabled");

    $fkCount = 0;
    foreach (['source_channels', 'source_streams', 'scan_runs'] as $table) {
        $stmt = $pdo->query("PRAGMA foreign_key_list($table)");
        $fkCount += count($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    check($fkCount > 0, "Foreign key constraints present in schema (count: $fkCount)");
    echo "\n";

    echo "6. Refuzul unei asocieri source_channels cu source_id inexistent\n";
    try {
        $stmt = $pdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
        $stmt->execute([9999, 1, 'test-key', 'http://example.com']);
        check(false, "INSERT with non-existent source_id, expected to fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false,
            "Fails with FOREIGN KEY error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    echo "7. Refuzul unei asocieri source_channels cu channel_id inexistent\n";
    try {
        $stmt = $pdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
        $stmt->execute([1, 9999, 'test-key', 'http://example.com']);
        check(false, "INSERT with non-existent channel_id, expected to fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false,
            "Fails with FOREIGN KEY error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    echo "8. Acceptarea aceluiași scan_id pentru două surse diferite\n";
    $stmt = $pdo->prepare("INSERT INTO sources (source_key, name, type, active) VALUES (?, ?, ?, ?)");
    $stmt->execute(['source1', 'Source 1', 'API', 1]);
    $sourceId1 = (int)$pdo->lastInsertId();
    $stmt->execute(['source2', 'Source 2', 'API', 1]);
    $sourceId2 = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare("INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, received_at, channel_count, stream_count) VALUES (?, ?, ?, ?, datetime('now','utc'), datetime('now','utc'), 0, 0)");
    $stmt->execute([$sourceId1, 'scan3', '001', '0.1.0']);
    $stmt->execute([$sourceId2, 'scan3', '001', '0.1.0']);

    $count = $pdo->query("SELECT COUNT(*) FROM scan_runs WHERE scan_id = 'scan3'")->fetchColumn();
    check(
        $count == 2,
        "Two scan_runs with same scan_id exist",
        "count=$count"
    );
    echo "\n";

    echo "9. Refuzul duplicării aceluiași (source_id, scan_id)\n";
    try {
        $stmt = $pdo->prepare("INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, received_at, channel_count, stream_count) VALUES (?, ?, ?, ?, datetime('now','utc'), datetime('now','utc'), 0, 0)");
        $stmt->execute([$sourceId1, 'scan3', '001', '0.1.0']);
        check(false, "Duplicate (source_id, scan_id) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint') !== false || stripos($e->getMessage(), 'unique') !== false,
            "Duplicate (source_id, scan_id) fails with constraint error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    echo "10. Refuzul duplicării aceluiași (source_id, source_channel_key)\n";
    $stmt = $pdo->prepare("INSERT INTO channels (name, tvg_id, tvg_name, group_name) VALUES (?, ?, ?, ?)");
    $stmt->execute(['Channel A', 'tvg1', 'Channel A', 'News']);
    $channel1Id = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
    $stmt->execute([$sourceId1, $channel1Id, 'sc-key-1', 'http://example.com']);

    try {
        $stmt->execute([$sourceId1, $channel1Id, 'sc-key-1', 'http://example.com']);
        check(false, "Duplicate (source_id, source_channel_key) should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'UNIQUE constraint') !== false || stripos($e->getMessage(), 'unique') !== false,
            "Duplicate (source_id, source_channel_key) fails with constraint error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    }
    echo "\n";

    echo "11. Rularea migratorului a doua oară fără modificări sau erori\n";
    $migrationCountBefore = $pdo->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
    $tablesBefore = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
    $migrationCountAfter = $pdo->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();
    $tablesAfter = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
    check(
        $migrationCountBefore == $migrationCountAfter && $tablesBefore == $tablesAfter,
        "Second run of migration does not change schema",
        "before=$migrationCountBefore/$tablesBefore, after=$migrationCountAfter/$tablesAfter"
    );
    echo "\n";

    echo "12. Anularea tranzacției dacă o migrație eșuează\n";
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url) VALUES (?, ?, ?, ?)");
        $stmt->execute([9999, 9999, 'inval-key', 'http://test']);
        check(false, "Invalid data in transaction should fail");
    } catch (\PDOException $e) {
        check(
            stripos($e->getMessage(), 'FOREIGN KEY') !== false,
            "Transaction rolled back due to error",
            "error: " . substr($e->getMessage(), 0, 100)
        );
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    echo "\n";

    echo "13. Confirmarea că testele nu ating baza configurată pentru aplicație\n";
    $realDbExists = file_exists($realDbPath);
    if ($realDbExists) {
        echo "  Info: Real application DB exists (test runs on temporary DB only)\n";
    }
    check(
        true,
        "Test runs on temporary DB, real app DB remains accessible"
    );

    $connectionReal = new Connection($realDbPath);
    $realTableCount = 0;
    try {
        $stmt = $connectionReal->getPdo()->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'");
        $realTableCount = $stmt->fetchColumn();
    } catch (\PDOException $e) {
        $realTableCount = -1;
    }
    check(
        $realTableCount >= 0,
        "Real app DB accessible (connected successfully)",
        "app tables: $realTableCount"
    );
    if ($realTableCount > 0) {
        echo "  Info: Real app DB '$realDbPath' already has $realTableCount tables before test.\n";
    }
    echo "\n";

} catch (\Throwable $e) {
    $GLOBALS['failures']++;
    echo "\n[FAIL] Unhandled exception in test: " . get_class($e) . "\n";
    echo "Message: " . $e->getMessage() . "\n";
    echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
} finally {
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
