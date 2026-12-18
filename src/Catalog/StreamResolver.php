<?php

declare(strict_types=1);

namespace CentralCatalog\Catalog;

use CentralCatalog\Database\Connection;
use PDO;

/**
 * Alege streamul curent pentru un canal identificat prin public_id.
 *
 * Reguli de alegere (în ordine):
 *   1. status 'ok' și încă valabil (valid_until în viitor sau necunoscut);
 *   2. status 'ok' dar expirat (cel mai bun pariu disponibil; canalul e marcat pentru reîmprospătare);
 *   3. status 'unknown' (necercetat încă; același tratament).
 * Streamurile 'dead', 'blocked', 'decoy' și 'error' nu se servesc niciodată.
 * Între streamuri de același nivel câștigă cel cu last_ok mai recent.
 *
 * Doar canalele văzute de scanner (missing_since NULL) și din surse active participă.
 *
 * Latența contează (playerul așteaptă un redirect): conexiunea folosește un
 * busy_timeout scurt, iar scrierile (marcarea cererii) sunt „best effort".
 */
final class StreamResolver
{
    /** Interval minim (secunde) între două scrieri ale last_requested_at pe același canal. */
    const REQUEST_TOUCH_INTERVAL = 300;

    /** busy_timeout (ms) pentru căile de redirect. */
    const BUSY_TIMEOUT_MS = 1500;

    /** @var PDO */
    private $pdo;

    public function __construct(Connection $connection)
    {
        $this->pdo = $connection->getPdo();
        $this->pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);
    }

    /**
     * @return array{
     *     channel_id: int,
     *     needs_refresh: bool,
     *     last_requested_at: ?string,
     *     stale: bool,
     *     stream: ?array{url: string, referer: ?string}
     * }|null null dacă public_id nu există.
     *
     * @throws \PDOException la baza de date blocată / indisponibilă.
     */
    public function find(string $publicId, ?int $now = null): ?array
    {
        $now = $now ?? time();

        $stmt = $this->pdo->prepare(
            'SELECT id, needs_refresh, last_requested_at FROM channels WHERE public_id = ?'
        );
        $stmt->execute([$publicId]);
        $channel = $stmt->fetch();
        if (!$channel) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            "SELECT ss.url, ss.referer, ss.status, ss.last_ok, ss.valid_until
               FROM source_channels sc
               JOIN sources s ON s.id = sc.source_id AND s.active = 1
               JOIN source_streams ss ON ss.source_channel_id = sc.id
              WHERE sc.channel_id = ?
                AND sc.missing_since IS NULL
                AND ss.status IN ('ok', 'unknown')"
        );
        $stmt->execute([(int)$channel['id']]);
        $best = self::pickBest($stmt->fetchAll(), $now);

        return [
            'channel_id'        => (int)$channel['id'],
            'needs_refresh'     => (int)$channel['needs_refresh'] === 1,
            'last_requested_at' => $channel['last_requested_at'],
            'stale'             => $best === null || $best['tier'] !== 0,
            'stream'            => $best === null ? null : [
                'url'     => $best['url'],
                'referer' => $best['referer'],
            ],
        ];
    }

    /**
     * Marchează cererea. Scrie doar când e nevoie, ca să nu încarce SQLite pe
     * fiecare redirect:
     *  - canal expirat și încă nemarcat -> needs_refresh = 1 (+ last_requested_at);
     *  - altfel, last_requested_at se actualizează cel mult o dată la 5 minute.
     * Orice eroare de scriere este ignorată: redirectul nu trebuie să depindă de ea.
     *
     * @param array $found Rezultatul lui find().
     */
    public function markRequested(array $found, ?int $now = null): void
    {
        $now = $now ?? time();
        $stamp = gmdate('Y-m-d\TH:i:s\Z', $now);

        try {
            if ($found['stale'] && !$found['needs_refresh']) {
                $stmt = $this->pdo->prepare(
                    'UPDATE channels SET needs_refresh = 1, last_requested_at = ? WHERE id = ?'
                );
                $stmt->execute([$stamp, $found['channel_id']]);
                return;
            }

            $last = self::toTimestamp($found['last_requested_at']);
            if ($last === null || ($now - $last) >= self::REQUEST_TOUCH_INTERVAL) {
                $stmt = $this->pdo->prepare('UPDATE channels SET last_requested_at = ? WHERE id = ?');
                $stmt->execute([$stamp, $found['channel_id']]);
            }
        } catch (\PDOException $e) {
            // Best effort.
        }
    }

    /**
     * Alege cel mai bun candidat. Public pentru a putea fi testat fără bază de date.
     *
     * @param array<int, array<string, mixed>> $rows url, referer, status, last_ok, valid_until
     * @return array{url: string, referer: ?string, tier: int}|null
     */
    public static function pickBest(array $rows, int $now): ?array
    {
        $scored = [];

        foreach ($rows as $row) {
            $url = (string)($row['url'] ?? '');
            if (!self::isSafeUrl($url)) {
                continue;
            }

            if (($row['status'] ?? '') === 'ok') {
                $validUntil = self::toTimestamp($row['valid_until'] ?? null);
                $fresh = $validUntil === null || $validUntil > $now;
                $tier = $fresh ? 0 : 1;
            } else {
                $tier = 2;
            }

            $scored[] = [
                'tier'    => $tier,
                'last_ok' => self::toTimestamp($row['last_ok'] ?? null) ?? 0,
                'url'     => $url,
                'referer' => $row['referer'] ?? null,
            ];
        }

        if ($scored === []) {
            return null;
        }

        usort($scored, static function (array $a, array $b): int {
            return [$a['tier'], $b['last_ok']] <=> [$b['tier'], $a['last_ok']];
        });

        $best = $scored[0];

        return ['url' => $best['url'], 'referer' => $best['referer'], 'tier' => $best['tier']];
    }

    /**
     * Doar http/https, fără spații sau caractere de control (se pune în headerul Location).
     */
    private static function isSafeUrl(string $url): bool
    {
        return preg_match('#^https?://[^\x00-\x20\x7F]+$#i', $url) === 1;
    }

    private static function toTimestamp($value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $ts = strtotime($value);

        return $ts === false ? null : $ts;
    }
}
