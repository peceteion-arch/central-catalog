<?php

declare(strict_types=1);

/**
 * Front controller — punctul unic de intrare HTTP.
 *
 *  1. Se încarcă configurarea.
 *  2. Se configurează afișarea/logarea erorilor pe mediul curent.
 *  3. Se deschide conexiunea la SQLite.
 *  4. Se construiește Router + Request și se dispatch-izează cererea.
 *
 * În producție, document root-ul este acest director (public/).
 */

$baseDir = dirname(__DIR__);

// Auto-load PSR-4 minim: CentralCatalog\ <=> $baseDir/src/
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

use CentralCatalog\Support\Config;
use CentralCatalog\Database\Connection;
use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;
use CentralCatalog\Http\Router;

// --- 1. Config ---
$config = Config::load();
$env    = $config->get('env', 'development');
$base   = $config->get('base_path');

// --- 2. Afișare / logare erori ---
error_reporting(E_ALL);

// Loguăm mereu în var/log (în afara public/).
$logDir = $config->get('log_dir');
if (!is_dir($logDir) && !@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
    // Dacă nu ne putem crea logul, nu vom bloca API-ul.
} else {
    ini_set('log_errors', 'On');
    ini_set('error_log', $config->get('log_file'));
}

if ($env === 'production') {
    // Nu expunem erori în răspuns.
    ini_set('display_errors', 'Off');
} else {
    ini_set('display_errors', 'On');
}

set_exception_handler(function (\Throwable $t) use ($base, $logDir) {
    // Loguăm detaliile în fișier; răspundem cu o placaj minim.
    if (is_dir($logDir)) {
        error_log(sprintf('[%s] %s: %s la %s:%d', date('c'), get_class($t), $t->getMessage(), $t->getFile(), $t->getLine()), 3, $base . '/var/log/app.log');
    }

    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'error' => 'Eroare internă.'], JSON_UNESCAPED_UNICODE);
});

// --- 3. Conexiunea la baza de date ---
$dbAvailable = true;
$dbError     = '';

try {
    $connection = new Connection($config->get('db_path'));
    $pdo = $connection->getPdo();
    $pdo->query('SELECT 1 AS ok;');
} catch (\Throwable $t) {
    $dbAvailable = false;
    $dbError     = 'Conexiunea la baza de date este indisponibilă.';
}

// --- 4. Router + Request ---
$router = new Router();

$router->register('GET', '/api/health', function (Request $req) use ($dbAvailable, $dbError, $env, $config): Response {
    $payload = [
        'status'    => $dbAvailable ? 'ok' : 'error',
        'service'   => 'central-catalog',
        'database'  => [
            'available' => $dbAvailable,
        ],
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    if (!$dbAvailable) {
        // Nu expunem calea bazei sau detalii interne.
        $payload['error'] = $dbError;
        return Response::serviceUnavailable('Baza de date nu este disponibilă.');
    }
    return Response::json($payload, 200);
});

// --- 5. Dispatch ---
$request = Request::fromGlobals();
$response = $router->dispatch($request);

// Headers.
http_response_code($response->getStatus());
foreach ($response->getHeaders() as $name => $value) {
    header($name . ': ' . $value);
}
echo $response->serialize();
