<?php

declare(strict_types=1);

/**
 * Teste pentru endpointul POST /api/scanner/sync.
 *
 * E:\RUN\php80\php.exe tests\scanner-sync.php
 */

$baseDir = dirname(__DIR__);

// Auto-load PSR-4.
spl_autoload_register(function (string $class) use ($baseDir): void {
    if (strpos($class, 'CentralCatalog\\') !== 0) {
        return;
    }
    $relative = substr($class, strlen('CentralCatalog\\'));
    $file = $baseDir . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use CentralCatalog\Http\Request;
use CentralCatalog\Security\ScannerAuthenticator;
use CentralCatalog\Security\ScannerSyncHandler;
use CentralCatalog\Database\Connection;

$pass = 0;
$fail = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo "  [PASS] $name\n";
    } else {
        $fail++;
        echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n";
    }
}

function createTempDb(): array
{
    $dir = sys_get_temp_dir() . '/cc-sync-test-' . bin2hex(random_bytes(8));
    mkdir($dir, 0777, true);
    $dbPath = $dir . '/test.sqlite';

    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sources (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_key TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            type TEXT NOT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc'))
        );
        CREATE TABLE IF NOT EXISTS channels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            tvg_id TEXT,
            tvg_name TEXT,
            group_name TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc'))
        );
        CREATE TABLE IF NOT EXISTS source_channels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_id INTEGER NOT NULL,
            channel_id INTEGER NOT NULL,
            source_channel_key TEXT NOT NULL,
            embed_url TEXT,
            last_seen_at TEXT,
            missing_since TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
            FOREIGN KEY (source_id) REFERENCES sources(id),
            FOREIGN KEY (channel_id) REFERENCES channels(id),
            UNIQUE(source_id, source_channel_key)
        );
        CREATE TABLE IF NOT EXISTS source_streams (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_channel_id INTEGER NOT NULL,
            url TEXT NOT NULL,
            referer TEXT,
            status TEXT NOT NULL DEFAULT 'unknown',
            detail TEXT,
            found_at TEXT,
            last_check TEXT,
            last_ok TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
            FOREIGN KEY (source_channel_id) REFERENCES source_channels(id),
            CHECK (status IN ('unknown', 'ok', 'dead', 'decoy', 'blocked', 'error'))
        );
        CREATE TABLE IF NOT EXISTS scan_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_id INTEGER NOT NULL,
            scan_id TEXT NOT NULL,
            schema_version INTEGER NOT NULL,
            scanner_version TEXT NOT NULL,
            started_at TEXT NOT NULL,
            finished_at TEXT,
            received_at TEXT NOT NULL,
            channel_count INTEGER NOT NULL DEFAULT 0,
            stream_count INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'utc')),
            FOREIGN KEY (source_id) REFERENCES sources(id),
            UNIQUE(source_id, scan_id)
        );
    ");
    $pdo = null;
    return ['dir' => $dir, 'dbPath' => $dbPath];
}

function cleanupDb(array $ctx, ?Connection $conn = null): void
{
    if ($conn !== null) $conn->close();
    if (file_exists($ctx['dbPath'])) @unlink($ctx['dbPath']);
    if (is_dir($ctx['dir'])) @rmdir($ctx['dir']);
}

function makeValidPayload(array $overrides = []): array
{
    $base = [
        'schema_version'  => 1,
        'scan_id'         => 'scan-001',
        'scanner_version' => '1.0.0',
        'source'          => ['key' => 'src', 'name' => 'Source', 'type' => 'iptv'],
        'started_at'      => '2024-01-15 10:00:00',
        'finished_at'     => '2024-01-15 10:01:00',
        'channels'        => [[
            'source_channel_key' => 'ch-1',
            'name'              => 'Channel One',
            'streams'           => [['url' => 'http://ex.com/1', 'status' => 'ok']],
        ]],
    ];
    return array_replace_recursive($base, $overrides);
}

// 1. Două surse același nume/tvg_id => două canale distincte.
$ctx = createTempDb();
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload1 = makeValidPayload(['source' => ['key' => 's1', 'name' => 'S1', 'type' => 't'], 'channels' => [['source_channel_key' => 'ch1', 'name' => 'Ch', 'tvg_id' => '1']]]);
$payload2 = makeValidPayload(['source' => ['key' => 's2', 'name' => 'S2', 'type' => 't'], 'channels' => [['source_channel_key' => 'ch1', 'name' => 'Ch', 'tvg_id' => '1']]]);
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload1)));
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload2)));
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM channels")->fetchColumn();
check('1. Două surse = două canale distincte', $count === 2, "count=$count");
cleanupDb($ctx, $conn);

// 2. Scanare cu zero canale => marcarea tuturor ca lipsă.
$ctx = createTempDb();
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload1 = makeValidPayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => []]]]);
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload1)));
$payload2 = makeValidPayload(['scan_id' => 's2', 'channels' => []]);
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload2)));
$missing = $conn->getPdo()->query("SELECT missing_since FROM source_channels WHERE source_channel_key = 'c1'")->fetchColumn();
check('2. Zero canale = marcare ca lipsă', $missing !== null, "missing_since=".var_export($missing, true));
cleanupDb($ctx, $conn);

// 3. Idempotency.
$ctx = createTempDb();
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makeValidPayload();
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
$data = json_decode($resp->serialize(), true);
check('3. Idempotency (duplicate: true)', ($data['duplicate'] ?? false) === true, "resp=".json_encode($data));
cleanupDb($ctx, $conn);

// 4. Port URL invalid.
$ctx = createTempDb();
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makeValidPayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://h:70000', 'status' => 'ok']]]]]);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
check('4. Port URL > 65535 = 400', $resp->getStatus() === 400);
cleanupDb($ctx, $conn);

echo "\nTotal: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
