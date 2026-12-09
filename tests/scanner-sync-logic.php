<?php

declare(strict_types=1);

$baseDir = dirname(__DIR__);
spl_autoload_register(function (string $class) use ($baseDir): void {
    if (strpos($class, 'CentralCatalog\\') !== 0) return;
    $file = $baseDir . '/src/' . str_replace('\\', '/', substr($class, 15)) . '.php';
    if (is_file($file)) require $file;
});

use CentralCatalog\Http\Request;
use CentralCatalog\Security\ScannerAuthenticator;
use CentralCatalog\Security\ScannerSyncHandler;
use CentralCatalog\Security\PayloadValidator;
use CentralCatalog\Database\Connection;

$pass = 0; $fail = 0;
function check(string $name, bool $condition, string $detail = ''): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  [PASS] $name\n"; }
    else { $fail++; echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}

function createTempDb(): array {
    $dir = sys_get_temp_dir() . '/cc-sync-test-' . bin2hex(random_bytes(8));
    mkdir($dir, 0777, true);
    $dbPath = $dir . '/test.sqlite';
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec("
        CREATE TABLE sources (id INTEGER PRIMARY KEY AUTOINCREMENT, source_key TEXT NOT NULL UNIQUE, name TEXT NOT NULL, type TEXT NOT NULL, active INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT);
        CREATE TABLE channels (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, tvg_id TEXT, tvg_name TEXT, group_name TEXT, created_at TEXT, updated_at TEXT);
        CREATE TABLE source_channels (id INTEGER PRIMARY KEY AUTOINCREMENT, source_id INTEGER NOT NULL, channel_id INTEGER NOT NULL, source_channel_key TEXT NOT NULL, embed_url TEXT, last_seen_at TEXT, missing_since TEXT, created_at TEXT, updated_at TEXT, UNIQUE(source_id, source_channel_key));
        CREATE TABLE source_streams (id INTEGER PRIMARY KEY AUTOINCREMENT, source_channel_id INTEGER NOT NULL, url TEXT NOT NULL, referer TEXT, status TEXT NOT NULL, detail TEXT, found_at TEXT, last_check TEXT, last_ok TEXT, created_at TEXT, updated_at TEXT);
        CREATE TABLE scan_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, source_id INTEGER NOT NULL, scan_id TEXT NOT NULL, schema_version INTEGER, scanner_version TEXT, started_at TEXT, finished_at TEXT, received_at TEXT, channel_count INTEGER, stream_count INTEGER, created_at TEXT, UNIQUE(source_id, scan_id));
    ");
    return ['dir' => $dir, 'dbPath' => $dbPath];
}

function cleanupDb(array $ctx, ?Connection $conn = null): void {
    if ($conn !== null) $conn->close();
    if (file_exists($ctx['dbPath'])) @unlink($ctx['dbPath']);
    if (is_dir($ctx['dir'])) @rmdir($ctx['dir']);
}

function makePayload(array $overrides = []): array {
    return array_replace_recursive([
        'schema_version' => 1, 'scan_id' => 's1', 'scanner_version' => '1',
        'source' => ['key' => 'src', 'name' => 'Src', 'type' => 't'],
        'started_at' => '2024-01-01T10:00:00Z', 'finished_at' => '2024-01-01T10:01:00Z',
        'channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://h/1', 'status' => 'ok']]]]
    ], $overrides);
}

echo "Scanner Sync Extended Logic Tests\n";

// 1. Izolare surse la canale lipsă
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);

$p1 = makePayload(['scan_id' => 's1-1', 'source' => ['key' => 's1', 'name' => 'S1', 'type' => 't'], 'channels' => [['source_channel_key' => 'ch-s1', 'name' => 'N1']]]);
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($p1)));

$p2 = makePayload(['scan_id' => 's2-1', 'source' => ['key' => 's2', 'name' => 'S2', 'type' => 't'], 'channels' => [['source_channel_key' => 'ch-s2', 'name' => 'N2']]]);
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($p2)));

$p2_empty = makePayload(['scan_id' => 's2-2', 'source' => ['key' => 's2', 'name' => 'S2', 'type' => 't'], 'channels' => []]);
$handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($p2_empty)));

$stmt1 = $conn->getPdo()->prepare("SELECT missing_since FROM source_channels sc WHERE sc.source_channel_key = ? AND sc.source_id = (SELECT id FROM sources WHERE source_key = 's1')");
$stmt1->execute(['ch-s1']);
$s1_missing = $stmt1->fetchColumn();

$stmt2 = $conn->getPdo()->prepare("SELECT missing_since FROM source_channels sc WHERE sc.source_channel_key = ? AND sc.source_id = (SELECT id FROM sources WHERE source_key = 's2')");
$stmt2->execute(['ch-s2']);
$s2_missing = $stmt2->fetchColumn();

