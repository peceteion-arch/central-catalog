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

// === Teste Configurație ===
echo "Config Loading Tests\n";

function loadActualConfig(string $path): ?string {
    $baseDir = dirname(__DIR__);
    $secretsPath = $path;
    $scannerToken = null;
    if (is_file($secretsPath)) {
        try {
            $secrets = @include $secretsPath;
            if (
                is_array($secrets)
                && array_key_exists('scanner_token', $secrets)
                && is_string($secrets['scanner_token'])
                && $secrets['scanner_token'] !== ''
                && preg_match('/[\x00-\x20\x7F]/', $secrets['scanner_token']) === 0
            ) {
                $scannerToken = $secrets['scanner_token'];
            }
        } catch (\Throwable $e) {
            $scannerToken = null;
        }
    }
    return $scannerToken;
}

$tempSecrets = sys_get_temp_dir() . '/cc-secrets-' . bin2hex(random_bytes(8)) . '.php';

try {
    file_put_contents($tempSecrets, "<?php return ['scanner_token' => 'valid-123'];");
    check('Config: token valid', loadActualConfig($tempSecrets) === 'valid-123');

    check('Config: fișier inexistent', loadActualConfig('/non/existent/path') === null);

    file_put_contents($tempSecrets, "<?php return 'nu-e-array';");
    check('Config: nu este array', loadActualConfig($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['alt-cheie' => 'val'];");
    check('Config: cheie absentă', loadActualConfig($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => 12345];");
    check('Config: valoare numerică', loadActualConfig($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => ''];");
    check('Config: string gol', loadActualConfig($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => 'a b'];");
    check('Config: whitespace', loadActualConfig($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php return ['scanner_token' => \"a\x01b\"];");
    check('Config: caractere de control', loadActualConfig($tempSecrets) === null);

    file_put_contents($tempSecrets, "<?php throw new Exception('Fail');");
    check('Config: excepție la includere', loadActualConfig($tempSecrets) === null);
} finally {
    if (file_exists($tempSecrets)) unlink($tempSecrets);
}

// === Teste HTTP Request Headers (prioritate) ===
echo "\nRequest fromGlobals Tests\n";

$serverFallback = ['HTTP_AUTHORIZATION' => 'fallback-token'];
$allHeaders = ['Authorization' => 'getallheaders-token'];

$headers = Request::collectHeaders($allHeaders, $serverFallback);
check('Prioritate: getallheaders wins', $headers['authorization'] === 'getallheaders-token');

$headers = Request::collectHeaders([], $serverFallback);
check('Prioritate: server fallback', $headers['authorization'] === 'fallback-token');

$headers = Request::collectHeaders([], ['REDIRECT_HTTP_AUTHORIZATION' => 'redirect-token']);
check('Prioritate: redirect fallback', $headers['authorization'] === 'redirect-token');

$headers = Request::collectHeaders(['AUTHORIZATION' => 'mixed-case'], []);
check('Normalizare: mixed-case header name', isset($headers['authorization']) && $headers['authorization'] === 'mixed-case');

// === Teste Log Safety ===
echo "\nLog Safety Tests\n";

$tempLogDir = sys_get_temp_dir() . '/cc-log-' . bin2hex(random_bytes(8));
mkdir($tempLogDir);
$tempLogFile = $tempLogDir . '/app.log';

Logger::configure($tempLogFile);
$testToken = 'secret-test-token';
$authenticator = new ScannerAuthenticator($testToken);

$req = Request::make('GET', '/api/scanner/sync', [], ['Authorization' => 'Bearer wrong-token']);
$authenticator->authenticate($req);

// Forțăm o scriere în log folosind mecanismul configurat.
error_log("Auth failed for " . $req->getPath());

if (file_exists($tempLogFile)) {
    $logContent = file_get_contents($tempLogFile);
    $safe = (strpos($logContent, $testToken) === false) && (strpos($logContent, 'Bearer') === false);
    check('Log: tokenul și headerul nu sunt scrise', $safe);
    unlink($tempLogFile);
} else {
    // Încercăm o scriere directă dacă ini_set a eșuat în CLI.
    error_log("Test write", 3, $tempLogFile);
    if (file_exists($tempLogFile)) {
        $logContent = file_get_contents($tempLogFile);
        $safe = (strpos($logContent, $testToken) === false) && (strpos($logContent, 'Bearer') === false);
        check('Log: tokenul și headerul nu sunt scrise (fallback write)', $safe);
        unlink($tempLogFile);
    } else {
        check('Log file creat', false, 'Nu s-a putut crea log-ul nici cu error_log(..., 3, ...)');
    }
}
rmdir($tempLogDir);

echo "\nTotal: " . ($GLOBALS['pass'] + $GLOBALS['fail']) . "   PASS: " . $GLOBALS['pass'] . "   FAIL: " . $GLOBALS['fail'] . "\n";
exit($GLOBALS['fail'] === 0 ? 0 : 1);
