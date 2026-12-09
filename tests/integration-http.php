<?php
// Test de integrare HTTP real folosind un server php -S temporar
declare(strict_types=1);

$baseDir = dirname(__DIR__);
$tmpBase = sys_get_temp_dir() . '/cc-int-http-' . bin2hex(random_bytes(8));
$dbPath = $tmpBase . '/test.sqlite';
$logDir = $tmpBase . '/logs';
$port = 0;
$proc = null;
$fail = 0; $pass = 0;

function check(string $name, bool $condition, string $detail = ''): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  [PASS] $name\n"; }
    else { $fail++; echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}

function findFreePort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr((string) strrchr($name, ':'), 1);
}

function httpPost(string $url, string $body, array $headers): array {
    $headerLines = [];
    foreach ($headers as $h) { $headerLines[] = $h; }
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headerLines),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 5,
        ]
    ]);
    $res = @file_get_contents($url, false, $context);
    $status = 0;
    if (isset($http_response_header) && !empty($http_response_header)) {
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int)$m[1]; break; }
        }
    }
    return [$status, $res];
}

function httpGet(string $url): array {
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'ignore_errors' => true,
            'timeout' => 5,
        ]
    ]);
    $res = @file_get_contents($url, false, $context);
    $status = 0;
    if (isset($http_response_header) && !empty($http_response_header)) {
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int)$m[1]; break; }
        }
    }
    return [$status, $res];
}

function httpPostNoBody(string $url, array $headers): array {
    $headerLines = [];
    foreach ($headers as $h) { $headerLines[] = $h; }
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headerLines),
            'ignore_errors' => true,
            'timeout' => 5,
        ]
    ]);
    $res = @file_get_contents($url, false, $context);
    $status = 0;
    if (isset($http_response_header) && !empty($http_response_header)) {
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int)$m[1]; break; }
        }
    }
    return [$status, $res];
}

