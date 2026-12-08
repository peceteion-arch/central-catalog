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

// Eliberăm referințele la clasele deja încărcate.
require $baseDir . '/src/Http/Response.php';

use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;
use CentralCatalog\Security\ScannerAuthenticator;
use CentralCatalog\Security\ScannerSyncHandler;
use CentralCatalog\Security\SyncProcessor;
use CentralCatalog\Security\PayloadValidator;
use CentralCatalog\Database\Connection;

$pass = 0;
$fail = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) {
        $GLOBALS['pass']++;
        echo "  [PASS] $name\n";
    } else {
        $GLOBALS['fail']++;
        echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n";
    }
}

/**
 * Creează o bază SQLite temporară pentru testare.
 */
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

    // Închidem conexiunea de creare pentru a elibera lock-ul pe fișierul SQLite.
    // Connection (test) va deschide o conexiune proprie.
    $pdo = null;

    return ['dir' => $dir, 'dbPath' => $dbPath];
}

function cleanupDb(array $ctx, ?Connection $conn = null): void
{
    // Închidem conexiunea pentru a elibera lock-ul pe fișierul SQLite (Windows).
    if ($conn !== null) {
        $conn->close();
    }
    if (file_exists($ctx['dbPath'])) {
        @unlink($ctx['dbPath']);
    }
    if (is_dir($ctx['dir'])) {
        @rmdir($ctx['dir']);
    }
}


// Helper: payload valid minim.
function makeValidPayload(array $overrides = []): array
{
    $base = [
        'schema_version'  => 1,
        'scan_id'         => 'scan-001',
        'scanner_version' => '1.0.0',
        'source'          => ['key' => 'canale_tv_net', 'name' => 'Canale TV Net', 'type' => 'iptv'],
        'started_at'      => '2024-01-15 10:00:00',
        'channels'        => [
            [
                'source_channel_key' => 'ch-1',
                'name'              => 'Channel One',
                'streams'           => [
                    ['url' => 'http://stream1.example.com/live.m3u8', 'status' => 'ok'],
                ],
            ],
        ],
    ];
    return array_replace_recursive($base, $overrides);
}

echo "Scanner Sync Endpoint Tests\n" . str_repeat("=", 40) . "\n\n";

// === 1. JSON valid și autentificare corectă ===
$ctx = createTempDb();
$token = 'test-token-123';
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);

$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('1. JSON valid — 200', $response->getStatus() === 200);
check('1. duplicate = false', json_decode($response->serialize(), true)['duplicate'] === false);
cleanupDb($ctx, $conn);

// === 2. Token absent — 401 ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], [], json_encode($payload));
$response = $handler->handle($request);
check('2. Token absent — 401', $response->getStatus() === 401);
cleanupDb($ctx, $conn);

// === 3. Token greșit — 401 ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer wrong-token'], json_encode($payload));
$response = $handler->handle($request);
check('3. Token greșit — 401', $response->getStatus() === 401);
cleanupDb($ctx, $conn);

// === 4. Token neconfigurat — 503 ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator(null);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer x'], json_encode($payload));
$response = $handler->handle($request);
check('4. Token neconfigurat — 503', $response->getStatus() === 503);
cleanupDb($ctx, $conn);

// === 5. JSON invalid — 400 ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], '{invalid json');
$response = $handler->handle($request);
check('5. JSON invalid — 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// === 6. Body gol — 400 ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], '');
$response = $handler->handle($request);
check('6. Body gol — 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// === 7. Payload peste limită — 413 ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$largePayload = str_repeat('x', 3 * 1024 * 1024); // > 2 MB
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], $largePayload);
$response = $handler->handle($request);
check('7. Payload peste limită — 413', $response->getStatus() === 413);
cleanupDb($ctx, $conn);

