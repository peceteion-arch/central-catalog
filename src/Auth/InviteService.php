<?php

declare(strict_types=1);

namespace CentralCatalog\Auth;

use CentralCatalog\Database\Connection;

/**
 * Coduri de invitație: generare, revocare, listare. Codul în clar există doar la generare.
 * Codul NU este token de autentificare sau de playlist: folosește doar la crearea contului.
 */
final class InviteService
{
    const DEFAULT_TTL = 604800;       // 7 zile
    const MAX_TTL     = 31536000;     // 365 zile

    private Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    public static function timestamp(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /** Hash-ul codului așa cum l-a tastat utilizatorul; null dacă formatul e greșit. */
    public static function hashCode(string $input): ?string
    {
        $code = strtolower((string)preg_replace('/[\s\-]+/', '', $input));

        return preg_match('/^[a-f0-9]{32}$/D', $code) === 1 ? hash('sha256', $code) : null;
    }

    /** @return array{id: int, code: string, expires_at: string} */
    public function generate(int $ttlSeconds = self::DEFAULT_TTL, ?int $now = null): array
    {
        if ($ttlSeconds < 1 || $ttlSeconds > self::MAX_TTL) {
            throw new \InvalidArgumentException('Expirare invalidă (maximum 365 de zile).');
        }
        $now = $now ?? time();
        $raw = bin2hex(random_bytes(16)); // 128 de biți
        $expires = self::timestamp($now + $ttlSeconds);

        $pdo = $this->connection->getPdo();
        $pdo->prepare('INSERT INTO invite_codes (code_hash, created_at, expires_at) VALUES (?, ?, ?)')
            ->execute([hash('sha256', $raw), self::timestamp($now), $expires]);

        return [
            'id'         => (int)$pdo->lastInsertId(),
            'code'       => implode('-', str_split($raw, 8)),
            'expires_at' => $expires,
        ];
    }

    /** Revocă doar un cod neutilizat și nerevocat. */
    public function revoke(int $id, ?int $now = null): bool
    {
        $stmt = $this->connection->getPdo()->prepare(
            'UPDATE invite_codes SET revoked_at = ? WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL'
        );
        $stmt->execute([self::timestamp($now ?? time()), $id]);

        return $stmt->rowCount() === 1;
    }

    /** @return array<int, array<string, mixed>> status: disponibil | utilizat | expirat | revocat */
    public function all(?int $now = null): array
    {
        $stmt = $this->connection->getPdo()->prepare(
            "SELECT i.id, i.created_at, i.expires_at, i.used_at, i.revoked_at, u.email,
                    CASE WHEN i.used_at IS NOT NULL THEN 'utilizat'
                         WHEN i.revoked_at IS NOT NULL THEN 'revocat'
                         WHEN i.expires_at <= ? THEN 'expirat'
                         ELSE 'disponibil' END AS status
               FROM invite_codes i
               LEFT JOIN users u ON u.id = i.used_by_user_id
              ORDER BY i.id"
        );
        $stmt->execute([self::timestamp($now ?? time())]);

        return $stmt->fetchAll();
    }
}
