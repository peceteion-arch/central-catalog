<?php

declare(strict_types=1);

/**
 * Fixture pentru log-dir.php: include front controller-ul real, scrie o
 * linie în log și emite un marker după include.
 */

require dirname(__DIR__, 2) . '/public/index.php';

error_log('log-dir-test-marker');
echo "\nMARKER_AFTER_INCLUDE\n";
