<?php

declare(strict_types=1);

/**
 * Test HTTP 500 — exercită handlerul REAL (CentralCatalog\Http\ExceptionHandler)
 * printr-un server HTTP real (php -S) cu fixture-ul tests/fixtures/http500.php.
 *
 *     E:\RUN\php80\php.exe tests\test-500.php
 */

$baseDir = dirname(__DIR__);
$fixture = $baseDir . '/tests/fixtures/http500.php';

$failures = 0;
$proc    = null;
$tmpBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cc-test500-' . getmypid();
$logDir  = $tmpBase . DIRECTORY_SEPARATOR . 'logs';
$logFile = $logDir . DIRECTORY_SEPARATOR . 'app.log';
$srvOut  = $tmpBase . DIRECTORY_SEPARATOR . 'server.out';

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    if ($ok) {
        echo "  [PASS] $name\n";
    } else {
        $failures++;
        echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n";
    }
}

function remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                remove_tree($path . DIRECTORY_SEPARATOR . $e);
            }
        }
        @rmdir($path);
    }
}

function free_port(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($s === false) {
        throw new RuntimeException("Nu pot obține un port liber: $errstr");
    }
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return (int) substr((string) strrchr($name, ':'), 1);
}

try {
    mkdir($tmpBase, 0775, true);

    // 0. Handlerul real trebuie să fie cel înregistrat de aplicație.
    $index = (string) file_get_contents($baseDir . '/public/index.php');
    check('index.php-inregistreaza-ExceptionHandler',
        strpos($index, "set_exception_handler([ExceptionHandler::class, 'handle'])") !== false);
    $fx = (string) file_get_contents($fixture);
    check('fixture-nu-copiaza-handlerul',
        strpos($fx, 'http_response_code') === false && strpos($fx, 'new Response') === false);

    // 1. Pornește serverul HTTP cu fixture-ul.
    $port = free_port();
    $env = array_merge(getenv(), [
        'APP_ENV' => 'production',
        'LOG_DIR' => $logDir,
        'DB_PATH' => $tmpBase . DIRECTORY_SEPARATOR . 'test.sqlite',
    ]);
    $spec = [0 => ['pipe', 'r'], 1 => ['file', $srvOut, 'w'], 2 => ['file', $srvOut, 'a']];
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $fixture], $spec, $pipes, $baseDir, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Serverul PHP nu a putut fi pornit.');
    }

    // 2. Cerere reală.
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 5]]);
    $body = false;
    $respHeaders = [];
    for ($i = 0; $i < 30; $i++) {
        $http_response_header = null;
        $body = @file_get_contents("http://127.0.0.1:$port/anything", false, $ctx);
        if ($body !== false && !empty($http_response_header)) {
            $respHeaders = $http_response_header;
            break;
        }
        usleep(200000);
    }
    check('server-a-raspuns', $body !== false && $respHeaders !== [], 'fără răspuns de la server');

    if ($body !== false && $respHeaders !== []) {
        $status = 0;
        $h = [];
        foreach ($respHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            } elseif (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
        }

        check('http-status-500', $status === 500, 'status=' . $status);
        check('header-content-type-json',
            ($h['content-type'] ?? '') === 'application/json; charset=utf-8', $h['content-type'] ?? 'lipsește');
        check('header-nosniff', ($h['x-content-type-options'] ?? '') === 'nosniff');
        check('header-no-referrer', ($h['referrer-policy'] ?? '') === 'no-referrer');
        check('header-x-frame-deny', ($h['x-frame-options'] ?? '') === 'DENY');

        $json = json_decode($body, true);
        check('json-valid', is_array($json) && json_last_error() === JSON_ERROR_NONE, 'body=' . $body);
        check('json-status-error', is_array($json) && ($json['status'] ?? null) === 'error');
        check('json-mesaj-generic', is_array($json) && ($json['error'] ?? null) === 'Eroare internă.');
        check('json-doar-cheile-asteptate', is_array($json) && array_keys($json) === ['status', 'error']);

        // Absența detaliilor interne.
        $needles = [
            'SECRET-INTERNAL-DETAIL', 'RuntimeException', 'Stack trace', '#0', 'Exception',
            '.php', '.sqlite', 'C:\\', 'C:\\\\', '/srv/private', $baseDir, 'http500',
        ];
        $found = [];
        foreach ($needles as $n) {
            if ($n !== '' && stripos($body, $n) !== false) {
                $found[] = $n;
            }
        }
        check('fara-stack-trace-cai-detalii', $found === [], 'găsit: ' . implode(' | ', $found));

        // Dovedește că handlerul real a rulat: detaliile sunt în log, nu în răspuns.
        $logged = is_file($logFile) ? (string) file_get_contents($logFile) : '';
        check('handler-real-a-logat-detaliile',
            strpos($logged, 'RuntimeException') !== false && strpos($logged, 'SECRET-INTERNAL-DETAIL') !== false,
            'log=' . ($logged === '' ? 'gol/inexistent' : 'fără detalii')
        );
    }
} catch (\Throwable $e) {
    $failures++;
    echo '  [FAIL] excepție în test - ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    remove_tree($tmpBase);
}

echo "\n" . ($failures === 0 ? 'Toate testele HTTP 500 au trecut.' : "Teste HTTP 500 eșuate: $failures") . "\n";
exit($failures === 0 ? 0 : 1);
