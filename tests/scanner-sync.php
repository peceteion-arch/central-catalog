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
use CentralCatalog\Security\PayloadValidator;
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
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/002-resolver-columns.sql'));
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/003-source-channel-identity.sql'));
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
        'started_at'      => '2024-01-15T10:00:00Z',
        'finished_at'     => '2024-01-15T10:01:00Z',
        'channels'        => [
            [
                'source_channel_key' => 'ch-1',
                'name'              => 'Channel One',
                'streams'           => [
                    ['url' => 'http://ex.com/1', 'status' => 'ok'],
                ],
            ],
        ],
    ];
    $payload = array_replace_recursive($base, $overrides);
    // 'channels' trebuie înlocuit integral, nu fuzionat (array_replace_recursive fuzionează listele).
    if (array_key_exists('channels', $overrides)) {
        $payload['channels'] = $overrides['channels'];
    }
    return $payload;
}

echo "Scanner Sync Endpoint Tests\n" . str_repeat("=", 40) . "\n\n";

// 1. POST valid cu autentificare
$ctx = createTempDb();
$token = 'test-token-123';
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('1. JSON valid - 200', $response->getStatus() === 200);
check('1b. duplicate = false', json_decode($response->serialize(), true)['duplicate'] === false);
cleanupDb($ctx, $conn);

// 2. Token absent - 401
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], [], json_encode($payload));
$response = $handler->handle($request);
check('2. Token absent - 401', $response->getStatus() === 401);
cleanupDb($ctx, $conn);

// 3. Token greșit - 401
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer wrong-token'], json_encode($payload));
$response = $handler->handle($request);
check('3. Token greșit - 401', $response->getStatus() === 401);
cleanupDb($ctx, $conn);

// 4. Token neconfigurat - 503
$ctx = createTempDb();
$auth = new ScannerAuthenticator(null);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer x'], json_encode($payload));
$response = $handler->handle($request);
check('4. Token neconfigurat - 503', $response->getStatus() === 503);
cleanupDb($ctx, $conn);

// 5. JSON invalid - 400
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], '{invalid json');
$response = $handler->handle($request);
check('5. JSON invalid - 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// 6. Body gol - 400
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], '');
$response = $handler->handle($request);
check('6. Body gol - 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// 7. Payload peste limită - 413
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$largePayload = str_repeat('x', 3 * 1024 * 1024);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], $largePayload);
$response = $handler->handle($request);
check('7. Payload peste limită - 413', $response->getStatus() === 413);
cleanupDb($ctx, $conn);

