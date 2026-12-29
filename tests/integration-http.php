<?php
// Test de integrare HTTP real folosind server php -S cu public/index.php ca router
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
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/002-resolver-columns.sql'));
    $pdo->exec(file_get_contents(dirname(__DIR__) . '/database/migrations/003-source-channel-identity.sql'));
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
        'SECRETS_FILE' => $secretsFile,
    ]);

    // Pornire server PHP cu public/index.php ca router script
    $routerScript = $baseDir . '/public/index.php';
    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerScript],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $baseDir . '/public',
        $env
    );

    // Așteptare pornire server
    $ready = false;
    for ($i = 0; $i < 15; $i++) {
        [$s, $res] = httpGet("http://127.0.0.1:$port/api/health");
        if ($res !== false) { $ready = true; break; }
        usleep(500000);
    }
    check('Server PHP a pornit cu public/index.php', $ready, "health=" . ($res !== false ? "ok" : "fail"));

    if ($ready) {
        $baseUrl = "http://127.0.0.1:$port";

        // 1. POST valid
        $payload = [
            'schema_version' => 1, 'scan_id' => 'scan-1', 'scanner_version' => '1.0',
            'source' => ['key' => 'src-int', 'name' => 'Source Integration', 'type' => 'iptv'],
            'started_at' => '2024-01-01T00:00:00Z', 'finished_at' => '2024-01-01T01:00:00Z',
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

        // 3. Auth absentă
        $noAuthHeaders = ['Content-Type: application/json'];
        [$status3a, $body3a] = httpPost("$baseUrl/api/scanner/sync", $body, $noAuthHeaders);
        check('Auth absentă -> 401', $status3a === 401, "status=$status3a body=$body3a");

        // 4. Auth greșită
        $wrongHeaders = ['Content-Type: application/json', 'Authorization: Bearer WRONG'];
        [$status3b, $body3b] = httpPost("$baseUrl/api/scanner/sync", $body, $wrongHeaders);
        check('Auth greșită -> 401', $status3b === 401, "status=$status3b body=$body3b");

        // 5. Payload invalid (date calendaristică imposibilă)
        $badPayload = array_merge($payload, ['scan_id' => 'scan-bad', 'started_at' => '2024-02-30T00:00:00Z']);
        $badBody = json_encode($badPayload);
        [$status4, $body4] = httpPost("$baseUrl/api/scanner/sync", $badBody, $headers);
        check('Payload invalid -> 400', $status4 === 400, "status=$status4 body=$body4");

        // 6. 404
        [$status5, $body5] = httpGet("$baseUrl/nonexistent");
        check('Rută inexistentă -> 404', $status5 === 404, "status=$status5");

        // 7. 405
        [$status6, $body6] = httpPostNoBody("$baseUrl/api/health", $headers);
        check('Metodă nepermisă -> 405', $status6 === 405, "status=$status6");

        // 8. /api/health
        [$status7, $body7] = httpGet("$baseUrl/api/health");
        check('/api/health -> 200', $status7 === 200, "status=$status7 body=$body7");

        // 9. Body gol
        [$status8, $body8] = httpPostNoBody("$baseUrl/api/scanner/sync", $headers);
        check('Body gol -> 400', $status8 === 400, "status=$status8 body=$body8");

        // 10. Body depășește limita de 2 MB -> 413
        $maxBodySize = 2 * 1024 * 1024;
        // Construim un body care depășește limita de 2 MB.
        // Verificăm că scan_id-ul nu a fost persistat.
        $oversizedPayload = [
            'schema_version' => 1, 'scan_id' => 'scan-oversized', 'scanner_version' => '1.0',
            'source' => ['key' => 'src-int', 'name' => 'Source Integration', 'type' => 'iptv'],
            'started_at' => '2024-01-01T00:00:00Z', 'finished_at' => '2024-01-01T01:00:00Z',
            'channels' => ['large_field_' . str_repeat('x', $maxBodySize)]
        ];
        $oversizedBody = str_pad(json_encode($oversizedPayload), $maxBodySize + 100, ' ');
        [$status9, $body9] = httpPost("$baseUrl/api/scanner/sync", $oversizedBody, $headers);
        check('Body depasita 2MB -> 413', $status9 === 413, "status=$status9");
        // Verificăm că scan_id-ul nu a fost persistat.
        $scanOversizedCount = (int)(new PDO('sqlite:' . $dbPath))->query(
            "SELECT COUNT(*) FROM scan_runs WHERE scan_id = 'scan-oversized'"
        )->fetchColumn();
        check('scan_id respins nu a fost persistat', $scanOversizedCount === 0, "count=$scanOversizedCount");

        // 11. Body valid de exact 2 MB -> 200, duplicate=false, scan_run persistat
        // Construim un payload valid care are exact maxBodySize octeti.
        $basePayload = [
            'schema_version' => 1, 'scan_id' => 'scan-exact', 'scanner_version' => '1.0',
            'source' => ['key' => 'src-int', 'name' => 'Source Integration', 'type' => 'iptv'],
            'started_at' => '2024-01-01T00:00:00Z', 'finished_at' => '2024-01-01T01:00:00Z',
            'channels' => []
        ];
        $jsonBase = json_encode($basePayload);
        $diff = $maxBodySize - strlen($jsonBase);
        // Adăugăm padding în JSON pentru a ajunge exact la limita de 2 MB.
        // Adăugăm un câmp 'meta' cu padding ca JSON-ul să rămână valid.
        $exactPayload = array_merge($basePayload, ['meta' => str_repeat(' ', $diff - 10)]);
        $exactBody = json_encode($exactPayload);
        // Ajustăm padding-ul ca lungimea finală să fie exact maxBodySize.
        $padLen = $maxBodySize - strlen($exactBody);
        if ($padLen > 0) {
            // Înlocuim padding-ul cu spațiu de lungime corectă
            $exactPayload['meta'] = str_repeat(' ', $padLen);
            $exactBody = json_encode($exactPayload);
        }
        $bodyLen = strlen($exactBody);
        [$status10, $body10] = httpPost("$baseUrl/api/scanner/sync", $exactBody, $headers);
        $json10 = json_decode((string)$body10, true);
        check('Body exact 2MB -> 200', $status10 === 200, "status=$status10 body_len=$bodyLen");
        check('Body exact 2MB -> duplicate=false', ($json10['duplicate'] ?? null) === false, "body=$body10");
        // Verificăm că scan_id-ul a fost persistat.
        $scanExactCount = (int)(new PDO('sqlite:' . $dbPath))->query(
            "SELECT COUNT(*) FROM scan_runs WHERE scan_id = 'scan-exact'"
        )->fetchColumn();
        check('scan_id exact a fost persistat', $scanExactCount === 1, "count=$scanExactCount");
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
