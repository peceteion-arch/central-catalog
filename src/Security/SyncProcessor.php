<?php

declare(strict_types=1);

namespace CentralCatalog\Security;

use CentralCatalog\Database\Connection;

/**
 * Procesoarea sincronizării scannerului în baza de date.
 */
class SyncProcessor
{
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Procesează un payload validat.
     *
     * @param array $data Payloadul validat de PayloadValidator.
     * @return array<string, mixed> Rezultatul procesării.
     */
    public function process(array $data): array
    {
        $pdo = $this->connection->getPdo();
        $sourceKey = $data['source']['key'];
        $scanId = $data['scan_id'];
        $txActive = false;

        try {
            // Asigură busy_timeout pentru shared hosting (10 secunde).
            $pdo->exec('PRAGMA busy_timeout = 10000;');
            // BEGIN IMMEDIATE acquirează un lock de scriere imediat, prevenind race-urile.
            $pdo->exec('BEGIN IMMEDIATE');
            $txActive = true;

            // 1. Verificăm idempotența INSIDE tranzacției protejate.
            $stmt = $pdo->prepare('SELECT id FROM sources WHERE source_key = ?');
            $stmt->execute([$sourceKey]);
            $sourceRow = $stmt->fetch();

            if ($sourceRow) {
                $stmt = $pdo->prepare('SELECT id FROM scan_runs WHERE source_id = ? AND scan_id = ?');
                $stmt->execute([$sourceRow['id'], $scanId]);
                if ($stmt->fetch()) {
                    // Scanarea a fost deja procesată -> nu executăm nicio modificare.
                    $pdo->exec('ROLLBACK');
                    $txActive = false;
                    return [
                        'duplicate' => true,
                        'source' => $sourceKey,
                        'scan_id' => $scanId,
                        'channels_received' => 0,
                        'streams_received' => 0,
                    ];
                }
            }

            // 2. Upsert sursă.
            $sourceId = $this->upsertSource($pdo, $data['source']);

            // 3. Procesăm canalele.
            // Întâi toate asocierile, apoi scrierile: rezultatul nu depinde de ordinea canalelor.
            [$matches, $protectedIds] = $this->matchChannels($pdo, $sourceId, $data['channels']);

            $totalStreams = 0;
            $ambiguous = 0;
            $seenAssocIds = $protectedIds;
            foreach ($data['channels'] as $index => $channel) {
                if ($matches[$index] === false) {
                    $ambiguous++;
                    continue;
                }
                $seenAssocIds[] = $this->processChannel($pdo, $sourceId, $channel, $matches[$index]);
                $totalStreams += count($channel['streams'] ?? []);
            }

            // 4. Marcăm ca lipsă asocierile sursei care nu au fost regăsite în payload.
            $this->markMissingChannels($pdo, $sourceId, $seenAssocIds);

            // 5. Înregistram scan_run.
            try {
                $this->insertScanRun($pdo, $sourceId, $data, count($data['channels']), $totalStreams);
            } catch (\PDOException $e) {
                $pdo->exec('ROLLBACK');
                $txActive = false;
                // Doar conflictul de UNICAT pe scan_runs este un indiciu de retransmitere concurentă.
                $sqlState = $e->getCode();
                $msg = $e->getMessage();
                if ($sqlState === '23000' && stripos($msg, 'UNIQUE') !== false && (stripos($msg, 'scan_runs') !== false || stripos($msg, 'source_id') !== false)) {
                    return [
                        'duplicate' => true,
                        'source' => $sourceKey,
                        'scan_id' => $scanId,
                        'channels_received' => 0,
                        'streams_received' => 0,
                    ];
                }
                throw $e;
            }

            // Commit tranzacția.
            $pdo->exec('COMMIT');
            $txActive = false;

            return [
                'duplicate' => false,
                'source' => $sourceKey,
                'scan_id' => $scanId,
                'channels_received' => count($data['channels']),
                'streams_received' => $totalStreams,
            ] + ($ambiguous > 0 ? ['ambiguous_channels' => $ambiguous] : []);
        } catch (\PDOException $e) {
            if ($txActive) {
                @$pdo->exec('ROLLBACK');
                $txActive = false;
            }

            $msg = $e->getMessage();
            // SQLITE_BUSY / database is locked -> eroare controlată, NU duplicat.
            if (stripos($msg, 'database is locked') !== false || stripos($msg, 'database table is locked') !== false) {
                return [
                    'error' => 'database_locked',
                    'source' => $sourceKey,
                    'scan_id' => $scanId,
                    'message' => $msg,
                ];
            }

            throw $e;
        } catch (\Throwable $e) {
            if ($txActive) {
                @$pdo->exec('ROLLBACK');
                $txActive = false;
            }
            throw $e;
        }
    }


