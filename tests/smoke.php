<?php

declare(strict_types=1);

/**
 * Teste smoke pentru fundația backendului central.
 *
 * Rulează cu PHP CLI:
 *     E:\RUN\php80\php.exe tests\smoke.php
 *
 * Fiecare test:
 *  - folosește o bază SQLite temporară (nu cea de producție);
 *  - se verifică cu assert();
 *  - la final afișează rezumatul și exit code corespunzător.
 */

// ─────────────────────────────────────────────────────────────────────
// Setup minim: autoload, baza temporară, configurare.
// ─────────────────────────────────────────────────────────────────────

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

// Rezultate.
$tests = [];
$pass = 0;
$fail = 0;

function check(string $name, callable $fn): void
{
    global $tests, $pass, $fail;
    try {
        $fn();
        $tests[] = ['name' => $name, 'ok' => true];
        $pass++;
        echo "  [PASS] " . $name . "\n";
    } catch (\Throwable $e) {
        $tests[] = ['name' => $name, 'ok' => false, 'error' => $e->getMessage()];
        $fail++;
        echo "  [FAIL] " . $name . "\n";
        echo "         " . $e->getMessage() . "\n";
    }
}

function assert_true($v, string $msg = 'assert_true failed'): void
{
    if ($v !== true) {
        throw new \RuntimeException($msg);
    }
}

function assert_eq($a, $b, string $msg = 'assert_eq failed'): void
{
    if ($a !== $b) {
        throw new \RuntimeException($msg . ' (got ' . var_export($a, true) . ', expected ' . var_export($b, true) . ')');
    }
}

// Bază temporară pentru teste — în afara var/data/.
$tmpDir = sys_get_temp_dir() . '/central-catalog-tests-' . getmypid();
@mkdir($tmpDir, 0775, true);
$tmpDbPath = $tmpDir . '/test.sqlite';
@unlink($tmpDbPath);

// ─────────────────────────────────────────────────────────────────────
// 1. Încărcarea configurației.
// ─────────────────────────────────────────────────────────────────────
echo "\n1. Config\n";

check('config.încărcare', function () use ($baseDir) {
    $config = Config::load();
    $all = $config->all();
    assert_true(isset($all['env']), 'key env lipsește');
    assert_true(isset($all['db_path']), 'key db_path lipsește');
    assert_true(isset($all['log_file']), 'key log_file lipsește');
});

check('config.valori-implicite', function () {
    $config = Config::load();
    // Implicație: fără variabile de mediu, mediul este development.
    $env = $config->get('env');
    assert_true(in_array($env, ['development', 'production'], true),
        'mediul curent nu are valoare validă: ' . $env);
    // Baza implicată este sub var/data/ (nu în public/).
    $dbPath = $config->get('db_path');
    assert_true(is_string($dbPath) && $dbPath !== '', 'db_path este string non-vacant');
    // Verificăm explicit că calea nu trece prin public/.
    $lower = strtolower($dbPath);
    assert_true(strpos($lower, 'public') === false,
        'db_path nu trebuie să fiu plasat în public/. Calea: ' . $dbPath);
});

// ─────────────────────────────────────────────────────────────────────
// 2. Crearea conexiunii SQLite.
// ─────────────────────────────────────────────────────────────────────
echo "\n2. Conexiune SQLite\n";

check('db.conexiune', function () use ($tmpDbPath) {
    $conn = new Connection($tmpDbPath);
    $pdo = $conn->getPdo();
    assert_true($pdo instanceof PDO, 'PDO instance');
});

// ─────────────────────────────────────────────────────────────────────
// 3. Activarea foreign keys.
// ─────────────────────────────────────────────────────────────────────
echo "\n3. PRAGMA foreign_keys\n";

check('db.foreign-keys', function () use ($tmpDbPath) {
    $conn = new Connection($tmpDbPath);
    assert_true($conn->isForeignKeysEnabled(), 'PRAGMA foreign_keys trebuie să fie ON');
});

