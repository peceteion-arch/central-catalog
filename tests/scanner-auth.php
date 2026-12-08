<?php

declare(strict_types=1);

/**
 * Teste pentru autentificarea scannerului prin Bearer Token.
 *
 * E:\RUN\php80\php.exe tests\scanner-auth.php
 */

$baseDir = dirname(__DIR__);

// Auto-load PSR-4 minim.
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
use CentralCatalog\Http\Response;
use CentralCatalog\Security\ScannerAuthenticator;
use CentralCatalog\Support\Config;
use CentralCatalog\Support\Logger;

$pass = 0;
$fail = 0;

function check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) {
        $GLOBALS['pass']++;
        echo "  [PASS] $name\n";
    } else {
        $GLOBALS['fail']++;
        echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n";
    }
}

echo "Scanner Authentication Tests\n" . str_repeat("=", 40) . "\n\n";

// Token de test generat în memorie.
$testToken = 'test-token-' . bin2hex(random_bytes(16));

// === Teste Funcționale Autentificare ===

// 1. Token valid — autentificare reușită.
$authenticator = new ScannerAuthenticator($testToken);
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Token valid — reușită', $result === null);

// 2. Token greșit — 401.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer wrong']);
$result = $authenticator->authenticate($request);
check('Token greșit — 401', $result instanceof Response && $result->getStatus() === 401);

// 3. Header absent — 401.
$request = Request::make('GET', '/api/scanner/sync');
$result = $authenticator->authenticate($request);
check('Header absent — 401', $result instanceof Response && $result->getStatus() === 401);

// 4. Bearer fără token — 401.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ']);
$result = $authenticator->authenticate($request);
check('Bearer fără token — 401', $result instanceof Response && $result->getStatus() === 401);

// 5. Bearer fără separator — 401.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer' . $testToken]);
$result = $authenticator->authenticate($request);
check('Bearer fără separator — 401', $result instanceof Response && $result->getStatus() === 401);

// 6. Schemă Basic — 401.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Basic ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Schemă Basic — 401', $result instanceof Response && $result->getStatus() === 401);

// 7. Prefix Bearer case-insensitive.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'bearer ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Prefix Bearer case-insensitive', $result === null);

// 8. Token case-sensitive.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . strtoupper($testToken)]);
$result = $authenticator->authenticate($request);
check('Token case-sensitive', $result instanceof Response && $result->getStatus() === 401);

// 9. Token configurat null — 503.
$auth = new ScannerAuthenticator(null);
$result = $auth->authenticate(Request::make('GET', '/'));
check('Token null — 503', $result instanceof Response && $result->getStatus() === 503);

// 10. Token configurat gol — 503.
$auth = new ScannerAuthenticator('');
$result = $auth->authenticate(Request::make('GET', '/'));
check('Token gol — 503', $result instanceof Response && $result->getStatus() === 503);

// 11. Token configurat cu whitespace — 503.
$auth = new ScannerAuthenticator('bad token');
$result = $auth->authenticate(Request::make('GET', '/'));
check('Token cu whitespace — 503', $result instanceof Response && $result->getStatus() === 503);

// 12. Token configurat cu caractere de control — 503.
$auth = new ScannerAuthenticator("bad\x01token");
$result = $auth->authenticate(Request::make('GET', '/'));
check('Token cu caractere de control — 503', $result instanceof Response && $result->getStatus() === 503);

// 13. Headere de securitate.
$auth = new ScannerAuthenticator($testToken);
$resp = $auth->authenticate(Request::make('GET', '/'));
$headers = $resp->getHeaders();
check(
    'Headere de securitate',
    ($headers['X-Content-Type-Options'] ?? null) === 'nosniff'
    && ($headers['Referrer-Policy'] ?? null) === 'no-referrer'
    && ($headers['X-Frame-Options'] ?? null) === 'DENY'
);

// 14. Request nemodificat după autentificare.
$original = Request::make('GET', '/test', ['a' => 'b'], ['Authorization' => 'Bearer x']);
$origPath = $original->getPath();
$origQuery = $original->getQuery();
$origHeaders = $original->getHeaders();
$auth = new ScannerAuthenticator($testToken);
$auth->authenticate($original);
check(
    'Request nemodificat',
    $original->getPath() === $origPath
    && $original->getQuery() === $origQuery
    && $original->getHeaders() === $origHeaders
);

// === Teste Configurație (folosește Config::loadScannerToken) ===
echo "\nConfig Loading Tests\n";

$tempSecrets = sys_get_temp_dir() . '/cc-secrets-' . bin2hex(random_bytes(8)) . '.php';

