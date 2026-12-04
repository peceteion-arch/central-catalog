<?php

declare(strict_types=1);

/**
 * Teste pentru comportamentul real de logare (LOG_DIR).
 *
 *     E:\RUN\php80\php.exe tests\log-dir.php
 *
 * Rulează public/index.php într-un proces copil (prin fixture), cu LOG_DIR
 * setat prin variabila de mediu.
 */

$baseDir = dirname(__DIR__);
$probe   = $baseDir . '/tests/fixtures/log-probe.php';

// Toate variabilele folosite în finally sunt inițializate înainte de try.
$failures  = 0;
$logBase   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'catalog-logdir-' . getmypid();
$goodLogDir  = $logBase . DIRECTORY_SEPARATOR . 'logs';
$goodLogFile = $goodLogDir . DIRECTORY_SEPARATOR . 'app.log';
$blocker     = $logBase . DIRECTORY_SEPARATOR . 'blocker-file';
$badLogDir   = $blocker . DIRECTORY_SEPARATOR . 'sub';
$dbFile      = $logBase . DIRECTORY_SEPARATOR . 'test.sqlite';

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    if ($ok) {
        echo "  [PASS] $name\n";
    } else {
        $failures++;
        echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n";
    }
}

function remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                remove_tree($path . DIRECTORY_SEPARATOR . $e);
            }
        }
        @rmdir($path);
    }
}

/**
 * Rulează fixture-ul într-un proces PHP copil, fără shell.
 *
 * @return array{0:int,1:string,2:string} exit code, stdout, stderr
 */
function run_child(string $script, array $extraEnv): array
{
    $env  = array_merge(getenv(), $extraEnv);
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, $script], $spec, $pipes, null, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Procesul copil nu a putut fi pornit.');
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

try {
    mkdir($logBase, 0775, true);

    // ── 1. Test pozitiv: LOG_DIR inexistent, creat de public/index.php ──
    echo "\n1. LOG_DIR valid (creat de front controller)\n";
    check('log.dir-nu-exista-inainte', !file_exists($goodLogDir));

    [$code, $out, $err] = run_child($probe, [
        'APP_ENV' => 'production',
        'LOG_DIR' => $goodLogDir,
        'DB_PATH' => $dbFile,
    ]);
    check('log.exit-code-0', $code === 0, "exit=$code stderr=" . trim($err));
    check('log.marker-dupa-include', strpos($out, 'MARKER_AFTER_INCLUDE') !== false, 'stdout=' . trim($out));
    check('log.director-creat', is_dir($goodLogDir));
    check('log.fisier-creat', is_file($goodLogFile));
    $content = is_file($goodLogFile) ? (string) file_get_contents($goodLogFile) : '';
    check('log.continut-scris', strpos($content, 'log-dir-test-marker') !== false, 'continut=' . trim($content));

    // ── 2. Test negativ: director imposibil de creat ──
    echo "\n2. LOG_DIR imposibil de creat\n";
    file_put_contents($blocker, 'x'); // fișier în loc de director => mkdir eșuează
    check('log.blocker-este-fisier', is_file($blocker));

    [$code2, $out2, $err2] = run_child($probe, [
        'APP_ENV' => 'production',
        'LOG_DIR' => $badLogDir,
        'DB_PATH' => $dbFile,
    ]);
    check('log.imposibil-exit-code-0', $code2 === 0, "exit=$code2 stderr=" . trim($err2));
    check('log.imposibil-marker-dupa-include', strpos($out2, 'MARKER_AFTER_INCLUDE') !== false,
        'stdout=' . trim($out2));
    check('log.imposibil-nu-a-creat-directorul', !file_exists($badLogDir));
} catch (\Throwable $e) {
    $failures++;
    echo '  [FAIL] excepție în test - ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    remove_tree($logBase);
}

echo "\n" . ($failures === 0 ? 'Toate testele log-dir au trecut.' : "Teste log-dir eșuate: $failures") . "\n";
exit($failures === 0 ? 0 : 1);
