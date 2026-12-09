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

        // Folosim BEGIN IMMEDIATE pentru a obține blocarea necesară înainte de verificarea (source_id, scan_id).
        // În PHP 8.0.30 și SQLite 3.33, exec('BEGIN IMMEDIATE') este sigur și compatibil cu PDO.
        // Tranzacția este gestionată explicit: commit sau rollBack, fără a afecta tranzacții externe.
        $pdo->exec('BEGIN IMMEDIATE');

        try {
            // 1. Verificăm idempotența INSIDE tranzacției protejate.
            $stmt = $pdo->prepare('SELECT id FROM sources WHERE source_key = ?');
            $stmt->execute([$sourceKey]);
            $sourceRow = $stmt->fetch();

            if ($sourceRow) {
                $stmt = $pdo->prepare('SELECT id FROM scan_runs WHERE source_id = ? AND scan_id = ?');
                $stmt->execute([$sourceRow['id'], $scanId]);
                if ($stmt->fetch()) {
                    // Scanarea a fost deja procesată -> nu executăm nicio modificare, doar închidem tranzacția.
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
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
            $totalStreams = 0;
            $channelKeys = [];
            foreach ($data['channels'] as $channel) {
                $streamCount = $this->processChannel($pdo, $sourceId, $channel);
                $totalStreams += $streamCount;
                $channelKeys[] = $channel['source_channel_key'];
            }

            // 4. Marcăm canalele lipsă pentru această sursă.
            $this->markMissingChannels($pdo, $sourceId, $channelKeys);

            // 5. Înregistram scan_run.
            try {
                $this->insertScanRun($pdo, $sourceId, $data, count($data['channels']), $totalStreams);
            } catch (\PDOException $e) {
                // Doar conflictul de UNICAT pe scan_runs este un indiciu de retransmitere concurentă.
                // Nu tratăm orice SQLITE_BUSY ca duplicat; doar constraint-ul pe (source_id, scan_id).
                $sqlState = $e->getCode();
                $msg = $e->getMessage();
                if ($sqlState === '23000' && stripos($msg, 'UNIQUE') !== false) {
                    // Transacția a eșuat; o anulăm și marcăm ca duplicat.
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    return [
                        'duplicate' => true,
                        'source' => $sourceKey,
                        'scan_id' => $scanId,
                        'channels_received' => 0,
                        'streams_received' => 0,
                    ];
                }
                // Alte erori (inclusiv SQLITE_BUSY) -> reîncearcă sau aruncă eroare controlată.
                // Pentru SQLITE_BUSY, nu putem fi siguri că este un duplicat, deci aruncăm.
                throw $e;
            }

            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            return [
                'duplicate' => false,
                'source' => $sourceKey,
                'scan_id' => $scanId,
                'channels_received' => count($data['channels']),
                'streams_received' => $totalStreams,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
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
     * Procesează un canal: creează/actualizează canal central, asociere și streamuri.
     *
     * @return int Numărul de streamuri procesate.
     */
    private function processChannel(\PDO $pdo, int $sourceId, array $channel): int
    {
        $channelKey = $channel['source_channel_key'];
        $now = gmdate('Y-m-d H:i:s');
        $embedUrl = $channel['embed_url'] ?? null;

        // 1. Căutăm asocierea existentă pentru (source_id, source_channel_key).
        $stmt = $pdo->prepare('SELECT id, channel_id FROM source_channels WHERE source_id = ? AND source_channel_key = ?');
        $stmt->execute([$sourceId, $channelKey]);
        $assoc = $stmt->fetch();

        if ($assoc) {
            // Asocierea există: actualizăm canalul central legat de ea și asocierea.
            $channelId = (int)$assoc['channel_id'];
            $this->updateCentralChannel($pdo, $channelId, $channel);

            $stmt = $pdo->prepare(
                'UPDATE source_channels SET embed_url = ?, last_seen_at = ?, missing_since = NULL, updated_at = datetime(\'now\', \'utc\') WHERE id = ?'
            );
            $stmt->execute([$embedUrl, $now, $assoc['id']]);
        } else {
            // Asocierea nu există: creăm canalul central și asocierea.
            $channelId = $this->createCentralChannel($pdo, $channel);

            $stmt = $pdo->prepare(
                'INSERT INTO source_channels (source_id, channel_id, source_channel_key, embed_url, last_seen_at, missing_since) VALUES (?, ?, ?, ?, ?, NULL)'
            );
            $stmt->execute([$sourceId, $channelId, $channelKey, $embedUrl, $now]);
        }

        // 3. Procesăm streamurile.
        $streams = $channel['streams'] ?? [];
        foreach ($streams as $stream) {
            $this->upsertStream($pdo, $sourceId, $channelKey, $stream);
        }

        return count($streams);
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
    private function upsertStream(\PDO $pdo, int $sourceId, string $channelKey, array $stream): void
    {
        $url = $stream['url'];
        $referer = $stream['referer'] ?? null;
        $status = $stream['status'] ?? 'unknown';
        $detail = $stream['detail'] ?? null;
        $foundAt = $stream['found_at'] ?? null;
        $lastCheck = $stream['last_check'] ?? null;
        $lastOk = $stream['last_ok'] ?? null;

        // Caută streamul existent prin (source_channel_id, url).
        $stmt = $pdo->prepare(
            'SELECT sc.id AS sc_id, ss.id AS stream_id FROM source_channels sc
             JOIN source_streams ss ON ss.source_channel_id = sc.id
             WHERE sc.source_id = ? AND sc.source_channel_key = ? AND ss.url = ?'
        );
        $stmt->execute([$sourceId, $channelKey, $url]);
        $row = $stmt->fetch();

        if ($row) {
            $stmt = $pdo->prepare(
                'UPDATE source_streams SET referer = ?, status = ?, detail = ?, found_at = ?, last_check = ?, last_ok = ?, updated_at = datetime(\'now\', \'utc\') WHERE id = ?'
            );
            $stmt->execute([$referer, $status, $detail, $foundAt, $lastCheck, $lastOk, $row['stream_id']]);
        } else {
            // Obține source_channel_id.
            $stmt = $pdo->prepare('SELECT id FROM source_channels WHERE source_id = ? AND source_channel_key = ?');
            $stmt->execute([$sourceId, $channelKey]);
            $scRow = $stmt->fetch();
            if (!$scRow) {
                throw new \RuntimeException('Associere canal inexistentă.');
            }
            $scId = (int)$scRow['id'];

            $stmt = $pdo->prepare(
                'INSERT INTO source_streams (source_channel_id, url, referer, status, detail, found_at, last_check, last_ok) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$scId, $url, $referer, $status, $detail, $foundAt, $lastCheck, $lastOk]);
        }
    }

    /**
     * Marchează ca lipsă canalele asocierilor sursei care nu mai apar.
     */
    private function markMissingChannels(\PDO $pdo, int $sourceId, array $currentKeys): void
    {
        if (empty($currentKeys)) {
            // Dacă payloadul are zero canale, marcăm toate asocierile acestei surse ca lipsă.
            $stmt = $pdo->prepare(
                "UPDATE source_channels SET missing_since = datetime('now', 'utc')
                 WHERE source_id = ? AND missing_since IS NULL"
            );
            $stmt->execute([$sourceId]);
            return;
        }

        $placeholders = implode(',', array_fill(0, count($currentKeys), '?'));
        $stmt = $pdo->prepare(
            "UPDATE source_channels SET missing_since = datetime('now', 'utc')
             WHERE source_id = ? AND source_channel_key NOT IN ($placeholders) AND missing_since IS NULL"
        );
        $params = array_merge([$sourceId], $currentKeys);
        $stmt->execute($params);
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