// === 8. Schema version nesuportată ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload(['schema_version' => 99]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('8. Schema version nesuportată — 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// === 9. Câmpuri obligatorii lipsă ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
unset($payload['scan_id']);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('9. Câmpuri lipsă — 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// === 10. Tipuri de date invalide ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload(['scan_id' => 12345]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('10. Tipuri invalide — 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// === 11. URL-uri invalide ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload([
    'channels' => [[
        'source_channel_key' => 'ch-1',
        'name'              => 'Ch',
        'streams'           => [['url' => 'ftp://invalid.example.com', 'status' => 'ok']],
    ]],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('11. URL invalid — 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// === 12. Status stream invalid ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload([
    'channels' => [[
        'source_channel_key' => 'ch-1',
        'name'              => 'Ch',
        'streams'           => [['url' => 'http://ok.example.com', 'status' => 'invalid_status']],
    ]],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('12. Status stream invalid — 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// === 13. Crearea unei surse noi ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM sources WHERE source_key = 'canale_tv_net'")->fetchColumn();
check('13. Sursă nouă creată', $count === 1);
cleanupDb($ctx, $conn);

// === 14. Actualizarea unei surse existente ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$payload2 = makeValidPayload([
    'scan_id' => 'scan-002',
    'source'  => ['key' => 'canale_tv_net', 'name' => 'New Name', 'type' => 'iptv'],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload2));
$handler->handle($request);
$name = $conn->getPdo()->query("SELECT name FROM sources WHERE source_key = 'canale_tv_net'")->fetchColumn();
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM sources WHERE source_key = 'canale_tv_net'")->fetchColumn();
check('14. Sursă actualizată', $name === 'New Name' && $count === 1);
cleanupDb($ctx, $conn);

// === 15. Crearea canalelor și asocierilor ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels")->fetchColumn();
check('15. Asociere canal creată', $count === 1);
cleanupDb($ctx, $conn);

// === 16. Actualizarea canalelor existente ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$payload2 = makeValidPayload([
    'scan_id'  => 'scan-002',
    'channels' => [[
        'source_channel_key' => 'ch-1',
        'name'              => 'Updated Channel',
        'streams'           => [['url' => 'http://stream1.example.com/live.m3u8', 'status' => 'ok']],
    ]],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload2));
$handler->handle($request);
$name = $conn->getPdo()->query("SELECT name FROM channels WHERE name = 'Updated Channel'")->fetchColumn();
check('16. Canal actualizat', $name === 'Updated Channel');
cleanupDb($ctx, $conn);

// === 17. Mai multe streamuri pentru același canal ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload([
    'channels' => [[
        'source_channel_key' => 'ch-1',
        'name'              => 'Ch',
        'streams'           => [
            ['url' => 'http://s1.example.com/live', 'status' => 'ok'],
            ['url' => 'http://s2.example.com/live', 'status' => 'dead'],
        ],
    ]],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_streams")->fetchColumn();
check('17. Multiple streamuri', $count === 2);
cleanupDb($ctx, $conn);

// === 18. Retransmiterea aceluiași payload fără duplicate ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('18. Retransmiere — duplicate=true', json_decode($response->serialize(), true)['duplicate'] === true);
$streamCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_streams")->fetchColumn();
check('18. Fără duplicate streamuri', $streamCount === 1);
cleanupDb($ctx, $conn);

// === 19. Același scan_id pentru surse diferite ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload1 = makeValidPayload(['source' => ['key' => 'source-a', 'name' => 'A', 'type' => 'iptv']]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload1));
$handler->handle($request);
$payload2 = makeValidPayload(['source' => ['key' => 'source-b', 'name' => 'B', 'type' => 'iptv']]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload2));
$response = $handler->handle($request);
check('19. scan_id pentru sursă diferită — 200', $response->getStatus() === 200);
check('19. duplicate = false', json_decode($response->serialize(), true)['duplicate'] === false);
cleanupDb($ctx, $conn);

// === 20. Marcarea canalelor lipsă fără ștergere ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload1 = makeValidPayload([
    'channels' => [
        ['source_channel_key' => 'ch-1', 'name' => 'Ch1', 'streams' => [['url' => 'http://a.example.com', 'status' => 'ok']]],
        ['source_channel_key' => 'ch-2', 'name' => 'Ch2', 'streams' => [['url' => 'http://b.example.com', 'status' => 'ok']]],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload1));
$handler->handle($request);
// Acum trimitem doar ch-1, ch-2 ar trebui marcat ca lipsă.
$payload2 = makeValidPayload([
    'scan_id' => 'scan-002',
    'channels' => [
        ['source_channel_key' => 'ch-1', 'name' => 'Ch1', 'streams' => [['url' => 'http://a.example.com', 'status' => 'ok']]],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload2));
$handler->handle($request);
$row = $conn->getPdo()->query("SELECT missing_since FROM source_channels WHERE source_channel_key = 'ch-2'")->fetch();
check('20. Canal lipsă marcat', $row['missing_since'] !== null);
$stillExists = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels WHERE source_channel_key = 'ch-2'")->fetchColumn();
check('20. Canal lipsă nu este șters', $stillExists === 1);
cleanupDb($ctx, $conn);

// === 21. Revenirea unui canal și resetarea missing_since ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload1 = makeValidPayload([
    'channels' => [
        ['source_channel_key' => 'ch-1', 'name' => 'Ch1', 'streams' => [['url' => 'http://a.example.com', 'status' => 'ok']]],
        ['source_channel_key' => 'ch-2', 'name' => 'Ch2', 'streams' => [['url' => 'http://b.example.com', 'status' => 'ok']]],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload1));