// ─────────────────────────────────────────────────────────────────────
// 4. O interogare SQLite simplă.
// ─────────────────────────────────────────────────────────────────────
echo "\n4. Interogare simplă\n";

check('db.query', function () use ($tmpDbPath) {
    $conn = new Connection($tmpDbPath);
    $row = $conn->getPdo()->query('SELECT 42 AS answer;')->fetch(PDO::FETCH_ASSOC);
    // PDO SQLite returnează integer ca string; compară flexibil.
    assert_true((string) $row['answer'] === '42', 'SELECT 42 returnează 42');
});

// ─────────────────────────────────────────────────────────────────────
// 5. Serializarea unui răspuns JSON.
// ─────────────────────────────────────────────────────────────────────
echo "\n5. Serializare JSON\n";

check('http.json-serialize', function () {
    $r = Response::json(['status' => 'ok', 'count' => 3], 200);
    $body = $r->serialize();
    assert_true(strpos($body, '"status":"ok"') !== false, 'body include status');
    assert_true(strpos($body, '"count":3') !== false, 'body include count');
    $decoded = json_decode($body, true);
    assert_eq($decoded['status'], 'ok');
    assert_eq($decoded['count'], 3);

    // Headerul de content type.
    $headers = $r->getHeaders();
    assert_eq($headers['Content-Type'], 'application/json; charset=utf-8');
});

// ─────────────────────────────────────────────────────────────────────
// 6. Înregistrarea și rezolvarea unei rute.
// ─────────────────────────────────────────────────────────────────────
echo "\n6. Rute\n";

check('router.register-dispatch', function () {
    $router = new Router();
    $router->register('GET', '/api/health', function (Request $r): Response {
        return Response::json(['status' => 'ok']);
    });
    $resp = $router->dispatch(Request::make('GET', '/api/health'));
    assert_eq($resp->getStatus(), 200);
    assert_eq($resp->getPayload()['status'], 'ok');
});

check('router.query-normalize', function () {
    // Path-urile cu slash final sau dublu slash trebuie să se normalizeze.
    $router = new Router();
    $router->register('GET', '/api/health', function (Request $r): Response {
        return Response::json(['ok' => true]);
    });
    $resp = $router->dispatch(Request::make('GET', '/api/health/'));
    assert_eq($resp->getStatus(), 200);
});

// ─────────────────────────────────────────────────────────────────────
// 7. 404 pentru rută inexistentă.
// ─────────────────────────────────────────────────────────────────────
echo "\n7. 404\n";

check('router.404', function () {
    $router = new Router();
    $router->register('GET', '/api/health', fn() => Response::json(['ok' => true]));
    $resp = $router->dispatch(Request::make('GET', '/api/nu-exista'));
    assert_eq($resp->getStatus(), 404);
});

// ─────────────────────────────────────────────────────────────────────
// 7b. Headere de securitate prezente pe 404 / 405 / 500.
// ─────────────────────────────────────────────────────────────────────
echo "\n7b. Headere de securitate\n";

check('security.headers-404', function () {
    $resp = Response::notFound();
    $h = $resp->getHeaders();
    assert_eq($h['X-Content-Type-Options'], 'nosniff', 'nosniff pe 404');
    assert_eq($h['Referrer-Policy'], 'no-referrer', 'no-referrer pe 404');
    assert_eq($h['X-Frame-Options'], 'DENY', 'DENY pe 404');
});

check('security.headers-405', function () {
    $resp = Response::methodNotAllowed();
    $h = $resp->getHeaders();
    assert_eq($h['X-Content-Type-Options'], 'nosniff', 'nosniff pe 405');
    assert_eq($h['Referrer-Policy'], 'no-referrer', 'no-referrer pe 405');
    assert_eq($h['X-Frame-Options'], 'DENY', 'DENY pe 405');
});

