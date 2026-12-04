<?php

declare(strict_types=1);

/**
 * Teste pentru configurația DB_PATH.
 *
 * Rulează cu PHP CLI:
 *     E:\RUN\php80\php.exe tests\config-dbpath.php
 *
 * Verifică real că logica din config/app.php:
 *  - folosește implicitul var/data/app.sqlite când DB_PATH este absent;
 *  - adaugă extensia .sqlite doar când lipsește;
 *  - nu duce la .sqlite.sqlite;
 *  - păstrează absolutele și nu schimba extensii neașteptate.
 */

$baseDir = dirname(__DIR__);

function run_config_dbpath(string $dbPathEnv): array
{
    global $baseDir;
    putenv('DB_PATH=' . $dbPathEnv);
    // Configurația se recărește ca să reflecte variabila de mediu.
    $config = require $baseDir . '/config/app.php';
    putenv('DB_PATH');
    return $config;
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

// 1. DB_PATH absent → implicitul exact.
$c = run_config_dbpath('');
$expectedDefault = $baseDir . '/var/data/app.sqlite';
check('dbPath.absent-foloseste-implicitul', $c['db_path'] === $expectedDefault,
    'db_path=' . $c['db_path']);

// 2. DB_PATH cu extensia .sqlite → nu se adaugă a doua oară.
$c = run_config_dbpath('C:/db/test.sqlite');
check('dbPath.cu-extensie-se-adauga-odata', $c['db_path'] === 'C:/db/test.sqlite',
    'db_path=' . $c['db_path']);

// 3. DB_PATH cu extensie .sqlite (varianta cu slash invers).
$c = run_config_dbpath('C:\\db\\test.sqlite');
check('dbPath.cu-extensie-bash', $c['db_path'] === 'C:\db\test.sqlite',
    'db_path=' . $c['db_path']);

// 4. DB_PATH fără extensie → se adaugă .sqlite o singură dată.
$c = run_config_dbpath('C:/db/test');
check('dbPath.fara-extensie', $c['db_path'] === 'C:/db/test.sqlite',
    'db_path=' . $c['db_path']);

// 5. Nu apare niciodată .sqlite.sqlite.
$bad = [];
foreach (['C:/db/a', 'C:/db/a.sqlite', '/srv/app/'] as $env) {
    $c = run_config_dbpath($env);
    if (strpos($c['db_path'], '.sqlite.sqlite') !== false) {
        $bad[] = $env;
    }
}
check('dbPath.nu-are-dublura-sqlite-sqlite', $bad === [], 'envuri: ' . implode(', ', $bad));

// 6. Extensia se adaugă doar dacă nu se termină cu .sqlite.
$c = run_config_dbpath('/data/mydb.db');
check('dbPath.extensie-fara-sqlite-adauga', $c['db_path'] === '/data/mydb.db.sqlite',
    'db_path=' . $c['db_path']);

// 7. Calea absolută rămâne absolută.
$c = run_config_dbpath('D:\\projects\\central\\db.sqlite');
check('dbPath.absoluta-rasemara', $c['db_path'] === 'D:\projects\central\db.sqlite',
    'db_path=' . $c['db_path']);

echo "──────────────────────────────\n";
echo 'Total: ' . 7 . "   FAIL: " . $fail . "\n";
echo "──────────────────────────────\n";

exit($fail === 0 ? 0 : 1);
