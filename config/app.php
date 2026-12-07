<?php

/**
 * Aplicația centralizează configurația aici.
 *
 * Nicio taină (token, parolă, cheie API) nu este stocată în acest fișier
 * sau în repository. Valorile implicite sunt sigure pentru dezvoltare locală
 * și pot fi suprascrise prin variabile de mediu.
 */

declare(strict_types=1);

$baseDir = dirname(__DIR__);

// Mediul de execuție: development sau production.
// Pe cPanel/Namecheap, definește APP_ENV=production (ex. prin .htaccess sau
// variabile de mediu). Implicații:
//   - development -> erorile PHP sunt afișate
//   - production  -> erorile nu se afișază, se loguează în var/log/app.log
$appEnv = getenv('APP_ENV');
if ($appEnv !== false) {
    $appEnv = strtolower(trim($appEnv));
}
if (!in_array($appEnv, ['development', 'production'], true)) {
    $appEnv = 'development';
}

// Calea bazei de date SQLite. Îi place în afara directorului public/
// (în var/data) astfel încât să nu fie accesibilă din document root.
// Poate fi suprascrită prin variabila de mediu DB_PATH.
$dbPath = getenv('DB_PATH');
if ($dbPath === false || trim($dbPath) === '') {
    $dbPath = $baseDir . '/var/data/app.sqlite';
} else {
    $dbPath = trim($dbPath);
    // Adăugăm extensia numai dacă lipsește.
    if (strtolower(substr($dbPath, -7)) !== '.sqlite') {
        $dbPath .= '.sqlite';
    }
}

// Directorul de log-uri. În afara public/, scrie doar de către aplicație.
$logDir = getenv('LOG_DIR');
if ($logDir === false || trim($logDir) === '') {
    $logDir = $baseDir . '/var/log';
}

// Secretul pentru autentificarea scannerului.
// Se încarcă în siguranță doar dacă fișierul există; nu este afișat în răspunsuri HTTP.
$scannerToken = null;
$secretsPath = $baseDir . '/config/secrets.php';
if (file_exists($secretsPath)) {
    // Închidem orice eroare de includere sau tip neașteptat.
    $secrets = @include $secretsPath;

    // Verificăm strict cerințele PAS 3D.3.1.
    if (
        is_array($secrets)
        && array_key_exists('scanner_token', $secrets)
        && is_string($secrets['scanner_token'])
        && $secrets['scanner_token'] !== '' // Respinge string gol
        && preg_match('/[\x00-\x20\x7F]/', $secrets['scanner_token']) === 0 // Respinge whitespace/control
    ) {
        $scannerToken = $secrets['scanner_token'];
    }
}

return [
    'env'            => $appEnv,
    'base_path'      => $baseDir,
    'public_path'    => $baseDir . '/public',
    'db_path'        => $dbPath,
    'log_dir'        => $logDir,
    'log_file'       => $logDir . '/app.log',
    'scanner_token'  => $scannerToken,
];