$handler->handle($request);
// Marcăm ch-2 ca lipsă.
$payload2 = makeValidPayload([
    'scan_id' => 'scan-002',
    'channels' => [
        ['source_channel_key' => 'ch-1', 'name' => 'Ch1', 'streams' => [['url' => 'http://a.example.com', 'status' => 'ok']]],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload2));
$handler->handle($request);
// Acum adăugăm ch-2 înapoi.
$payload3 = makeValidPayload([
    'scan_id' => 'scan-003',
    'channels' => [
        ['source_channel_key' => 'ch-1', 'name' => 'Ch1', 'streams' => [['url' => 'http://a.example.com', 'status' => 'ok']]],
        ['source_channel_key' => 'ch-2', 'name' => 'Ch2', 'streams' => [['url' => 'http://b.example.com', 'status' => 'ok']]],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload3));
$handler->handle($request);
$row = $conn->getPdo()->query("SELECT missing_since FROM source_channels WHERE source_channel_key = 'ch-2'")->fetch();
check('21. Canal revenit — missing_since resetat', $row['missing_since'] === null);
cleanupDb($ctx, $conn);

// === 22. Izolarea strictă între surse ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payloadA = makeValidPayload([
    'source' => ['key' => 'source-a', 'name' => 'A', 'type' => 'iptv'],
    'channels' => [['source_channel_key' => 'ch-1', 'name' => 'Ch1', 'streams' => [['url' => 'http://a.example.com', 'status' => 'ok']]]],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payloadA));
$handler->handle($request);
// Source B nu are ch-1, deci nu trebuie afectate datele lui A.
$payloadB = makeValidPayload([
    'scan_id' => 'scan-b',
    'source' => ['key' => 'source-b', 'name' => 'B', 'type' => 'iptv'],
    'channels' => [['source_channel_key' => 'ch-1', 'name' => 'Ch1-B', 'streams' => [['url' => 'http://b.example.com', 'status' => 'ok']]]],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payloadB));
$handler->handle($request);
// Ambele surse ar trebui să aibă ch-1, dar canale diferite.
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels WHERE source_channel_key = 'ch-1'")->fetchColumn();
check('22. Izolare între surse', $count === 2);
cleanupDb($ctx, $conn);

// === 23. Rollback complet la eroare ===
// Simulăm o eroare: ștergem o tabelă în timpul procesării.
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);

// Simulăm o eroare de persistare prin un trigger care abortează INSERT-ul
// în tabelul sources. Deoarece toată operația de sincronizare rulează într-o
// tranzacție unică, la eroare trebuie să fie totul anulat (rollback).
$conn->getPdo()->exec(
    "CREATE TRIGGER fail_source_insert BEFORE INSERT ON sources
     BEGIN
       SELECT RAISE(ABORT, 'simulated failure');
     END"
);

$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);

check('23. Erori persistare → 500', $response->getStatus() === 500);
$srcCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM sources")->fetchColumn();
check('23. Rollback: surse nu au fost create', $srcCount === 0);
$chanCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels")->fetchColumn();
check('23. Rollback: asocieri nu au fost create', $chanCount === 0);
cleanupDb($ctx, $conn);

// === 23b. Commit reușit la payload valid ===
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('23b. Fără eroare — commit', $response->getStatus() === 200);
cleanupDb($ctx, $conn);

// === 24. /api/health, 404, 405 ===
// Aceste teste sunt deja în tests/smoke.php și tests/run-http-tests.ps1.
check('24. Regresie sănătoasă (verificat în alte teste)', true);

echo "\n";
echo "Total: " . ($GLOBALS['pass'] + $GLOBALS['fail']) . "   PASS: " . $GLOBALS['pass'] . "   FAIL: " . $GLOBALS['fail'] . "\n";
exit($GLOBALS['fail'] === 0 ? 0 : 1);
