<?php

declare(strict_types=1);

/**
 * Administrare coduri de invitație (doar din linia de comandă).
 *
 *   php database/invites.php generate [--days=7 | --hours=24]
 *   php database/invites.php list
 *   php database/invites.php revoke <id>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/Support/Config.php';
require __DIR__ . '/../src/Database/Connection.php';
require __DIR__ . '/../src/Auth/InviteService.php';

use CentralCatalog\Auth\InviteService;
use CentralCatalog\Database\Connection;
use CentralCatalog\Support\Config;

$usage = "Utilizare: php database/invites.php generate [--days=N|--hours=N] | list | revoke <id>\n";
$args = array_slice($argv, 1);
$command = array_shift($args);

try {
    $dbPath = Config::load()->get('db_path');
    $service = new InviteService(new Connection($dbPath));

    if ($command === 'generate' && count($args) <= 1) {
        $ttl = InviteService::DEFAULT_TTL;
        if ($args !== []) {
            if (preg_match('/^--(days|hours)=([1-9]\d{0,4})$/D', $args[0], $m) !== 1) {
                fwrite(STDERR, $usage);
                exit(2);
            }
            $ttl = (int)$m[2] * ($m[1] === 'days' ? 86400 : 3600);
        }
        $invite = $service->generate($ttl);
        echo "Baza:    $dbPath\n";
        echo "ID:      {$invite['id']}\nCod:     {$invite['code']}\nExpiră:  {$invite['expires_at']} (UTC)\n";
        echo "Codul nu mai poate fi afișat ulterior.\n";
    } elseif ($command === 'list' && $args === []) {
        foreach ($service->all() as $row) {
            echo "#{$row['id']}  {$row['status']}  creat {$row['created_at']}  expiră {$row['expires_at']}"
                . ($row['email'] !== null ? "  {$row['email']}" : '') . "\n";
        }
    } elseif ($command === 'revoke' && count($args) === 1 && ctype_digit($args[0])) {
        if (!$service->revoke((int)$args[0])) {
            fwrite(STDERR, "Nu există un cod neutilizat și nerevocat cu acest ID.\n");
            exit(1);
        }
        echo "Cod revocat.\n";
    } else {
        fwrite(STDERR, $usage);
        exit(2);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'Eroare: ' . $e->getMessage() . "\n(Ai rulat php database/migrate.php?)\n");
    exit(1);
}