check('1. Izolare marcare lipsă (s1 activ, s2 lipsă)', $s1_missing === null && $s2_missing !== null, "s1=" . var_export($s1_missing, true) . " s2=" . var_export($s2_missing, true));
cleanupDb($ctx, $conn);

// 2. Timestamp invalid - date calendaristice imposibile
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-02-30T10:00:00Z']))));
check('2a. Timestamp invalid (feb 30) = 400', $resp->getStatus() === 400);
cleanupDb($ctx, $conn);

// 2b. Ore/minute/secunde imposibile
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-01-01T25:00:00Z']))));
check('2b. Oră invalidă (25) = 400', $resp->getStatus() === 400);

$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-01-01T10:60:00Z']))));
check('2c. Minute invalide (60) = 400', $resp->getStatus() === 400);

$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-01-01T10:00:99Z']))));
check('2d. Secunde invalide (99) = 400', $resp->getStatus() === 400);
cleanupDb($ctx, $conn);

// 2e. Timestamp fără fus orar (spatit)
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-01-01T10:00:00']))));
check('2e. Timestamp fără fus orar = 400', $resp->getStatus() === 400);

// 2f. Separator spațiu în loc de T
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-01-01 10:00:00Z']))));
check('2f. Separator spațiu în timestamp = 400', $resp->getStatus() === 400);

// 2g. Offset invalid +14:59
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-01-01T10:00:00+14:59']))));
check('2g. Offset invalid +14:59 = 400', $resp->getStatus() === 400);

// 2h. Offset valid +03:00
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload(['started_at' => '2024-01-01T10:00:00+03:00']))));
check('2h. Offset valid +03:00 = 200', $resp->getStatus() === 200, "body=" . $resp->serialize());
cleanupDb($ctx, $conn);

// 3. Duplicate source_channel_key
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makePayload(['channels' => [['source_channel_key' => 'dup', 'name' => 'N1'], ['source_channel_key' => 'dup', 'name' => 'N2']]]);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
check('3. Duplicate source_channel_key = 400', $resp->getStatus() === 400);
cleanupDb($ctx, $conn);

// 4. Rollback la eroare
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$conn->getPdo()->exec("CREATE TRIGGER fail_scan_run BEFORE INSERT ON scan_runs BEGIN SELECT RAISE(ABORT, 'error'); END;");
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode(makePayload())));
$count = (int)$conn->getPdo()->query("SELECT COUNT(*) FROM source_channels")->fetchColumn();
check('4. Rollback: eroare la final = 0 asocieri salvate', $resp->getStatus() === 500 && $count === 0);
cleanupDb($ctx, $conn);

// 5. URL invalid - hostname cu puncte consecutive
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makePayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://..example.com/1', 'status' => 'ok']]]]]);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
check('5. URL cu puncte consecutive = 400', $resp->getStatus() === 400);
cleanupDb($ctx, $conn);

// 6. URL IPv4 invalid
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makePayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://999.999.999.999/1', 'status' => 'ok']]]]]);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
check('6. URL IPv4 invalid (999) = 400', $resp->getStatus() === 400);
cleanupDb($ctx, $conn);

// 6b. URL IPv6 valid
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makePayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://[2001:db8::1]/1', 'status' => 'ok']]]]]);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
check('6b. URL IPv6 valid = 200', $resp->getStatus() === 200, "body=" . $resp->serialize());
cleanupDb($ctx, $conn);

// 6c. URL IPv6 invalid
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makePayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://[gggg::1]/1', 'status' => 'ok']]]]]);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
check('6c. URL IPv6 invalid (gggg) = 400', $resp->getStatus() === 400);
cleanupDb($ctx, $conn);

