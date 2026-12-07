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

// Token de test generat în memorie (nu folosim config/secrets.php real).
$testToken = 'test-token-' . bin2hex(random_bytes(16));

// 1. Token valid — autentificare reușită.
$authenticator = new ScannerAuthenticator($testToken);
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Token valid — autentificare reușită', $result === null);

// 2. Header Authorization absent — 401.
$request = Request::make('GET', '/api/scanner/sync');
$result = $authenticator->authenticate($request);
check('Header Authorization absent — 401', $result instanceof Response && $result->getStatus() === 401);

// 3. Header Bearer fără token — 401.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ']);
$result = $authenticator->authenticate($request);
check('Header Bearer fără token — 401', $result instanceof Response && $result->getStatus() === 401);

// 4. Token greșit — 401.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer wrong-token']);
$result = $authenticator->authenticate($request);
check('Token greșit — 401', $result instanceof Response && $result->getStatus() === 401);

// 5. Schema de autentificare malformată — 401.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Basic ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Schema de autentificare malformată — 401', $result instanceof Response && $result->getStatus() === 401);

// 6. Prefixul Bearer cu litere mici — acceptat.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'bearer ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Prefixul Bearer cu litere mici — acceptat', $result === null);

// 7. Numele headerului cu altă capitalizare — acceptat.
$request = Request::make('GET', '/api/scanner/sync', [], ['authorization' => 'Bearer ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Numele headerului cu altă capitalizare — acceptat', $result === null);

// 8. Token cu diferență de capitalizare — respins.
$upperToken = strtoupper($testToken);
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $upperToken]);
$result = $authenticator->authenticate($request);
check('Token cu diferență de capitalizare — respins', $result instanceof Response && $result->getStatus() === 401);

// 9. Token cu spații suplimentare în interior — respins.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken . ' ']);
$result = $authenticator->authenticate($request);
check('Token cu spații suplimentare în interior — respins', $result instanceof Response && $result->getStatus() === 401);

// 10. Token configurat absent — 503.
$authenticatorUnconfigured = new ScannerAuthenticator(null);
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$result = $authenticatorUnconfigured->authenticate($request);
check('Token configurat absent — 503', $result instanceof Response && $result->getStatus() === 503);

// 11. Token configurat gol — 503.
$authenticatorEmpty = new ScannerAuthenticator('');
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$result = $authenticatorEmpty->authenticate($request);
check('Token configurat gol — 503', $result instanceof Response && $result->getStatus() === 503);

// 12. Răspunsurile de eroare nu conțin tokenul.
$authenticator = new ScannerAuthenticator($testToken);
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer wrong-token']);
$result = $authenticator->authenticate($request);
$serialized = $result->serialize();
$doesNotContainToken = strpos($serialized, $testToken) === false;
check('Răspunsurile de eroare nu conțin tokenul', $doesNotContainToken);

// 13. Răspunsurile păstrează headerele de securitate existente.
$securityHeaders = $result->getHeaders();
check(
    'Răspunsurile păstrează headerele de securitate',
    isset($securityHeaders['X-Content-Type-Options']) &&
    $securityHeaders['X-Content-Type-Options'] === 'nosniff' &&
    isset($securityHeaders['Referrer-Policy']) &&
    $securityHeaders['Referrer-Policy'] === 'no-referrer' &&
    isset($securityHeaders['X-Frame-Options']) &&
    $securityHeaders['X-Frame-Options'] === 'DENY'
);

// 14. Autentificarea nu modifică Request-ul sau tokenul.
$originalRequest = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$originalPath = $originalRequest->getPath();
$originalHeaders = $originalRequest->getHeaders();
$authenticator = new ScannerAuthenticator($testToken);
$authenticator->authenticate($originalRequest);
check(
    'Autentificarea nu modifică Request-ul',
    $originalRequest->getPath() === $originalPath &&
    $originalRequest->getHeaders() === $originalHeaders
);

echo "\n";
echo "Total: " . ($GLOBALS['pass'] + $GLOBALS['fail']) . "   PASS: " . $GLOBALS['pass'] . "   FAIL: " . $GLOBALS['fail'] . "\n";
exit($GLOBALS['fail'] === 0 ? 0 : 1);
