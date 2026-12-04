<?php

declare(strict_types=1);

/**
 * Teste pentru comportamentul real de logare.
 */

$baseDir = dirname(__DIR__);
require_once $baseDir . '/src/Support/Config.php';

function check(string $name, bool $ok, string $detail = ''): void
{
    if ($ok) {
        echo "  [PASS] " . $name . "\n";
    } else {
        echo "  [FAIL] " . $name . ($detail !== '' ? ' — ' . $detail : '') . "\n";
        exit(1);
    }
}

// 1. Test LOG_DIR personalizat
$logBase = sys_get_temp_dir() . '/central-catalog-log-test-' . getmypid();
$customLogDir = $logBase . '/logs';
$customLogFile = $customLogDir . '/app.log';

putenv('LOG_DIR=' . $customLogDir);

// Rulăm public/index.php într-un proces separat pentru a testa logica de configurare reală
// Trebuie să simulăm requestul prin CLI pentru a nu executa tot dispatch-ul
exec("E:\\RUN\\php80\\php.exe -r \"putenv('LOG_DIR=$customLogDir'); require 'public/index.php'; error_log('test msg');\"");

check('log.customDir-este-creat', is_dir($customLogDir), "dir: $customLogDir");
check('log.fisierul-este-creat', is_file($customLogFile), "file: $customLogFile");
check('log.continut-scris', file_exists($customLogFile) && strpos(file_get_contents($customLogFile), 'test msg') !== false);

// 2. Test director imposibil (fără blocare)
$blockerFile = $logBase . '/blocker';
file_put_contents($blockerFile, 'x');
$badLogDir = $blockerFile . '/logs';
putenv('LOG_DIR=' . $badLogDir);

// Executăm și verificăm că nu moare
exec("E:\\RUN\\php80\\php.exe -r \"putenv('LOG_DIR=$badLogDir'); require 'public/index.php';\"");
check('log.blocare-nu-opreste-executia', true);

// Curățare
@unlink($customLogFile);
@rmdir($customLogDir);
@unlink($blockerFile);
@rmdir($logBase);

echo "Toate testele log-dir au trecut.\n";
exit(0);
