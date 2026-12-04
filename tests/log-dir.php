<?php

declare(strict_types=1);

/**
 * Teste pentru logica de logare.
 */

$baseDir = dirname(__DIR__);
$php = 'E:\\RUN\\php80\\php.exe';

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "  [PASS] $name\n";
    } else {
        $fail++;
        echo "  [FAIL] $name" . ($detail !== '' ? " — $detail" : "") . "\n";
    }
}

// 1. LOG_DIR valid: generează log real
$tmpDir = sys_get_temp_dir() . '/catalog-test-' . getmypid();
$logDir = $tmpDir . '/logs';
@mkdir($logDir, 0775, true);
$logFile = $logDir . '/app.log';

$script = "
    require_once '" . str_replace('\\', '/', $baseDir) . "/src/Support/Config.php';
    require_once '" . str_replace('\\', '/', $baseDir) . "/src/Support/Logger.php';
    \\CentralCatalog\\Support\\Logger::configure('$logFile');
    error_log('test-msg');
";

file_put_contents($tmpDir . '/test-log.php', $script);
$cmd = sprintf('"%s" "%s"', $php, $tmpDir . '/test-log.php');
exec($cmd, $out, $ret);

check('log.fisier-creat', file_exists($logFile) && $ret === 0);
if (file_exists($logFile)) {
    $content = file_get_contents($logFile);
    check('log.continut-scris', strpos($content, 'test-msg') !== false);
} else {
    check('log.continut-scris', false, 'Fișierul nu există');
}

// 2. LOG_DIR imposibil: aplicația continuă
$badDir = $tmpDir . '/protected/logs';
$badLog = $badDir . '/app.log';
// Creăm un fișier în loc de director ca să blocăm mkdir
@mkdir(dirname($badDir), 0775, true);
file_put_contents($badDir, 'not-a-dir');

$scriptBad = "
    require_once '" . str_replace('\\', '/', $baseDir) . "/src/Support/Config.php';
    require_once '" . str_replace('\\', '/', $baseDir) . "/src/Support/Logger.php';
    try {
        \\CentralCatalog\\Support\\Logger::configure('$badLog');
        echo 'CONTINUED';
    } catch (\\Throwable \$t) {
        echo 'CRASHED';
    }
";
file_put_contents($tmpDir . '/test-bad.php', $scriptBad);
$cmdBad = sprintf('"%s" "%s"', $php, $tmpDir . '/test-bad.php');
exec($cmdBad, $outBad, $retBad);

check('log.blocare-nu-opreste', $retBad === 0 && in_array('CONTINUED', $outBad), 'Output: ' . implode(',', $outBad));

// Cleanup
@unlink($tmpDir . '/test-log.php');
@unlink($tmpDir . '/test-bad.php');
@unlink($logFile);
@rmdir($logDir);
@unlink($badDir);
@rmdir(dirname($badDir));
@rmdir($tmpDir);

echo "──────────────────────────────\nTotal: 3   FAIL: $fail\n──────────────────────────────\n";
exit($fail === 0 ? 0 : 1);
