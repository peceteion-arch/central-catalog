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

use CentralCatalog\Auth\RegistrationHandler;
use CentralCatalog\Catalog\PlaylistHandler;
use CentralCatalog\Catalog\ResolveHandler;
use CentralCatalog\Catalog\StreamResolver;
use CentralCatalog\Catalog\WantedHandler;
use CentralCatalog\Support\Config;
use CentralCatalog\Support\Logger;
use CentralCatalog\Database\Connection;
use CentralCatalog\Http\ExceptionHandler;
use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;
use CentralCatalog\Http\Router;
use CentralCatalog\Security\ScannerAuthenticator;
use CentralCatalog\Security\ScannerSyncHandler;

// --- 1. Config ---
$config = Config::load();
$env    = $config->get('env', 'development');
$base   = $config->get('base_path');

// --- 2. Afișare / logare erori ---
error_reporting(E_ALL);

// Loguăm în fișierul configurat.
Logger::configure($config->get('log_file'));

if ($env === 'production') {
    ini_set('display_errors', 'Off');
} else {
    ini_set('display_errors', 'On');
}

set_exception_handler([ExceptionHandler::class, 'handle']);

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

// Rută POST /api/scanner/sync — sincronizare scanner.
$router->register('POST', '/api/scanner/sync', function (Request $req) use ($dbAvailable, $config, $env): Response {
    if (!$dbAvailable) {
        return Response::serviceUnavailable('Baza de date nu este disponibilă.');
    }

    // Construiește obiectele necesare.
    $connection = new Connection($config->get('db_path'));
    $scannerToken = $config->get('scanner_token');
    $authenticator = new ScannerAuthenticator($scannerToken);
    $handler = new ScannerSyncHandler($authenticator, $connection);

    return $handler->handle($req);
});

// Rută GET /api/scanner/wanted — canalele cerute care trebuie reîmprospătate de scanner.
$router->register('GET', '/api/scanner/wanted', function (Request $req) use ($dbAvailable, $config): Response {
    if (!$dbAvailable) {
        return Response::serviceUnavailable('Baza de date nu este disponibilă.');
    }

    $connection = new Connection($config->get('db_path'));
    $authenticator = new ScannerAuthenticator($config->get('scanner_token'));

    return (new WantedHandler($authenticator, $connection))->handle($req);
});

// Playlist master: GET /playlist.m3u?key=<playlist_key>[&source=..][&all=1]
$router->register('GET', '/playlist.m3u', function (Request $req) use ($dbAvailable, $config): Response {
    if (!$dbAvailable) {
        return Response::serviceUnavailable('Baza de date nu este disponibilă.');
    }

    $connection = new Connection($config->get('db_path'));

    return (new PlaylistHandler($connection, $config->get('playlist_key'), $config->get('public_base_url')))->handle($req);
});

// Link stabil per canal: /iptv/<public_id>.m3u8 -> 302 spre streamul curent.
// HEAD este acceptat deoarece unele playere îl trimit înaintea GET-ului.
$resolveRoute = function (Request $req, array $matches) use ($dbAvailable, $config): Response {
    if (!$dbAvailable) {
        return Response::serviceUnavailable('Baza de date nu este disponibilă.');
    }

    $handler = new ResolveHandler(new StreamResolver(new Connection($config->get('db_path'))));

    return $handler->handle($req, $matches);
};
$router->registerPattern('GET', '#^/iptv/([a-f0-9]{16})\.m3u8$#', $resolveRoute);
$router->registerPattern('HEAD', '#^/iptv/([a-f0-9]{16})\.m3u8$#', $resolveRoute);

// Creare cont doar cu invitație: GET/POST /register.
$registerRoute = function (Request $req) use ($dbAvailable, $config, $env): Response {
    if (!$dbAvailable) {
        return Response::serviceUnavailable('Baza de date nu este disponibilă.');
    }

    $secure = !in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['', 'off'], true)
        || strtolower((string)$req->getHeader('X-Forwarded-Proto')) === 'https';

    return (new RegistrationHandler(
        new Connection($config->get('db_path')),
        (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        $secure,
        $env === 'production'
    ))->handle($req);
};
$router->register('GET', '/register', $registerRoute);
$router->register('POST', '/register', $registerRoute);

// --- 5. Dispatch ---
$request = Request::fromGlobals();
$response = $router->dispatch($request);
// Headers.
http_response_code($response->getStatus());
foreach ($response->getHeaders() as $name => $value) {
    header($name . ': ' . $value);
}
echo $response->serialize();
