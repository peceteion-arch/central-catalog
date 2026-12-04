<?php

declare(strict_types=1);

/**
 * Teste pentru comportamentul real de logare.
 */

$baseDir = dirname(__DIR__);
$indexFile = $baseDir . '/public/index.php';

function check(string $name, bool $ok, string $detail = ''): void
{
    if ($ok) {
        echo "  [PASS] $name \n";
    } else {
        echo "  [FAIL] $name — $detail \n";
        exit(1);
    }
}

$logBase = sys_get_temp_dir() . '/catalog-test-' . getmypid();
$customLogDir = $logBase . '/logs';
$customLogFile = $customLogDir . '/app.log';

try {
    if (!is_dir($customLogDir)) mkdir($customLogDir, 0775, true);

    // Test logare validă
    $cmd = sprintf('E:\\RUN\\php80\\php.exe -r "putenv(\'LOG_DIR=%s\'); require \'%s\'; error_log(\'test-msg\');"', $customLogDir, $indexFile);
    exec($cmd, $out, $ret);
    
    check('log.fisier-creat', is_file($customLogFile));
    check('log.continut-scris', is_file($customLogFile) && strpos(file_get_contents($customLogFile), 'test-msg') !== false);

    // Test logare imposibilă
    $badDir = $logBase . '/bad';
    mkdir($badDir);
    $badLog = $badDir . '/app.log';
    touch($badLog); // Facem fișier ca să blocăm mkdir
    $badLogDir = $badLog . '/sub'; // Director imposibil de creat
    
    $cmd2 = sprintf('E:\\RUN\\php80\\php.exe -r "putenv(\'LOG_DIR=%s\'); require \'%s\'; echo \'OK\';"', $badLogDir, $indexFile);
    exec($cmd2, $out2, $ret2);
    
    check('log.blocare-nu-opreste', $ret2 === 0 && in_array('OK', $out2));

} finally {
    // Curățare
    if (file_exists($customLogFile)) unlink($customLogFile);
    if (is_dir($customLogDir)) rmdir($customLogDir);
    if (file_exists($badLog)) unlink($badLog);
    if (is_dir($badDir)) rmdir($badDir);
    if (is_dir($logBase)) rmdir($logBase);
}

echo "Toate testele log-dir au trecut.\n";
exit(0);
