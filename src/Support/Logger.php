<?php

declare(strict_types=1);

namespace CentralCatalog\Support;

/**
 * Configurează logarea aplicației.
 */
class Logger
{
    public static function configure(string $logFile): void
    {
        $logDir = dirname($logFile);
        if (!is_dir($logDir) && !@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
            // Dacă nu putem crea directorul, nu blocăm aplicația.
            return;
        }

        ini_set('log_errors', 'On');
        ini_set('error_log', $logFile);
    }
}
