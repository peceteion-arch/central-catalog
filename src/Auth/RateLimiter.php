<?php

declare(strict_types=1);

namespace CentralCatalog\Auth;

use CentralCatalog\Database\Connection;

/**
 * Cel mult MAX_ATTEMPTS încercări nereușite per client în fereastra WINDOW.
 */
final class RateLimiter
{
    const MAX_ATTEMPTS = 5;
    const WINDOW = 900;

    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /** IPv6 se grupează pe /64 (un client are de regulă tot prefixul). */
    public static function clientHash(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            $ip = bin2hex(substr($packed, 0, 8));
        }

        return hash('sha256', $ip);
    }

    /**
     * Rezervă atomic o încercare înainte de verificarea codului.
     *
     * @return int|null id-ul rezervării; null dacă limita e atinsă
     */
    public function reserve(string $ip, ?int $now = null): ?int
    {
        $pdo = $this->connection->getPdo();
        $now = $now ?? time();
        $client = self::clientHash($ip);

        return Transaction::immediate($pdo, function () use ($pdo, $client, $now): ?int {
            $pdo->prepare('DELETE FROM registration_attempts WHERE attempted_at <= ?')
                ->execute([$now - self::WINDOW]);
            $count = $pdo->prepare('SELECT COUNT(*) FROM registration_attempts WHERE client_hash = ?');
            $count->execute([$client]);
            $total = (int)$count->fetchColumn();
            $count->closeCursor();
            if ($total >= self::MAX_ATTEMPTS) {
                return null;
            }
            $pdo->prepare('INSERT INTO registration_attempts (client_hash, attempted_at) VALUES (?, ?)')
                ->execute([$client, $now]);

            return (int)$pdo->lastInsertId();
        });
    }

    /** O înregistrare reușită nu consumă din limită. */
    public function release(int $id): void
    {
        $this->connection->getPdo()->prepare('DELETE FROM registration_attempts WHERE id = ?')->execute([$id]);
    }
}
