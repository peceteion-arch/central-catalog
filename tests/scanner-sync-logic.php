<?php

declare(strict_types=1);

$baseDir = dirname(__DIR__);
spl_autoload_register(function (string $class) use ($baseDir): void {
    if (strpos($class, 'CentralCatalog\\') !== 0) return;
    $file = $baseDir . '/src/' . str_replace('\\', '/', substr($class, 15)) . '.php';
    if (is_file($file)) require $file;
});

use CentralCatalog\Database\Connection;
use CentralCatalog\Security\SyncProcessor;
use CentralCatalog\Security\PayloadValidator;

$pass = 0; $fail = 0;
function check(string $name, bool $condition, string $detail = ''): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  [PASS] $name\n"; }
    else { $fail++; echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}

function createTempDb(): array {
    $dir = sys_get_temp_dir() . '/cc-sync-logic-' . bin2hex(random_bytes(8));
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
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/002-resolver-columns.sql'));
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/003-source-channel-identity.sql'));
    return ['dir' => $dir, 'dbPath' => $dbPath];
}

function cleanupDb(array $ctx): void {
    if (file_exists($ctx['dbPath'])) @unlink($ctx['dbPath']);
    if (is_dir($ctx['dir'])) {
        $files = glob($ctx['dir'] . '/*');
        foreach ($files as $f) @unlink($f);
        @rmdir($ctx['dir']);
    }
}

function makePayload(array $overrides = []): array {
    return array_replace_recursive([
        'schema_version' => 1, 'scan_id' => 's1', 'scanner_version' => '1',
        'source' => ['key' => 'src', 'name' => 'Src', 'type' => 't'],
        'started_at' => '2024-01-01T10:00:00Z', 'finished_at' => '2024-01-01T10:01:00Z',
        'channels' => [['source_channel_key' => 'c1', 'name' => 'N1', 'streams' => [['url' => 'http://h/1', 'status' => 'ok']]]]
    ], $overrides);
}

echo "Scanner Sync Deterministic Concurrency Tests\n";

// Scenariul A: Același scan (concurență pe același ID)
echo "A. Același scan (concurență pe același ID)\n";
$ctxA = createTempDb();
$payloadA = makePayload(['scan_id' => 'conc-A']);

$scriptA = "<?php
require '" . $baseDir . "/src/Database/Connection.php';
require '" . $baseDir . "/src/Security/SyncProcessor.php';
use CentralCatalog\\Database\\Connection;
use CentralCatalog\\Security\\SyncProcessor;
\$conn = new Connection('" . $ctxA['dbPath'] . "');
\$proc = new SyncProcessor(\$conn);
try {
    \$res = \$proc->process(json_decode(" . var_export(json_encode($payloadA), true) . ", true));
    echo json_encode(\$res);
} catch (\\Throwable \$e) {
    echo json_encode(['error' => \$e->getMessage()]);
}
";

$scriptFileA = $ctxA['dir'] . '/test_proc_A.php';
file_put_contents($scriptFileA, $scriptA);

$pipes1 = []; $pipes2 = [];
$p1 = proc_open([PHP_BINARY, $scriptFileA], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
$p2 = proc_open([PHP_BINARY, $scriptFileA], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);

$out1 = stream_get_contents($pipes1[1]); fclose($pipes1[1]); fclose($pipes1[2]);
$out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]);
proc_close($p1); proc_close($p2);

$res1 = json_decode($out1, true);
$res2 = json_decode($out2, true);

$okCount = 0; $dupCount = 0; $errCount = 0;
foreach([$res1, $res2] as $r) {
    if (isset($r['error'])) $errCount++;
    elseif (isset($r['duplicate'])) {
        if ($r['duplicate'] === false) $okCount++;
        elseif ($r['duplicate'] === true) $dupCount++;
    }
}
check('A. Un proces ok, unul duplicate, fără erori', $okCount === 1 && $dupCount === 1 && $errCount === 0, "r1=" . json_encode($res1) . " r2=" . json_encode($res2));
$scanRunsCount = (int)(new PDO('sqlite:' . $ctxA['dbPath']))->query("SELECT COUNT(*) FROM scan_runs WHERE scan_id = 'conc-A'")->fetchColumn();
check('A. O singură înregistrare scan_runs', $scanRunsCount === 1);
cleanupDb($ctxA);

// Scenariul B: Scanări diferite
echo "\nB. Scanări diferite (așteptare pe busy timeout)\n";
$ctxB = createTempDb();
// Proces B va încerca să insereze. Procesul curent (test) va bloca baza exclusiv.
$pdoB = new PDO('sqlite:' . $ctxB['dbPath']);
$pdoB->exec("PRAGMA busy_timeout = 10000;");
$pdoB->exec("BEGIN EXCLUSIVE");
$pdoB->exec("INSERT INTO sources (source_key, name, type) VALUES ('s1', 'N1', 't')");
$pdoB->exec("INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, received_at, channel_count, stream_count) VALUES (1, 'pre-existent', 1, '1', '2024-01-01 10:00:00', '2024-01-01 10:00:00', 0, 0)");

$payloadB = makePayload(['scan_id' => 'conc-B', 'source' => ['key' => 's1', 'name' => 'N1', 'type' => 't']]);
$scriptB = "<?php
require '" . $baseDir . "/src/Database/Connection.php';
require '" . $baseDir . "/src/Security/SyncProcessor.php';
use CentralCatalog\\Database\\Connection;
use CentralCatalog\\Security\\SyncProcessor;
\$conn = new Connection('" . $ctxB['dbPath'] . "');
\$proc = new SyncProcessor(\$conn);
try {
    \$res = \$proc->process(json_decode(" . var_export(json_encode($payloadB), true) . ", true));
    echo json_encode(\$res);
} catch (\\Throwable \$e) {
    echo json_encode(['error' => \$e->getMessage()]);
}
";
$scriptFileB = $ctxB['dir'] . '/test_proc_B.php';
file_put_contents($scriptFileB, $scriptB);

$pipesB = [];
$pB = proc_open([PHP_BINARY, $scriptFileB], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB);

usleep(500000);
$pdoB->exec("COMMIT");

$outB = stream_get_contents($pipesB[1]); fclose($pipesB[1]); fclose($pipesB[2]);
proc_close($pB);

$resB = json_decode($outB, true);
check('B. Procesat normal după așteptare', ($resB['duplicate'] ?? null) === false && !isset($resB['error']), "res=" . json_encode($resB));
$scanRunsCountB = (int)(new PDO('sqlite:' . $ctxB['dbPath']))->query("SELECT COUNT(*) FROM scan_runs")->fetchColumn();
check('B. Două înregistrări scan_runs', $scanRunsCountB === 2, "count=$scanRunsCountB");
cleanupDb($ctxB);

echo "\nTotal: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