check('security.headers-500', function () {
    // Simulăm un răspuns 500 ca în set_exception_handler.
    $resp = new Response(500, ['status' => 'error', 'error' => 'Eroare internă.']);
    $h = $resp->getHeaders();
    assert_eq($h['X-Content-Type-Options'], 'nosniff', 'nosniff pe 500');
    assert_eq($h['Referrer-Policy'], 'no-referrer', 'no-referrer pe 500');
    assert_eq($h['X-Frame-Options'], 'DENY', 'DENY pe 500');
});

// ─────────────────────────────────────────────────────────────────────
// 8. 405 pentru metodă nepermisă.
// ─────────────────────────────────────────────────────────────────────
echo "\n8. 405\n";

check('router.405', function () {
    $router = new Router();
    $router->register('GET', '/api/health', fn() => Response::json(['ok' => true]));
    $resp = $router->dispatch(Request::make('POST', '/api/health'));
    assert_eq($resp->getStatus(), 405);
});

// ─────────────────────────────────────────────────────────────────────
// 9. Endpointul /api/health în condiții de succes.
// ─────────────────────────────────────────────────────────────────────
echo "\n9. /api/health (succes)\n";

check('health.200-când-db-e-activ', function () use ($tmpDbPath, $baseDir) {
    // Simulăm handlerul real din public/index.php, dar cu un DB temporal valid.
    $router = new Router();
    $dbOk = true;
    try {
        $conn = new Connection($tmpDbPath);
        $conn->getPdo()->query('SELECT 1 AS ok;');
    } catch (\Throwable $e) {
        $dbOk = false;
    }
    assert_true($dbOk, 'DB-ul temporar trebuie să fie activ pentru testul 9');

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
    assert_eq($resp->getStatus(), 200);
    assert_eq($resp->getPayload()['status'], 'ok');
    assert_eq($resp->getPayload()['database']['available'], true);
});

// ─────────────────────────────────────────────────────────────────────
// 10. Comportamentul când conexiunea SQLite nu poate fi realizată.
// ─────────────────────────────────────────────────────────────────────
echo "\n10. /api/health (db indisponibil)\n";

check('health.503-când-db-lipsa', function () {
    // Construim un path al cărui parent este un fișier, nu un director:
    //   $blockerFile = <tmp>/never-created-<pid>   (fișier)
    //   $badPath     = $blockerFile . '/imposibil.sqlite'
    // Connection va încerca mkdir(dirname) și va eșua, pentru că pathul
    // nu poate fi creat pe un fișier existent.
    $blockerFile = sys_get_temp_dir() . '/never-created-' . getmypid();
    @unlink($blockerFile);
    file_put_contents($blockerFile, 'x');
    $badPath = $blockerFile . '/imposibil.sqlite';
    $threw = false;
    try {
        new Connection($badPath);
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    assert_true($threw, 'Constructorul trebuie să arunce când nu poate deschide DB-ul.');

    // Acum, când DB nu e disponibil, handlerul trebuie să returneze 503.
    $router = new Router();
    $router->register('GET', '/api/health', function (Request $req) use ($threw): Response {
        if ($threw) {
            return Response::serviceUnavailable('Baza de date nu este disponibilă.');
        }
        return Response::json(['status' => 'ok']);
    });
    $resp = $router->dispatch(Request::make('GET', '/api/health'));
    assert_eq($resp->getStatus(), 503);

    // Curățăm fișierul blocker.
    @unlink($blockerFile);
});

// ─────────────────────────────────────────────────────────────────────
// Rezumat.
// ─────────────────────────────────────────────────────────────────────
echo "\n──────────────────────────────\n";
echo 'Total: ' . ($pass + $fail) . "   PASS: " . $pass . "   FAIL: " . $fail . "\n";
echo '──────────────────────────────\n';

// Curățare.
@unlink($tmpDbPath);
@rmdir($tmpDir);

exit($fail === 0 ? 0 : 1);
