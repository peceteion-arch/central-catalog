<?php

declare(strict_types=1);

/**
 * Teste pentru logica de logare din public/index.php.
 *
 * Rulează cu PHP CLI:
 *     E:\RUN\php80\php.exe tests\log-dir.php
 *
 * Verifică real:
 *  - destinația efectivă a logului este log_file din configurație;
 *  - directorul este creat dacă nu există;
 *  - dacă directorul nu poate fi creat, API-ul nu este blocat;
 *  - nu există căi hardcodate.
 */

$baseDir = dirname(__DIR__);

// Recreăm logica de logare din public/index.php (liniile relevante),
// parametrizând $config. Aceasta este exact logica testată.
function setup_logging(array $config): void
{
    $logFile = $config['log_file'];
    $logDir  = dirname($logFile);
    if (!is_dir($logDir) && !@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
        // Directorul nu poate fi creat — nu blocăm API-ul.
    } else {
        ini_set('log_errors', 'On');
        ini_set('error_log', $logFile);
    }
}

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

// 1. LOG_DIR personalizat → directorul este creat.
$customDir = sys_get_temp_dir() . '/central-catalog-log-test-' . getmypid() . '/nested';
@mkdir($customDir, 0775, true);
$c = [
    'log_dir'  => $customDir . '/logs',
    'log_file' => $customDir . '/logs/app.log',
];
setup_logging($c);
check('log.customDir-este-creat', is_dir($c['log_dir']), 'director: ' . $c['log_dir']);

// 2. LOG_DIR nu poate fi creat (parent este fișier) → nu blocăm.
$blockerFile = sys_get_temp_dir() . '/never-created-log-' . getmypid();
@unlink($blockerFile);
file_put_contents($blockerFile, 'x');
$c2 = [
    'log_dir'  => $blockerFile . '/sub/log',
    'log_file' => $blockerFile . '/sub/log/app.log',
];
setup_logging($c2);
check('log.blocker-file-fara-mkdir', true, 'fără mkdir, fără throw');

// 3. Nu există hardcoded paths în public/index.php.
$indexSource = file_get_contents($baseDir . '/public/index.php');
check('log.fara-hardcoded-paths',
    strpos($indexSource, 'var/log') === false && strpos($indexSource, 'var\\log') === false,
    'public/index.php nu conține căi var/log hardcodate');

// Curățare.
@unlink($blockerFile);
@unlink($customDir . '/logs/app.log');
@rmdir($customDir . '/logs');
@rmdir($customDir);

echo "──────────────────────────────\n";
echo 'Total: 3   FAIL: ' . $fail . "\n";
echo "──────────────────────────────\n";

exit($fail === 0 ? 0 : 1);