// 7. Limita embed_url
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
// Lungimea totală a URL-ului trebuie să fie exact 2000 pentru a trece de validare.
// Construim URL-uri care să respecte limita de 2000 de caractere.
$longUrl = 'http://example.com/' . str_repeat('a', 1988); // total 1998 chars, sub limita de 2000
$payload = makePayload(['channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'embed_url' => $longUrl]]]);
$resp = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
check('7a. embed_url sub limita (1998) = 200', $resp->getStatus() === 200, "body=" . $resp->serialize());

$longUrl2 = 'http://example.com/' . str_repeat('a', 1991); // total 2001 chars
$payload2 = makePayload(['scan_id' => 's-embed-long', 'channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'embed_url' => $longUrl2]]]);
$resp2 = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload2)));
check('7b. embed_url peste limita (2001) = 400', $resp2->getStatus() === 400);
cleanupDb($ctx, $conn);

// 8. Idempotency concurentă (secvențială pentru test, real în procese)
$ctx = createTempDb(); $conn = new Connection($ctx['dbPath']);
$handler = new ScannerSyncHandler(new ScannerAuthenticator('t'), $conn);
$payload = makePayload(['scan_id' => 'conc-1']);
$resp1 = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
$resp2 = $handler->handle(Request::make('POST', '/api/sync', [], ['Authorization' => 'Bearer t'], json_encode($payload)));
$data1 = json_decode($resp1->serialize(), true);
$data2 = json_decode($resp2->serialize(), true);
check('8. Idempotency secvențial (primul non-dup, al doilea dup)', ($data1['duplicate'] ?? true) === false && ($data2['duplicate'] ?? false) === true, "d1=" . json_encode($data1) . " d2=" . json_encode($data2));

// 8b. Test concurență real cu două procese (același scan_id)
$conn2 = new Connection($ctx['dbPath']);
$payloadProc = makePayload(['scan_id' => 'conc-real']);
$script = "
require '" . $baseDir . "/src/Database/Connection.php';
require '" . $baseDir . "/src/Security/SyncProcessor.php';
\$json = " . var_export(json_encode($payloadProc), true) . ";
\$data = json_decode(\$json, true);
\$connection = new \\CentralCatalog\\Database\\Connection('" . $ctx['dbPath'] . "');
\$processor = new \\CentralCatalog\\Security\\SyncProcessor(\$connection);
try {
    \$result = \$processor->process(\$data);
    echo json_encode(\$result);
} catch (\\Throwable \$e) {
    echo json_encode(['error' => \$e->getMessage()]);
}
";
$procs = [];
$pipesOut = [];
$pipesErr = [];
for ($i = 0; $i < 2; $i++) {
    $pipes = [];
    $proc = proc_open([PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null);
    $procs[] = $proc;
    $pipesOut[] = $pipes[1];
    $pipesErr[] = $pipes[2];
}
$results = [];
for ($i = 0; $i < 2; $i++) {
    $out = stream_get_contents($pipesOut[$i]);
    fclose($pipesOut[$i]);
    fclose($pipesErr[$i]);
    $results[] = json_decode($out, true);
    if (is_resource($procs[$i])) {
        proc_terminate($procs[$i]);
        proc_close($procs[$i]);
    }
}
$dupCount = 0;
$errCount = 0;
foreach ($results as $r) {
    if (is_array($r) && isset($r['duplicate'])) {
        if ($r['duplicate'] === true) $dupCount++;
    }
    if (is_array($r) && isset($r['error'])) $errCount++;
}
check('8b. Idempotency concurentă (un non-dup, un dup)', $dupCount === 1 && $errCount === 0, "results=" . json_encode($results));
cleanupDb($ctx, $conn);
$conn2->close();

// 9. Test PayloadValidator - timestampuri
echo "\nPayloadValidator Timestamp Tests\n";
$base = makePayload();

// 9a. UTC cu Z valid
$ok = PayloadValidator::validate(json_encode(array_merge($base, ['scan_id' => 'ts-utc', 'started_at' => '2024-01-01T10:00:00Z'])));
check('9a. UTC cu Z valid = array', is_array($ok), is_string($ok) ? $ok : '');

// 9b. Offset valid +03:00
$ok = PayloadValidator::validate(json_encode(array_merge($base, ['scan_id' => 'ts-off', 'started_at' => '2024-01-01T10:00:00+03:00'])));
check('9b. Offset valid +03:00 = array', is_array($ok), is_string($ok) ? $ok : '');

// 9c. Fără fus orar
$bad = PayloadValidator::validate(json_encode(array_merge($base, ['scan_id' => 'ts-nofuz', 'started_at' => '2024-01-01T10:00:00'])));
check('9c. Fără fus orar = string', is_string($bad) && strpos($bad, 'started_at') !== false, $bad);

// 9d. Separator spațiu
$bad = PayloadValidator::validate(json_encode(array_merge($base, ['scan_id' => 'ts-sp', 'started_at' => '2024-01-01 10:00:00Z'])));
check('9d. Separator spațiu = string', is_string($bad) && strpos($bad, 'started_at') !== false, $bad);

// 9e. 99:99:99
$bad = PayloadValidator::validate(json_encode(array_merge($base, ['scan_id' => 'ts-bad', 'started_at' => '2024-01-01T99:99:99Z'])));
check('9e. 99:99:99 = string', is_string($bad) && strpos($bad, 'started_at') !== false, $bad);

// 9f. +14:59
$bad = PayloadValidator::validate(json_encode(array_merge($base, ['scan_id' => 'ts-off14', 'started_at' => '2024-01-01T10:00:00+14:59'])));
check('9f. +14:59 = string', is_string($bad) && strpos($bad, 'started_at') !== false, $bad);

// 9g. Date imposibilă
$bad = PayloadValidator::validate(json_encode(array_merge($base, ['scan_id' => 'ts-date', 'started_at' => '2024-02-30T10:00:00Z'])));
check('9g. Date imposibilă = string', is_string($bad) && strpos($bad, 'started_at') !== false, $bad);

echo "\nTotal: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
