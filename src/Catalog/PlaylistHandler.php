<?php

declare(strict_types=1);

namespace CentralCatalog\Catalog;

use CentralCatalog\Database\Connection;
use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;

/**
 * Handler pentru GET /playlist.m3u?key=<playlist_key>[&source=<source_key>][&all=1]
 *
 * Generează playlistul master din catalog: pentru fiecare canal, linkul stabil
 * /iptv/<public_id>.m3u8 și refererul streamului ales (același ales de resolver).
 *
 *  - implicit intră doar canalele care au acum un stream utilizabil (ok / unknown);
 *  - all=1 include toate canalele cunoscute (cele fără stream vor da 503 până la
 *    reîmprospătare; cererea lor le pune în coada `wanted`);
 *  - source=<key> restrânge la o sursă (ex. canale_tv_net, tvtun).
 *
 * Canalele dispărute din scanare și sursele inactive nu apar niciodată.
 * Endpointul cere o cheie proprie (`playlist_key` din secrets.php), distinctă de tokenul
 * scannerului; fără cheie configurată este dezactivat.
 */
final class PlaylistHandler
{
    const CONTENT_TYPE = 'audio/x-mpegurl; charset=utf-8';

    /** @var Connection */
    private $connection;

    /** @var string|null */
    private $playlistKey;

    /** @var string|null */
    private $publicBaseUrl;

    public function __construct(Connection $connection, ?string $playlistKey, ?string $publicBaseUrl)
    {
        $this->connection = $connection;
        $this->playlistKey = $playlistKey;
        $this->publicBaseUrl = $publicBaseUrl;
    }

    public function handle(Request $request, ?int $now = null): Response
    {
        if ($this->playlistKey === null) {
            return Response::json(
                ['status' => 'error', 'error' => 'Playlistul este dezactivat: lipsește playlist_key din config/secrets.php.'],
                503,
                ['Cache-Control' => 'no-store']
            );
        }

        $query = $request->getQuery();

        $key = $query['key'] ?? null;
        if (!is_string($key) || !hash_equals($this->playlistKey, $key)) {
            return Response::json(
                ['status' => 'error', 'error' => 'Cheie invalidă.'],
                401,
                ['Cache-Control' => 'no-store']
            );
        }

        $sourceFilter = null;
        if (array_key_exists('source', $query)) {
            $sourceFilter = $query['source'];
            if (!is_string($sourceFilter) || $sourceFilter === '' || strlen($sourceFilter) > 100) {
                return Response::json(['status' => 'error', 'error' => 'source invalid.'], 400);
            }
        }
        $includeAll = isset($query['all']) && $query['all'] === '1';

        $baseUrl = $this->publicBaseUrl ?? $this->deriveBaseUrl($request);
        if ($baseUrl === null) {
            return Response::json(
                ['status' => 'error', 'error' => 'Nu pot determina adresa publică: setează public_base_url în secrets.php.'],
                503,
                ['Cache-Control' => 'no-store']
            );
        }

        try {
            $items = $this->collect($sourceFilter, $includeAll, $now ?? time());
        } catch (\PDOException $e) {
            return Response::json(
                ['status' => 'error', 'error' => 'Server ocupat, reîncearcă mai târziu.'],
                503,
                ['Retry-After' => '5', 'Cache-Control' => 'no-store']
            );
        }

        return Response::text(
            PlaylistBuilder::build($items, $baseUrl),
            self::CONTENT_TYPE,
            200,
            [
                'Cache-Control'       => 'no-store',
                'Content-Disposition' => 'inline; filename="playlist.m3u"',
            ]
        );
    }

    /**
     * @return array<int, array<string, mixed>> elementele pentru PlaylistBuilder
     */
    private function collect(?string $sourceFilter, bool $includeAll, int $now): array
    {
        $pdo = $this->connection->getPdo();
        $sourceSql = $sourceFilter === null ? '' : ' AND s.source_key = ?';
        $params = $sourceFilter === null ? [] : [$sourceFilter];

        // 1. Canalele vizibile: cel puțin o asociere activă, văzută la ultima scanare.
        $stmt = $pdo->prepare(
            "SELECT DISTINCT c.id, c.public_id, c.name, c.tvg_id, c.tvg_name, c.group_name
               FROM channels c
               JOIN source_channels sc ON sc.channel_id = c.id AND sc.missing_since IS NULL
               JOIN sources s ON s.id = sc.source_id AND s.active = 1
              WHERE c.public_id IS NOT NULL" . $sourceSql . "
              ORDER BY LOWER(COALESCE(c.group_name, '')), LOWER(c.name), c.id"
        );
        $stmt->execute($params);
        $channels = $stmt->fetchAll();

        // 2. Candidații de stream, într-o singură interogare, grupați pe canal.
        $stmt = $pdo->prepare(
            "SELECT sc.channel_id, ss.url, ss.referer, ss.status, ss.last_ok, ss.valid_until
               FROM source_channels sc
               JOIN sources s ON s.id = sc.source_id AND s.active = 1
               JOIN source_streams ss ON ss.source_channel_id = sc.id
              WHERE sc.missing_since IS NULL
                AND ss.status IN ('ok', 'unknown')" . $sourceSql
        );
        $stmt->execute($params);
        $byChannel = [];
        foreach ($stmt->fetchAll() as $row) {
            $byChannel[(int)$row['channel_id']][] = $row;
        }

        // 3. Același algoritm de alegere ca la resolver -> refererul corespunde streamului servit.
        $items = [];
        foreach ($channels as $channel) {
            $best = StreamResolver::pickBest($byChannel[(int)$channel['id']] ?? [], $now);
            if ($best === null && !$includeAll) {
                continue;
            }

            $items[] = [
                'public_id'  => $channel['public_id'],
                'name'       => $channel['name'],
                'tvg_id'     => $channel['tvg_id'],
                'tvg_name'   => $channel['tvg_name'],
                'group_name' => $channel['group_name'],
                'referer'    => $best['referer'] ?? null,
            ];
        }

        return $items;
    }

    /**
     * Adresa din cererea curentă (doar plasă de siguranță; recomandat: public_base_url).
     * Host-ul vine din headerul clientului, deci e validat strict.
     */
    private function deriveBaseUrl(Request $request): ?string
    {
        $host = $request->getHeader('Host');
        if ($host === null || preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host) !== 1) {
            return null;
        }

        $scheme = strtolower((string)$request->getHeader('X-Forwarded-Proto')) === 'https' ? 'https' : 'http';

        return $scheme . '://' . $host;
    }
}
