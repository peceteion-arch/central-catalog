<?php

/**
 * Aplicația centralizează configurația aici.
 *
 * Nicio taină (token, parolă, cheie API) nu este stocată în acest fișier
 * sau în repository. Valorile implicite sunt sigure pentru dezvoltare locală
 * și pot fi suprascrise prin variabile de mediu.
 */

declare(strict_types=1);

use CentralCatalog\Support\Config;

$baseDir = dirname(__DIR__);

// Încarcă clasa Config dacă nu este încă disponibile (de exemplu, când
// acest fișier este includeat direct dintr-un context fără autoloader).
if (!class_exists(Config::class)) {
    require $baseDir . '/src/Support/Config.php';
}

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
$secretsPath = getenv('SECRETS_FILE');
if ($secretsPath === false || !is_file($secretsPath)) {
    $secretsPath = $baseDir . '/config/secrets.php';
}
$scannerToken = Config::loadScannerToken($secretsPath);

// Cheia care protejează GET /playlist.m3u (diferită de tokenul scannerului).
// Fără ea, endpointul de playlist este dezactivat.
$playlistKey = Config::loadSecret($secretsPath, 'playlist_key');

// Adresa publică folosită în linkurile din playlist (ex. https://e-redus.app).
// Opțională: variabila de mediu PUBLIC_BASE_URL sau cheia public_base_url din secrets.php.
$publicBaseUrl = getenv('PUBLIC_BASE_URL');
if ($publicBaseUrl === false || trim($publicBaseUrl) === '') {
    $publicBaseUrl = Config::loadSecret($secretsPath, 'public_base_url');
}
$publicBaseUrl = is_string($publicBaseUrl) ? rtrim(trim($publicBaseUrl), '/') : null;
if ($publicBaseUrl !== null && preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?$#', $publicBaseUrl) !== 1) {
    $publicBaseUrl = null;
}

return [
    'env'            => $appEnv,
    'base_path'      => $baseDir,
    'public_path'    => $baseDir . '/public',
    'db_path'        => $dbPath,
    'log_dir'        => $logDir,
    'log_file'       => $logDir . '/app.log',
    'scanner_token'  => $scannerToken,
    'playlist_key'   => $playlistKey,
    'public_base_url' => $publicBaseUrl,
];