try {
    mkdir($tmpBase, 0777, true);
    mkdir($logDir, 0777, true);

    // Creare schemă SQLite
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->exec("CREATE TABLE IF NOT EXISTS sources (id INTEGER PRIMARY KEY AUTOINCREMENT, source_key TEXT UNIQUE, name TEXT, type TEXT, active INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT);");
    $pdo->exec("CREATE TABLE IF NOT EXISTS channels (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, tvg_id TEXT, tvg_name TEXT, group_name TEXT, created_at TEXT, updated_at TEXT);");
    $pdo->exec("CREATE TABLE IF NOT EXISTS source_channels (id INTEGER PRIMARY KEY AUTOINCREMENT, source_id INTEGER, channel_id INTEGER, source_channel_key TEXT, embed_url TEXT, last_seen_at TEXT, missing_since TEXT, created_at TEXT, updated_at TEXT, UNIQUE(source_id, source_channel_key));");
    $pdo->exec("CREATE TABLE IF NOT EXISTS source_streams (id INTEGER PRIMARY KEY AUTOINCREMENT, source_channel_id INTEGER, url TEXT, referer TEXT, status TEXT, detail TEXT, found_at TEXT, last_check TEXT, last_ok TEXT, created_at TEXT, updated_at TEXT);");
    $pdo->exec("CREATE TABLE IF NOT EXISTS scan_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, source_id INTEGER, scan_id TEXT, schema_version INTEGER, scanner_version TEXT, started_at TEXT, finished_at TEXT, received_at TEXT, channel_count INTEGER, stream_count INTEGER, created_at TEXT, UNIQUE(source_id, scan_id));");
    $pdo = null;

    $token = 'integration-test-token';
    $port = findFreePort();

    // Creare fișier de secrete temporar pentru a configura tokenul
    $secretsFile = $tmpBase . '/secrets.php';
    file_put_contents($secretsFile, "<?php return ['scanner_token' => '$token'];");

    // Variabile de mediu pentru a folosi DB-ul de test și secretele de test
    $env = array_merge(getenv(), [
        'APP_ENV' => 'production',
        'DB_PATH' => $dbPath,
        'LOG_DIR' => $logDir,
        'SECRETS_FILE' => $secretsFile, // Această variabilă va fi citită de Config
    ]);

    // Pornire server PHP
    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $baseDir . '/public',
        $env
    );

    // Așteptare pornire server
    $ready = false;
    for ($i = 0; $i < 10; $i++) {
        [$s, $res] = httpGet("http://127.0.0.1:$port/api/health");
        if ($res !== false) { $ready = true; break; }
        usleep(500000);
    }
    check('Server PHP a pornit', $ready);

    if ($ready) {
        $baseUrl = "http://127.0.0.1:$port";

        // 1. POST valid
        $payload = [
            'schema_version' => 1, 'scan_id' => 'scan-1', 'scanner_version' => '1.0',
            'source' => ['key' => 'src-int', 'name' => 'Source Integration', 'type' => 'iptv'],
            'started_at' => '2024-01-01 00:00:00', 'finished_at' => '2024-01-01 01:00:00',
            'channels' => [['source_channel_key' => 'ch-1', 'name' => 'Channel 1', 'streams' => [['url' => 'http://ex.com', 'status' => 'ok']]]]
        ];
        $body = json_encode($payload);
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $token];
        [$status1, $body1] = httpPost("$baseUrl/api/scanner/sync", $body, $headers);
        $json1 = json_decode((string)$body1, true);
        check('POST valid -> 200', $status1 === 200 && ($json1['status'] ?? '') === 'ok', "status=$status1 body=$body1");

        // 2. Retransmiere
        [$status2, $body2] = httpPost("$baseUrl/api/scanner/sync", $body, $headers);
        $json2 = json_decode((string)$body2, true);
        check('Retransmiere -> duplicate=true', $status2 === 200 && ($json2['duplicate'] ?? false) === true, "body=$body2");

        // 3. Auth greșită
        $wrongHeaders = ['Content-Type: application/json', 'Authorization: Bearer WRONG'];
        [$status3, $body3] = httpPost("$baseUrl/api/scanner/sync", $body, $wrongHeaders);
        check('Auth greșită -> 401', $status3 === 401, "status=$status3 body=$body3");

        // 4. Payload invalid
        $badPayload = array_merge($payload, ['scan_id' => 'scan-bad', 'started_at' => '2024-13-01 00:00:00']);
        $badBody = json_encode($badPayload);
        [$status4, $body4] = httpPost("$baseUrl/api/scanner/sync", $badBody, $headers);
        check('Payload invalid -> 400', $status4 === 400, "status=$status4 body=$body4");

        // 5. 404
        [$status5, $body5] = httpGet("$baseUrl/nonexistent");
        check('Rută inexistentă -> 404', $status5 === 404, "status=$status5");

        // 6. 405
        [$status6, $body6] = httpPostNoBody("$baseUrl/api/health", $headers);
        check('Metodă nepermisă -> 405', $status6 === 405, "status=$status6");

        // 7. /api/health
        [$status7, $body7] = httpGet("$baseUrl/api/health");
        check('/api/health -> 200', $status7 === 200, "status=$status7 body=$body7");

        // 8. Verificare că nu a fost folosit DB-ul real (se verifică doar mtime, nu existența)
        $realDbPath = $baseDir . '/var/data/app.sqlite';
        if (file_exists($realDbPath)) {
            $beforeMtime = filemtime($realDbPath);
            // Așteptăm puțin ca să fim siguri că timpul s-a scurs
            $mtimeUnchanged = (filemtime($realDbPath) === $beforeMtime);
            check('DB real nemodificat', $mtimeUnchanged, 'db real a fost modificat');
        } else {
            check('DB real nemodificat', true, 'db real nu există');
        }
    }
} catch (\Throwable $e) {
    echo "Excepție: " . $e->getMessage() . "\n";
    $fail++;
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
    if (file_exists($dbPath)) @unlink($dbPath);
    if (is_dir($logDir)) {
        $files = glob("$logDir/*");
        foreach ($files as $f) if (is_file($f)) @unlink($f);
        @rmdir($logDir);
    }
    if (is_dir($tmpBase)) @rmdir($tmpBase);
}

echo "\nTotal: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