// 8. Schema version nesuportată
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload(['schema_version' => 99]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('8. Schema version nesuportată - 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// 9. Câmpuri obligatorii lipsă
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
unset($payload['scan_id']);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('9. Câmpuri obligatorii lipsă - 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// 10. Tipuri de date invalide
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload(['scan_id' => 12345]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('10. Tipuri invalide - 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// 11. URL invalid (protocol nepermis)
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload([
    'channels' => [
        [
            'source_channel_key' => 'ch-1',
            'name'              => 'Ch',
            'streams'           => [
                ['url' => 'ftp://invalid.example.com', 'status' => 'ok'],
            ],
        ],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('11. URL invalid - 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// 12. Status stream invalid
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload([
    'channels' => [
        [
            'source_channel_key' => 'ch-1',
            'name'              => 'Ch',
            'streams'           => [
                ['url' => 'http://ok.example.com', 'status' => 'invalid_status'],
            ],
        ],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('12. Status stream invalid - 400', $response->getStatus() === 400);
cleanupDb($ctx, $conn);

// 13. Crearea unei surse noi
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload(['source' => ['key' => 'canale_tv_net', 'name' => 'Canale TV Net', 'type' => 'iptv']]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM sources WHERE source_key = 'canale_tv_net'")->fetchColumn();
check('13. Sursă nouă creată', $count === 1);
cleanupDb($ctx, $conn);

// 14. Actualizarea unei surse existente
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload(['source' => ['key' => 'canale_tv_net', 'name' => 'Old Name', 'type' => 'iptv']]);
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

// 15. Crearea canalelor și asocierilor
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

// 16. Actualizarea canalelor existente
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$payload2 = makeValidPayload([
    'scan_id'  => 'scan-002',
    'channels' => [
        [
            'source_channel_key' => 'ch-1',
            'name'              => 'Updated Channel',
            'streams'           => [
                ['url' => 'http://ex.com/1', 'status' => 'ok'],
            ],
        ],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload2));
$handler->handle($request);
$name = $conn->getPdo()->query("SELECT name FROM channels WHERE name = 'Updated Channel'")->fetchColumn();
check('16. Canal actualizat', $name === 'Updated Channel');
cleanupDb($ctx, $conn);

// 17. Mai multe streamuri pentru același canal
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload([
    'channels' => [
        [
            'source_channel_key' => 'ch-1',
            'name'              => 'Ch',
            'streams'           => [
                ['url' => 'http://s1.example.com/live', 'status' => 'ok'],
                ['url' => 'http://s2.example.com/live', 'status' => 'dead'],
            ],
        ],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_streams")->fetchColumn();
check('17. Multiple streamuri', $count === 2);
cleanupDb($ctx, $conn);

// 18. Retransmiterea aceluiași payload - idempotency
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$handler->handle($request);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
$data = json_decode($response->serialize(), true);
check('18. Retransmiere - duplicate=true', ($data['duplicate'] ?? false) === true);
$streamCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_streams")->fetchColumn();
check('18b. Fără duplicate streamuri', $streamCount === 1);
cleanupDb($ctx, $conn);

// 19. Același scan_id pentru surse diferite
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
$data19 = json_decode($response->serialize(), true);
check('19. scan_id pentru sursă diferită - 200', $response->getStatus() === 200);
check('19b. duplicate = false', ($data19['duplicate'] ?? true) === false);
cleanupDb($ctx, $conn);

// 20. Marcarea canalelor lipsă fără ștergere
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
check('20b. Canal lipsă nu este șters', $stillExists === 1);
cleanupDb($ctx, $conn);

// 21. Revenirea unui canal și resetarea missing_since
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
$payload2 = makeValidPayload([
    'scan_id' => 'scan-002',
    'channels' => [
        ['source_channel_key' => 'ch-1', 'name' => 'Ch1', 'streams' => [['url' => 'http://a.example.com', 'status' => 'ok']]],
    ],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload2));
$handler->handle($request);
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
check('21. Canal revenit - missing_since resetat', $row['missing_since'] === null);
cleanupDb($ctx, $conn);

// 22. Izolarea strictă între surse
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
$payloadB = makeValidPayload([
    'scan_id' => 'scan-b',
    'source' => ['key' => 'source-b', 'name' => 'B', 'type' => 'iptv'],
    'channels' => [['source_channel_key' => 'ch-1', 'name' => 'Ch1-B', 'streams' => [['url' => 'http://b.example.com', 'status' => 'ok']]]],
]);
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payloadB));
$handler->handle($request);
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels WHERE source_channel_key = 'ch-1'")->fetchColumn();
check('22. Izolare între surse', $count === 2);
cleanupDb($ctx, $conn);

// 23. Rollback complet la eroare
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$conn->getPdo()->exec(
    "CREATE TRIGGER fail_source_insert BEFORE INSERT ON sources
     BEGIN
       SELECT RAISE(ABORT, 'simulated failure');
     END"
);
$payload = makeValidPayload();
$request = Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload));
$response = $handler->handle($request);
check('23. Erori persistare - 500', $response->getStatus() === 500);
$srcCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM sources")->fetchColumn();
check('23b. Rollback: surse nu au fost create', $srcCount === 0);
$chanCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels")->fetchColumn();
check('23c. Rollback: asocieri nu au fost create', $chanCount === 0);
cleanupDb($ctx, $conn);

// 24. Două surse cu același nume și tvg_id
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payloadA = makeValidPayload([
    'source' => ['key' => 'source-a', 'name' => 'A', 'type' => 'iptv'],
    'channels' => [['source_channel_key' => 'key-1', 'name' => 'Channel Duplicate', 'tvg_id' => 'tvg-1']],
]);
$handler->handle(Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payloadA)));
$payloadB = makeValidPayload([
    'scan_id' => 'scan-b',
    'source' => ['key' => 'source-b', 'name' => 'B', 'type' => 'iptv'],
    'channels' => [['source_channel_key' => 'key-1', 'name' => 'Channel Duplicate', 'tvg_id' => 'tvg-1']],
]);
$handler->handle(Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payloadB)));
$channelCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM channels")->fetchColumn();
$assocCount = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels")->fetchColumn();
check('24. Canale distincte create (fără deduplicare)', $channelCount === 2);
check('24b. Asocieri distincte create', $assocCount === 2);
cleanupDb($ctx, $conn);

// 25. Scanare cu zero canale
$ctx = createTempDb();
$auth = new ScannerAuthenticator($token);
$conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler($auth, $conn);
$payload1 = makeValidPayload(['scan_id' => 'scan-initial', 'channels' => [['source_channel_key' => 'ch-1', 'name' => 'Ch1']]]);
$handler->handle(Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payload1)));
$payloadEmpty = makeValidPayload(['scan_id' => 'scan-empty', 'channels' => []]);
$handler->handle(Request::make('POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $token], json_encode($payloadEmpty)));
$missingSince = $conn->getPdo()->query("SELECT missing_since FROM source_channels WHERE source_channel_key = 'ch-1'")->fetchColumn();
check('25. Toate canalele marcate ca lipsă la scanare goală', $missingSince !== null);
cleanupDb($ctx, $conn);

// 26. PayloadValidator - validări direct
echo "\nPayloadValidator Direct Tests\n";

// Timestamp invalid - 99:99:99
$result = PayloadValidator::validate(json_encode(makeValidPayload(['started_at' => '2024-01-01T99:99:99Z'])));
check('26. Timestamp 99:99:99 invalid', is_string($result) && strpos($result, 'started_at') !== false, $result);

// URL cu port invalid
$result = PayloadValidator::validate(json_encode(makeValidPayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://h:70000/1']]]]])));
check('26b. Port 70000 invalid', is_string($result) && (strpos($result, 'Port') !== false || strpos($result, 'url') !== false), $result);

// Date calendaristică imposibilă
$result = PayloadValidator::validate(json_encode(makeValidPayload(['started_at' => '2024-02-30T10:00:00Z'])));
check('26c. 2024-02-30 invalid', is_string($result) && strpos($result, 'started_at') !== false, $result);

// embed_url prea lung
$longUrl = 'http://example.com/' . str_repeat('a', 1991);
$result = PayloadValidator::validate(json_encode(makeValidPayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'embed_url' => $longUrl]]])));
check('26d. embed_url 2001 caractere = 400', is_string($result) && strpos($result, 'prea lung') !== false, $result);

echo "\nTotal: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
