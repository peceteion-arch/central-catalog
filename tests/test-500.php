<?php

declare(strict_types=1);

/**
 * Test pentru gestionarea erorilor interne (HTTP 500).
 */

$baseDir = __DIR__ . '/..';
$indexFile = $baseDir . '/public/index.php';

// Fișier temporar pentru a simula un DB Path imposibil
$tmpFile = sys_get_temp_dir() . '/test-500-' . getmypid();
file_put_contents($tmpFile, 'not-a-dir');
$badDbPath = $tmpFile . '/db.sqlite';

putenv('DB_PATH=' . $badDbPath);

$cmd = sprintf('E:\\RUN\\php80\\php.exe -r "putenv(\'DB_PATH=%s\'); require \'%s\';"', $badDbPath, $indexFile);

// Capturăm output
$output = shell_exec($cmd . ' 2>&1');

// În index.php avem handler de excepții care scoate JSON.
// Dacă Connection throw, ar trebui să vedem JSON-ul de eroare 500.
// Verificăm dacă conține JSON valid și status error.

$json = json_decode((string)$output, true);

$is500 = isset($json['status']) && $json['status'] === 'error';
$noInternalPaths = strpos((string)$output, 'E:\\') === false && strpos((string)$output, 'C:\\') === false;

@unlink($tmpFile);

if ($is500 && $noInternalPaths) {
    echo "  [PASS] HTTP 500 generat corect.\n";
    exit(0);
} else {
    echo "  [FAIL] HTTP 500 incorect.\n";
    echo "  Output: " . (string)$output . "\n";
    exit(1);
}
