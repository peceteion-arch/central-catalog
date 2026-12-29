<?php

declare(strict_types=1);

namespace CentralCatalog\Catalog;

use CentralCatalog\Database\Connection;
use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;
use CentralCatalog\Security\ScannerAuthenticator;

/**
 * Handler pentru GET /api/scanner/wanted.
 *
 * Scannerul (în spatele NAT-ului) interoghează periodic această listă: canalele
 * pe care cineva le-a cerut prin /iptv/{public_id}.m3u8 când streamul era
 * expirat sau lipsea. Le reîmprospătează și trimite rezultatul prin
 * POST /api/scanner/sync; SyncProcessor curăță apoi marcajul needs_refresh.
 *
 * Query opțional:
 *   source=<source_key>  doar canalele acelei surse (ex. embed / tvtun)
 *   limit=<1..200>       implicit 50
 *
 * Citirea nu modifică nimic: dacă scannerul pică, următorul apel primește aceeași listă.
 */
final class WantedHandler
{
    const DEFAULT_LIMIT = 50;
    const MAX_LIMIT = 200;

    /** @var ScannerAuthenticator */
    private $authenticator;

    /** @var Connection */
    private $connection;

    public function __construct(ScannerAuthenticator $authenticator, Connection $connection)
    {
        $this->authenticator = $authenticator;
        $this->connection = $connection;
    }

    public function handle(Request $request): Response
    {
        $authResponse = $this->authenticator->authenticate($request);
        if ($authResponse !== null) {
            return $authResponse;
        }

        $query = $request->getQuery();

        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $query)) {
            $raw = $query['limit'];
            if (!is_string($raw) || preg_match('/^\d{1,3}$/', $raw) !== 1
                || (int)$raw < 1 || (int)$raw > self::MAX_LIMIT) {
                return Response::json(
                    ['status' => 'error', 'error' => 'limit invalid (1-' . self::MAX_LIMIT . ').'],
                    400
                );
            }
            $limit = (int)$raw;
        }

        $sql = "SELECT c.public_id, c.name, c.last_requested_at,
                       s.source_key, sc.source_channel_key, sc.source_channel_id, sc.embed_url
                  FROM channels c
                  JOIN source_channels sc ON sc.channel_id = c.id AND sc.missing_since IS NULL
                  JOIN sources s ON s.id = sc.source_id AND s.active = 1
                 WHERE c.needs_refresh = 1";
        $params = [];

        if (array_key_exists('source', $query)) {
            $source = $query['source'];
            if (!is_string($source) || $source === '' || strlen($source) > 100) {
                return Response::json(['status' => 'error', 'error' => 'source invalid.'], 400);
            }
            $sql .= ' AND s.source_key = ?';
            $params[] = $source;
        }

        $sql .= ' ORDER BY c.last_requested_at DESC, c.id ASC LIMIT ' . $limit;

        try {
            $stmt = $this->connection->getPdo()->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
        } catch (\PDOException $e) {
            return Response::json(
                ['status' => 'error', 'error' => 'Server ocupat, reîncearcă mai târziu.'],
                503
            );
        }

        $channels = [];
        foreach ($rows as $row) {
            $channels[] = [
                'public_id'          => $row['public_id'],
                'name'               => $row['name'],
                'source'             => $row['source_key'],
                'source_channel_key' => $row['source_channel_key'],
                'source_channel_id'  => $row['source_channel_id'],
                'embed_url'          => $row['embed_url'],
                'last_requested_at'  => $row['last_requested_at'],
            ];
        }

        return Response::json([
            'status'       => 'ok',
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'count'        => count($channels),
            'channels'     => $channels,
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
