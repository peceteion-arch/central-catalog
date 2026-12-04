<?php

declare(strict_types=1);

/**
 * Teste pentru logica de logare reală.
 */

$baseDir = dirname(__DIR__);

// Încarcăm configurarea reală
require_once $baseDir . '/src/Support/Config.php';
$config = \CentralCatalog\Support\Config::load();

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

// 1. Verificăm că log_file este în log_dir configurat
$logFile = $config->get('log_file');
$logDir = $config->get('log_dir');
check('log.file-in-dir', strpos($logFile, $logDir) === 0, "file: $logFile, dir: $logDir");

// 2. Testăm scrierea unui log real
$testLogFile = $logDir . '/test-' . getmypid() . '.log';
ini_set('error_log', $testLogFile);
error_log('Test message ' . time());
check('log.scrie-efectiv', file_exists($testLogFile), "fișier: $testLogFile");
@unlink($testLogFile);

// 3. Verificăm că index.php nu conține căi hardcodate
$indexContent = file_get_contents($baseDir . '/public/index.php');
check('log.fara-hardcoded-paths', strpos($indexContent, 'var/log') === false, 'Nu s-au găsit căi hardcodate');

echo "──────────────────────────────\n";
echo 'Total: 3   FAIL: ' . $fail . "\n";
echo "──────────────────────────────\n";

exit($fail === 0 ? 0 : 1);
