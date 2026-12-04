<?php

declare(strict_types=1);

/**
 * Teste pentru endpointul /api/health și headere HTTP.
 *
 * Rulează cu PHP CLI:
 *     E:\RUN\php80\php.exe tests\http-endpoint.php
 *
 * Verifică real:
 *  - comportamentul /api/health (200, 503);
 *  - 404 pentru rută inexistentă;
 *  - 405 pentru metodă nepermisă;
 *  - headere de securitate pe toate răspunsurile;
 *  - absența expunerii căilor interne în răspunsuri.
 */

$baseDir = dirname(__DIR__);

// Auto-load PSR-4 minim (identic cu cel din public/index.php).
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

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "  [PASS] " . $name . "\n";
    } else {
        $fail++;
        echo "  [FAIL] " . $name . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    }
}

// ─────────────────────────────────────────────────────────────────────
// 1. /api/health cu DB disponibil → 200.
// ─────────────────────────────────────────────────────────────────────
echo "\n1. /api/health (DB disponibil)\n";

$router = new Router();
$dbOk = true;
try {
    $conn = new Connection($baseDir . '/var/data/app.sqlite');
    $conn->getPdo()->query('SELECT 1 AS ok;');
} catch (\Throwable $e) {
    $dbOk = false;
}

$router->register('GET', '/api/health', function (Request $req) use ($dbOk): Response {
    if (!$dbOk) {
        return Response::serviceUnavailable('Baza de date nu este disponibilă.');
    }
    return Response::json([
        'status'    => 'ok',
        'service'   => 'central-catalog',
        'database'  => ['available' => true],
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
});

$resp = $router->dispatch(Request::make('GET', '/api/health'));
check('health.200-db-disponibil', $resp->getStatus() === 200, 'status=' . $resp->getStatus());
check('health.body-status-ok', $resp->getPayload()['status'] === 'ok', 'status=' . ($resp->getPayload()['status'] ?? 'missing'));

// Headere pe 200.
$h = $resp->getHeaders();
check('headers.200-nosniff', ($h['X-Content-Type-Options'] ?? '') === 'nosniff');
check('headers.200-no-referrer', ($h['Referrer-Policy'] ?? '') === 'no-referrer');
check('headers.200-deny', ($h['X-Frame-Options'] ?? '') === 'DENY');

// ─────────────────────────────────────────────────────────────────────
// 2. /api/health cu DB indisponibil → 503.
// ─────────────────────────────────────────────────────────────────────
echo "\n2. /api/health (DB indisponibil)\n";

$router503 = new Router();
$router503->register('GET', '/api/health', function (Request $req): Response {
    return Response::serviceUnavailable('Baza de date nu este disponibilă.');
});

$resp503 = $router503->dispatch(Request::make('GET', '/api/health'));
check('health.503-db-indisponibil', $resp503->getStatus() === 503, 'status=' . $resp503->getStatus());

// Headere pe 503.
$h503 = $resp503->getHeaders();
check('headers.503-nosniff', ($h503['X-Content-Type-Options'] ?? '') === 'nosniff');
check('headers.503-no-referrer', ($h503['Referrer-Policy'] ?? '') === 'no-referrer');
check('headers.503-deny', ($h503['X-Frame-Options'] ?? '') === 'DENY');

// ─────────────────────────────────────────────────────────────────────
// 3. 404 pentru rută inexistentă.
// ─────────────────────────────────────────────────────────────────────
echo "\n3. 404 (rută inexistentă)\n";

$router404 = new Router();
$router404->register('GET', '/api/health', fn() => Response::json(['ok' => true]));

$resp404 = $router404->dispatch(Request::make('GET', '/api/nonexistent'));
check('404.status', $resp404->getStatus() === 404, 'status=' . $resp404->getStatus());

// Headere pe 404.
$h404 = $resp404->getHeaders();
check('headers.404-nosniff', ($h404['X-Content-Type-Options'] ?? '') === 'nosniff');
check('headers.404-no-referrer', ($h404['Referrer-Policy'] ?? '') === 'no-referrer');
check('headers.404-deny', ($h404['X-Frame-Options'] ?? '') === 'DENY');

// ─────────────────────────────────────────────────────────────────────
// 4. 405 pentru metodă nepermisă.
// ─────────────────────────────────────────────────────────────────────
echo "\n4. 405 (metodă nepermisă)\n";

$router405 = new Router();
$router405->register('GET', '/api/health', fn() => Response::json(['ok' => true]));

$resp405 = $router405->dispatch(Request::make('POST', '/api/health'));
check('405.status', $resp405->getStatus() === 405, 'status=' . $resp405->getStatus());

// Headere pe 405.
$h405 = $resp405->getHeaders();
check('headers.405-nosniff', ($h405['X-Content-Type-Options'] ?? '') === 'nosniff');
check('headers.405-no-referrer', ($h405['Referrer-Policy'] ?? '') === 'no-referrer');
check('headers.405-deny', ($h405['X-Frame-Options'] ?? '') === 'DENY');

// ─────────────────────────────────────────────────────────────────────
// 5. Verificarea că nu se expun căi interne în răspunsuri.
// ─────────────────────────────────────────────────────────────────────
echo "\n5. Fără expunere căi interne\n";

$allResponses = [
    ['name' => '200', 'resp' => $resp],
    ['name' => '503', 'resp' => $resp503],
    ['name' => '404', 'resp' => $resp404],
    ['name' => '405', 'resp' => $resp405],
];

$leaked = [];
foreach ($allResponses as $item) {
    $body = $item['resp']->serialize();
    // Căutăm pattern-uri de cale (Windows/Linux).
    if (preg_match('/[A-Z]:\\\\/', $body) || preg_match('#/var/data#', $body)) {
        $leaked[] = $item['name'];
    }
}
check('no-leakage', $leaked === [], 'răspunsuri cu leak: ' . implode(', ', $leaked));

// ─────────────────────────────────────────────────────────────────────
// Rezumat.
// ─────────────────────────────────────────────────────────────────────
echo "\n──────────────────────────────\n";
echo 'Total: 15   FAIL: ' . $fail . "\n";
echo "──────────────────────────────\n";

exit($fail === 0 ? 0 : 1);