try {
    file_put_contents($tempSecrets, "<?php return ['scanner_token' => 'valid-123'];");
    check('Config: token valid', Config::loadScannerToken($tempSecrets) === 'valid-123');

    check('Config: fișier inexistent', Config::loadScannerToken($tempSecrets . '-missing') === null);

    file_put_contents($tempSecrets, "<?php return 'nu-e-array';");
    check('Config: nu este array', Config::loadScannerToken($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['alt-cheie' => 'val'];");
    check('Config: cheie absentă', Config::loadScannerToken($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => 12345];");
    check('Config: valoare numerică', Config::loadScannerToken($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => ''];");
    check('Config: string gol', Config::loadScannerToken($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => 'a b'];");
    check('Config: whitespace', Config::loadScannerToken($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => \"a\x01b\"];");
    check('Config: caractere de control', Config::loadScannerToken($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php throw new Exception('Fail');");
    check('Config: excepție la includere', Config::loadScannerToken($tempSecrets) === null);
} finally {
    if (file_exists($tempSecrets)) unlink($tempSecrets);
}

// === Teste Request::fromGlobals() (integrare efectivă) ===
echo "\nRequest fromGlobals Tests\n";

// Salvăm starea inițială pentru restaurare obligatorie.
$backupServer = $_SERVER;
$backupGet = $_GET;

try {
    // Curățăm headerele relevante pentru a controla testul.
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

    // 1. HTTP_AUTHORIZATION — fromGlobals() efectiv.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI'] = '/api/scanner/sync?verbose=1';
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $testToken;
    $req = Request::fromGlobals();
    check(
        'fromGlobals: HTTP_AUTHORIZATION',
        $req->getMethod() === 'POST'
        && $req->getPath() === '/api/scanner/sync'
        && $req->getHeader('Authorization') === 'Bearer ' . $testToken
    );
    unset($_SERVER['HTTP_AUTHORIZATION']);

    // 2. REDIRECT_HTTP_AUTHORIZATION — fromGlobals() efectiv.
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer redirect-token';
    $req = Request::fromGlobals();
    check(
        'fromGlobals: REDIRECT_HTTP_AUTHORIZATION',
        $req->getHeader('Authorization') === 'Bearer redirect-token'
    );
    unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

    // 3. Nume header case-insensitive prin fromGlobals.
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer mixed-case';
    $req = Request::fromGlobals();
    check(
        'fromGlobals: header case-insensitive',
        $req->getHeader('authorization') === 'Bearer mixed-case'
    );
    unset($_SERVER['HTTP_AUTHORIZATION']);
} finally {
    // Restaurare obligatorie.
    $_SERVER = $backupServer;
    $_GET = $backupGet;
}

$serverFallback = ['HTTP_AUTHORIZATION' => 'server-fallback'];
$allHeaders = ['Authorization' => 'getallheaders-value'];

$headers = Request::collectHeaders($allHeaders, $serverFallback);
check('Prioritate: getallheaders', $headers['authorization'] === 'getallheaders-value');

$headers = Request::collectHeaders([], $serverFallback);
check('Prioritate: HTTP_AUTHORIZATION fallback', $headers['authorization'] === 'server-fallback');

$headers = Request::collectHeaders([], ['REDIRECT_HTTP_AUTHORIZATION' => 'redirect-value']);
check('Prioritate: REDIRECT_HTTP fallback', $headers['authorization'] === 'redirect-value');

$headers = Request::collectHeaders(['AUTHORIZATION' => 'MixedCase'], []);
check('Normalizare: mixed-case header name', $headers['authorization'] === 'MixedCase');

// === Teste Log Safety ===
echo "\nLog Safety Tests\n";

$tempLogDir = sys_get_temp_dir() . '/cc-log-' . bin2hex(random_bytes(8));
mkdir($tempLogDir);
$tempLogFile = $tempLogDir . '/app.log';

try {
    Logger::configure($tempLogFile);

    // Autentificare reușită — nu scrie log.
    $auth = new ScannerAuthenticator($testToken);
    $auth->authenticate(Request::make('GET', '/', [], ['Authorization' => 'Bearer ' . $testToken]));

    // Autentificare eșuată (401) — nu scrie log.
    $auth->authenticate(Request::make('GET', '/', [], ['Authorization' => 'Bearer wrong-token']));

    // Autentificare neconfigurată (503) — nu scrie log.
    $authNoConf = new ScannerAuthenticator(null);
    $authNoConf->authenticate(Request::make('GET', '/', [], ['Authorization' => 'Bearer ' . $testToken]));

    // Verificăm conținutul log-ului real.
    // Documentare: ScannerAuthenticator nu are un mecanism propriu de logare.
    // Logger::configure() doar configurează ini_set(error_log, ...), dar
    // autentificatorul nu produce niciun mesaj de log în fluxul curent.
    if (file_exists($tempLogFile)) {
        $logContent = file_get_contents($tempLogFile);
        check('Log: token absent', strpos($logContent, $testToken) === false);
        check('Log: Authorization complet absent', strpos($logContent, 'Bearer ' . $testToken) === false);
    } else {
        echo "  [INFO] Log: fișierul nu a fost creat — autentificarea nu are un mecanism propriu de logare.\n";
        echo "         (ScannerAuthenticator nu scrie loguri; Logger::configure() doar setează error_log).\n";
    }
} finally {
    if (file_exists($tempLogFile)) unlink($tempLogFile);
    rmdir($tempLogDir);
}

echo "\n";
echo "Total: " . ($GLOBALS['pass'] + $GLOBALS['fail']) . "   PASS: " . $GLOBALS['pass'] . "   FAIL: " . $GLOBALS['fail'] . "\n";
exit($GLOBALS['fail'] === 0 ? 0 : 1);
