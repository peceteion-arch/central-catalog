#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * CLI de migrare SQLite.
 *
 * Aplică migrările SQL din database/migrations/ și raportează rezultatul.
 *
 * Utilizare:
 *     E:\RUN\php80\php.exe database\migrate.php
 */

require __DIR__ . '/../src/Support/Config.php';
require __DIR__ . '/../src/Database/Connection.php';
require __DIR__ . '/../src/Database/Migrator.php';

use CentralCatalog\Support\Config;
use CentralCatalog\Database\Connection;
use CentralCatalog\Database\Migrator;

echo "SQLite Migration System\n";
echo str_repeat("=", 40) . "\n";

try {
    // Încarcă configurația
    $config = Config::load();

    // Obține calea către baza de date
    $dbPath = $config->get('db_path');

    echo "Database: $dbPath\n";
    echo "App Environment: " . $config->get('env') . "\n";
    echo "\n";

    // Creează conexiunea
    $connection = new Connection($dbPath);

    // Instanțiază migratorul
    $migrator = new Migrator(
        $connection,
        __DIR__ . '/migrations'
    );

    // Execută migrările
    echo "Running migrations...\n\n";

    $executed = $migrator->migrate();

    if (count($executed) > 0) {
        echo "Successfully applied:\n";
        foreach ($executed as $version) {
            echo "  ✓ $version\n";
        }
    } else {
        echo "Database is already up to date.\n";
    }

    echo "\nTotal migrations executed this run: " . count($executed) . "\n";
    $exitCode = 0;

} catch (\Throwable $e) {
    echo "\n[ERROR] Migration failed: " . $e->getMessage() . "\n";
    echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
    $exitCode = 1;
}

exit($exitCode);
