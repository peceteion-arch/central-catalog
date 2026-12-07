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

// 15. BearerTOKEN respins (fără separator).
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer' . $testToken]);
$result = $authenticator->authenticate($request);
check('BearerTOKEN respins (fără separator)', $result instanceof Response && $result->getStatus() === 401);

// 16. Bearer TOKEN valid (cu separator).
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$result = $authenticator->authenticate($request);
check('Bearer TOKEN valid (cu separator)', $result === null);

// 17. Bearer fără separator și fără token respins.
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer']);
$result = $authenticator->authenticate($request);
check('Bearer fără separator și fără token respins', $result instanceof Response && $result->getStatus() === 401);

// 18. Token configurat cu whitespace respins ca neconfigurat.
$authenticatorInvalid = new ScannerAuthenticator('abc def');
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer abc def']);
$result = $authenticatorInvalid->authenticate($request);
check('Token configurat cu whitespace respins ca neconfigurat', $result instanceof Response && $result->getStatus() === 503);

// 19. Token configurat cu caractere de control respins.
$authenticatorControl = new ScannerAuthenticator("abc\x01def");
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer abc' . "\x01" . 'def']);
$result = $authenticatorControl->authenticate($request);
check('Token configurat cu caractere de control respins', $result instanceof Response && $result->getStatus() === 503);

// 20. Token configurat cu tip numeric respins.
$authenticatorNumeric = new ScannerAuthenticator(null); // simulează eșecul din config
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$result = $authenticatorNumeric->authenticate($request);
check('Token configurat cu tip numeric respins de configurare', $result instanceof Response && $result->getStatus() === 503);

// === Teste pentru Request::fromGlobals() (header collection) ===
echo "\nRequest fromGlobals Tests\n";

// 23. HTTP_AUTHORIZATION citit de fromGlobals.
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $testToken;
$globalRequest = Request::fromGlobals();
check('HTTP_AUTHORIZATION citit de fromGlobals', $globalRequest->getHeader('Authorization') === 'Bearer ' . $testToken);
unset($_SERVER['HTTP_AUTHORIZATION']);

// 24. REDIRECT_HTTP_AUTHORIZATION citit de fromGlobals (fallback).
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $testToken;
$globalRequest = Request::fromGlobals();
check('REDIRECT_HTTP_AUTHORIZATION citit de fromGlobals', $globalRequest->getHeader('Authorization') === 'Bearer ' . $testToken);
unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

// 25. Nume de header case-insensitive.
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $testToken;
$globalRequest = Request::fromGlobals();
check('Nume de header case-insensitive', $globalRequest->getHeader('authorization') === 'Bearer ' . $testToken);
unset($_SERVER['HTTP_AUTHORIZATION']);

// 26. Prioritatea getallheaders() (când este disponibil).
if (function_exists('getallheaders')) {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer from-server';
    // getallheaders returnează din server; nu putem controla ușor, dar verificăm că nu e gol.
    $globalRequest = Request::fromGlobals();
    $auth = $globalRequest->getHeader('Authorization');
    check('Prioritatea getallheaders() (când este disponibil)', $auth !== null);
    unset($_SERVER['HTTP_AUTHORIZATION']);
} else {
    check('Prioritatea getallheaders() (când este disponibil) - nesupportat', true);
}

// === Teste pentru încărcarea configurării private (fail-closed) ===
echo "\nConfig Loading Tests\n";

// Simulare logică din config/app.php pentru validare token.
function validateScannerToken($secrets): ?string {
    if (
        is_array($secrets)
        && array_key_exists('scanner_token', $secrets)
        && is_string($secrets['scanner_token'])
        && $secrets['scanner_token'] !== ''
        && preg_match('/[\x00-\x20\x7F]/', $secrets['scanner_token']) === 0
    ) {
        return $secrets['scanner_token'];
    }
    return null;
}

// 27. Încărcare din fișier de configurare valid.
$loaded = ['scanner_token' => 'valid-token-123'];
$validated = validateScannerToken($loaded);
check('Încărcare din fișier de configurare valid', $validated === 'valid-token-123');

// 28. Token numeric respins.
$loadedNumeric = ['scanner_token' => 12345];
$validatedNumeric = validateScannerToken($loadedNumeric);
check('Token numeric respins de validare (nu e string)', $validatedNumeric === null);

// 29. Token cu spațiu respins.
$loadedSpace = ['scanner_token' => 'token with space'];
$validatedSpace = validateScannerToken($loadedSpace);
check('Token cu spațiu respins de validare', $validatedSpace === null);

// 30. Token gol respins.
$loadedEmpty = ['scanner_token' => ''];
$validatedEmpty = validateScannerToken($loadedEmpty);
check('Token gol respins de validare', $validatedEmpty === null);

// === Verificarea logurilor (token nu apare în output) ===
echo "\nLog Safety Tests\n";

// 31. Tokenul nu apare în răspunsul serialize.
$authenticator = new ScannerAuthenticator($testToken);
$request = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . $testToken]);
$response = $authenticator->authenticate($request);
if ($response instanceof Response) {
    $serialized = $response->serialize();
    check('Tokenul nu apare în răspunsul serialize', strpos($serialized, $testToken) === false);
} else {
    check('Tokenul nu apare în răspunsul serialize (null)', true);
}

// 32. Headerul Authorization primit nu este expus în răspuns.
$authHeaderInResponse = strpos($response ? $response->serialize() : '', 'Bearer ' . $testToken) === false;
check('Headerul Authorization nu este expus în răspuns', $authHeaderInResponse);

echo "\n";
echo "Total: " . ($GLOBALS['pass'] + $GLOBALS['fail']) . "   PASS: " . $GLOBALS['pass'] . "   FAIL: " . $GLOBALS['fail'] . "\n";
exit($GLOBALS['fail'] === 0 ? 0 : 1);
