<?php

declare(strict_types=1);

/**
 * Fixture pentru testul HTTP 500. Rulează ca router script al serverului
 * built-in PHP. NU este o rută publică: nu se află sub public/.
 *
 * Folosește handlerul REAL al aplicației (CentralCatalog\Http\ExceptionHandler),
 * înregistrat exact ca în public/index.php, apoi aruncă o excepție cu detalii
 * interne care nu trebuie să ajungă la client.
 */

$baseDir = dirname(__DIR__, 2);

spl_autoload_register(function (string $class) use ($baseDir): void {
    if (strpos($class, 'CentralCatalog\\') !== 0) {
        return;
    }
    $relative = substr($class, strlen('CentralCatalog\\'));
    $file = $baseDir . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use CentralCatalog\Http\ExceptionHandler;
use CentralCatalog\Support\Config;
use CentralCatalog\Support\Logger;

$config = Config::load();
error_reporting(E_ALL);
Logger::configure($config->get('log_file'));
ini_set('display_errors', $config->get('env') === 'production' ? 'Off' : 'On');

set_exception_handler([ExceptionHandler::class, 'handle']);

throw new \RuntimeException('SECRET-INTERNAL-DETAIL C:\\secret\\path\\db.sqlite /srv/private/app.sqlite');