    /**
     * Creează sau actualizează sursa.
     */
    private function upsertSource(\PDO $pdo, array $source): int
    {
        $key = $source['key'];
        $name = $source['name'];
        $type = $source['type'];

        $stmt = $pdo->prepare('SELECT id FROM sources WHERE source_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        if ($row) {
            $stmt = $pdo->prepare('UPDATE sources SET name = ?, type = ?, updated_at = datetime(\'now\', \'utc\') WHERE id = ?');
            $stmt->execute([$name, $type, $row['id']]);
            return (int)$row['id'];
        }

        $stmt = $pdo->prepare('INSERT INTO sources (source_key, name, type) VALUES (?, ?, ?)');
        $stmt->execute([$key, $name, $type]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * Găsește asocierea fiecărui canal din payload.
     *
     * Cu UUID: (source_id, source_channel_id); altfel asocierea legacy fără UUID cu aceeași
     * cheie, care primește UUID-ul; altfel canal nou.
     * Fără UUID (payload legacy): cheia locală, numai dacă indică o singură asociere.
     *
     * @return array{0: array<int, array<string, mixed>|null|false>, 1: int[]}
     *         [index canal => asociere | null (nouă) | false (ambiguu, se ignoră)],
     *         id-urile asocierilor ambigue, care nu trebuie marcate lipsă.
     */
    private function matchChannels(\PDO $pdo, int $sourceId, array $channels): array
    {
        $byUuid = $pdo->prepare(
            'SELECT id, channel_id FROM source_channels WHERE source_id = ? AND source_channel_id = ?'
        );
        $legacyByKey = $pdo->prepare(
            'SELECT id, channel_id FROM source_channels
              WHERE source_id = ? AND source_channel_key = ? AND source_channel_id IS NULL'
        );
        $anyByKey = $pdo->prepare(
            'SELECT id, channel_id FROM source_channels WHERE source_id = ? AND source_channel_key = ?'
        );

        $matches = [];
        $claimed = [];
        $protectedIds = [];
        $newKeys = [];   // cheie => câte canale cu UUID necunoscut o folosesc

        // 1. Potrivirile exacte după UUID au prioritate.
        foreach ($channels as $index => $channel) {
            $matches[$index] = null;
            if (!isset($channel['source_channel_id'])) {
                continue;
            }
            $byUuid->execute([$sourceId, strtolower($channel['source_channel_id'])]);
            $row = $byUuid->fetch();
            $byUuid->closeCursor();
            if ($row) {
                $matches[$index] = $row;
                $claimed[$row['id']] = true;
            } else {
                $key = $channel['source_channel_key'];
                $newKeys[$key] = ($newKeys[$key] ?? 0) + 1;
            }
        }

        // 2. Restul, după cheia locală.
        foreach ($channels as $index => $channel) {
            if ($matches[$index] !== null) {
                continue;
            }
            $key = $channel['source_channel_key'];

            if (isset($channel['source_channel_id'])) {
                // Dacă doi pretendenți au aceeași cheie, niciunul nu moștenește canalul vechi.
                if ($newKeys[$key] === 1) {
                    $legacyByKey->execute([$sourceId, $key]);
                    $matches[$index] = $legacyByKey->fetch() ?: null;
                    $legacyByKey->closeCursor();
                }
                continue;
            }

            $anyByKey->execute([$sourceId, $key]);
            $rows = array_values(array_filter(
                $anyByKey->fetchAll(),
                static function (array $row) use ($claimed): bool {
                    return !isset($claimed[$row['id']]);
                }
            ));
            if (count($rows) === 1) {
                $matches[$index] = $rows[0];
            } elseif (count($rows) > 1) {
                $matches[$index] = false;
                foreach ($rows as $row) {
                    $protectedIds[] = (int)$row['id'];
                }
            }
        }

        return [$matches, $protectedIds];
    }

    /**
     * Procesează un canal: creează/actualizează canal central, asociere și streamuri.
     *
     * @param array<string, mixed>|null $assoc Asocierea găsită sau null pentru una nouă.
     * @return int id-ul asocierii (source_channels.id).
     */
    private function processChannel(\PDO $pdo, int $sourceId, array $channel, ?array $assoc): int
    {
        $channelKey = $channel['source_channel_key'];
        $uuid = isset($channel['source_channel_id']) ? strtolower($channel['source_channel_id']) : null;
        $now = gmdate('Y-m-d H:i:s');
        $embedUrl = $channel['embed_url'] ?? null;
        $refreshEveryMin = isset($channel['refresh_every_min']) ? (int)$channel['refresh_every_min'] : null;

        if ($assoc) {
            // Asocierea există: actualizăm canalul central legat de ea și asocierea.
            $assocId = (int)$assoc['id'];
            $channelId = (int)$assoc['channel_id'];
            $this->updateCentralChannel($pdo, $channelId, $channel);

            // COALESCE: un payload legacy nu șterge UUID-ul deja atașat.
            $stmt = $pdo->prepare(
                'UPDATE source_channels SET source_channel_key = ?, source_channel_id = COALESCE(?, source_channel_id), embed_url = ?, last_seen_at = ?, missing_since = NULL, refresh_every_min = ?, updated_at = datetime(\'now\', \'utc\') WHERE id = ?'
            );
            $stmt->execute([$channelKey, $uuid, $embedUrl, $now, $refreshEveryMin, $assocId]);
        } else {
            // Asocierea nu există: creăm canalul central și asocierea.
            $channelId = $this->createCentralChannel($pdo, $channel);

            $stmt = $pdo->prepare(
                'INSERT INTO source_channels (source_id, channel_id, source_channel_key, source_channel_id, embed_url, last_seen_at, missing_since, refresh_every_min) VALUES (?, ?, ?, ?, ?, ?, NULL, ?)'
            );
            $stmt->execute([$sourceId, $channelId, $channelKey, $uuid, $embedUrl, $now, $refreshEveryMin]);
            $assocId = (int)$pdo->lastInsertId();
        }

        // 3. Procesăm streamurile.
        foreach ($channel['streams'] ?? [] as $stream) {
            $this->upsertStream($pdo, $assocId, $stream, $refreshEveryMin);
        }

        // Scannerul a tratat canalul (a trimis starea lui actuală): cererea de
        // reîmprospătare e îndeplinită. Dacă streamul e tot mort, următoarea cerere
        // pe linkul stabil îl va marca din nou.
        $stmt = $pdo->prepare('UPDATE channels SET needs_refresh = 0 WHERE id = ? AND needs_refresh = 1');
        $stmt->execute([$channelId]);

        return $assocId;
    }

    /**
     * Creează un canal central nou.
     */
    private function createCentralChannel(\PDO $pdo, array $channel): int
    {
        $name = $channel['name'];
        $tvgId = $channel['tvg_id'] ?? null;
        $tvgName = $channel['tvg_name'] ?? null;
        $groupName = $channel['group'] ?? null;

        $stmt = $pdo->prepare('INSERT INTO channels (name, tvg_id, tvg_name, group_name) VALUES (?, ?, ?, ?)');
        $stmt->execute([$name, $tvgId, $tvgName, $groupName]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * Actualizează un canal central existent (prin id-ul legat de asociere).
     */
    private function updateCentralChannel(\PDO $pdo, int $channelId, array $channel): void
    {
        $name = $channel['name'];
        $tvgId = $channel['tvg_id'] ?? null;
        $tvgName = $channel['tvg_name'] ?? null;
        $groupName = $channel['group'] ?? null;

        $stmt = $pdo->prepare(
            'UPDATE channels SET name = ?, tvg_id = ?, tvg_name = ?, group_name = ?, updated_at = datetime(\'now\', \'utc\') WHERE id = ?'
        );
        $stmt->execute([$name, $tvgId, $tvgName, $groupName, $channelId]);
    }

    /**
     * Creează sau actualizează un stream.
     */
    private function upsertStream(\PDO $pdo, int $assocId, array $stream, ?int $refreshEveryMin = null): void
    {
        $url = $stream['url'];
        $referer = $stream['referer'] ?? null;
        $status = $stream['status'] ?? 'unknown';
        $detail = $stream['detail'] ?? null;
        $foundAt = $stream['found_at'] ?? null;
        $lastCheck = $stream['last_check'] ?? null;
        $lastOk = $stream['last_ok'] ?? null;
        $validUntil = self::computeValidUntil($stream, $refreshEveryMin);

        // Caută streamul existent prin (source_channel_id = id-ul asocierii, url).
        $stmt = $pdo->prepare('SELECT id FROM source_streams WHERE source_channel_id = ? AND url = ?');
        $stmt->execute([$assocId, $url]);
        $row = $stmt->fetch();

        if ($row) {
            $stmt = $pdo->prepare(
                'UPDATE source_streams SET referer = ?, status = ?, detail = ?, found_at = ?, last_check = ?, last_ok = ?, valid_until = ?, updated_at = datetime(\'now\', \'utc\') WHERE id = ?'
            );
            $stmt->execute([$referer, $status, $detail, $foundAt, $lastCheck, $lastOk, $validUntil, $row['id']]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO source_streams (source_channel_id, url, referer, status, detail, found_at, last_check, last_ok, valid_until) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$assocId, $url, $referer, $status, $detail, $foundAt, $lastCheck, $lastOk, $validUntil]);
        }
    }

    /**
     * Până când se presupune că un stream 'ok' funcționează (UTC, ISO 8601 cu Z).
     *
     *  - stream care nu e 'ok'                -> NULL
     *  - valid_until trimis explicit          -> acela, normalizat în UTC (ex. expirarea citită din URL)
     *  - altfel, dacă scannerul dă intervalul -> baza (last_check, altfel last_ok, altfel acum)
     *                                            + interval + marjă (25%, minim 2 minute)
     *  - fără nicio informație                -> NULL (se consideră proaspăt)
     */
    private static function computeValidUntil(array $stream, ?int $refreshEveryMin): ?string
    {
        if (($stream['status'] ?? 'unknown') !== 'ok') {
            return null;
        }

        if (!empty($stream['valid_until']) && is_string($stream['valid_until'])) {
            $explicit = strtotime($stream['valid_until']);
            return $explicit === false ? null : gmdate('Y-m-d\TH:i:s\Z', $explicit);
        }

        if ($refreshEveryMin === null) {
            return null;
        }

        $baseTs = time();
        foreach (['last_check', 'last_ok'] as $field) {
            if (!empty($stream[$field]) && is_string($stream[$field])) {
                $parsed = strtotime($stream[$field]);
                if ($parsed !== false) {
                    $baseTs = $parsed;
                    break;
                }
            }
        }

        $window = $refreshEveryMin * 60;
        $margin = max(120, (int)round($window * 0.25));

        return gmdate('Y-m-d\TH:i:s\Z', $baseTs + $window + $margin);
    }

    /**
     * Marchează ca lipsă asocierile sursei care nu au fost regăsite în payload.
     *
     * Se compară id-urile asocierilor potrivite (după UUID, respectiv după cheie la payloadurile
     * legacy), deci două asocieri cu aceeași cheie sunt tratate separat.
     *
     * @param int[] $seenAssocIds listă goală = toate asocierile sursei lipsesc.
     */
    private function markMissingChannels(\PDO $pdo, int $sourceId, array $seenAssocIds): void
    {
        $sql = "UPDATE source_channels SET missing_since = datetime('now', 'utc')
                WHERE source_id = ? AND missing_since IS NULL";
        if ($seenAssocIds !== []) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($seenAssocIds), '?')) . ')';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$sourceId], $seenAssocIds));
    }

    /**
     * Înregistrează scan_run.
     */
    private function insertScanRun(\PDO $pdo, int $sourceId, array $data, int $channelCount, int $streamCount): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
            'INSERT INTO scan_runs (source_id, scan_id, schema_version, scanner_version, started_at, finished_at, received_at, channel_count, stream_count)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $sourceId,
            $data['scan_id'],
            $data['schema_version'],
            $data['scanner_version'],
            $data['started_at'],
            $data['finished_at'] ?? null,
            $now,
            $channelCount,
            $streamCount,
        ]);
    }
}
