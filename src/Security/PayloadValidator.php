<?php

declare(strict_types=1);

namespace CentralCatalog\Security;

/**
 * Validează payloadul JSON trimis de scanner.
 */
class PayloadValidator
{
    /** Limita pentru numărul de canale per scanare. */
    const MAX_CHANNELS = 10000;

    /** Limita pentru numărul de streamuri per canal. */
    const MAX_STREAMS_PER_CHANNEL = 100;

    /** Limita pentru lungimea unui text. */
    const MAX_TEXT_LENGTH = 1000;

    /** Versiunea de schema suportată. */
    const SUPPORTED_SCHEMA_VERSION = 1;

    /** Stările permise pentru streamuri. */
    const ALLOWED_STREAM_STATUSES = ['unknown', 'ok', 'dead', 'decoy', 'blocked', 'error'];

    /**
     * Validează payloadul JSON.
     *
     * @param string $rawJson Corpul brut al cererii.
     * @return array|string Array validat sau string cu eroarea.
     */
    public static function validate(string $rawJson): array|string
    {
        // 1. JSON valid.
        $data = json_decode($rawJson, true);
        if (!is_array($data)) {
            return 'JSON invalid sau lipsă.';
        }

        // 2. Câmpurile obligatorii.
        $required = ['schema_version', 'scan_id', 'scanner_version', 'source', 'started_at', 'channels'];
        foreach ($required as $field) {
            if (!array_key_exists($field, $data)) {
                return "Câmpul obligatoriu '$field' lipsește.";
            }
        }

        // 3. schema_version.
        if (!is_int($data['schema_version']) || $data['schema_version'] !== self::SUPPORTED_SCHEMA_VERSION) {
            return "schema_version nesuportată. Se așteaptă " . self::SUPPORTED_SCHEMA_VERSION . ".";
        }

        // 4. scan_id.
        if (!is_string($data['scan_id']) || strlen($data['scan_id']) === 0 || strlen($data['scan_id']) > 100) {
            return "scan_id invalid (nevid sau lungime > 100 caractere).";
        }

        // 5. scanner_version.
        if (!is_string($data['scanner_version']) || strlen($data['scanner_version']) > 50) {
            return "scanner_version invalid.";
        }

        // 6. source.
        $source = $data['source'];
        if (!is_array($source)) {
            return "source trebuie să fie un array.";
        }
        foreach (['key', 'name', 'type'] as $field) {
            if (!array_key_exists($field, $source)) {
                return "source.$field lipsește.";
            }
            if (!is_string($source[$field]) || strlen($source[$field]) === 0) {
                return "source.$field invalid.";
            }
        }
        if (strlen($source['key']) > 100 || strlen($source['name']) > 100 || strlen($source['type']) > 50) {
            return "source: câmpuri prea lungi.";
        }

        // 7. started_at și finished_at.
        if (!self::isValidTimestamp($data['started_at'])) {
            return "started_at invalid.";
        }
        if (!array_key_exists('finished_at', $data) || $data['finished_at'] === null) {
            return "Câmpul obligatoriu 'finished_at' lipsește.";
        }
        if (!self::isValidTimestamp($data['finished_at'])) {
            return "finished_at invalid.";
        }

        // 8. channels.
        $channels = $data['channels'];
        if (!is_array($channels)) {
            return "channels trebuie să fie un array.";
        }
        if (count($channels) > self::MAX_CHANNELS) {
            return "Prea multe canale (max " . self::MAX_CHANNELS . ").";
        }

        // Verificăm duplicatele source_channel_key în cadrul aceleiași surse și al aceleiași payload.
        $seenKeys = [];
        $streamCount = 0;
        foreach ($channels as $index => $channel) {
            $key = $channel['source_channel_key'] ?? '';
            if ($key !== '' && isset($seenKeys[$key])) {
                return "channels[$index].source_channel_key duplicat în acest payload.";
            }
            $seenKeys[$key] = true;

            $result = self::validateChannel($channel, $index);
            if (is_string($result)) {
                return $result;
            }
            $streamCount += count($result);
            if ($streamCount > self::MAX_STREAMS_PER_CHANNEL * self::MAX_CHANNELS) {
                return "Prea multe streamuri totale.";
            }
        }

        return $data;
    }

    /**
     * Validează un canal individual.
     *
     * @return array|string Array de streamuri validate sau string cu eroarea.
     */
    private static function validateChannel($channel, int $index): array|string
    {
        if (!is_array($channel)) {
            return "channels[$index] trebuie să fie un array.";
        }

        $required = ['source_channel_key', 'name'];
        foreach ($required as $field) {
            if (!array_key_exists($field, $channel)) {
                return "channels[$index].$field lipsește.";
            }
            if (!is_string($channel[$field]) || strlen($channel[$field]) === 0) {
                return "channels[$index].$field invalid.";
            }
        }

        if (strlen($channel['source_channel_key']) > 200) {
            return "channels[$index].source_channel_key prea lung.";
        }
        if (strlen($channel['name']) > self::MAX_TEXT_LENGTH) {
            return "channels[$index].name prea lung.";
        }

        // Câmpuri opționale cu validare.
        foreach (['tvg_id', 'tvg_name', 'group', 'embed_url'] as $field) {
            if (array_key_exists($field, $channel) && $channel[$field] !== null) {
                if (!is_string($channel[$field])) {
                    return "channels[$index].$field trebuie să fie string sau null.";
                }
                if ($field === 'embed_url' && $channel[$field] !== '') {
                    $urlError = self::validateUrl($channel[$field]);
                    if ($urlError !== null) {
                        return "channels[$index].embed_url: $urlError";
                    }
                }
                if (strlen($channel[$field]) > self::MAX_TEXT_LENGTH) {
                    return "channels[$index].$field prea lung.";
                }
            }
        }

        // Streams.
        $streams = $channel['streams'] ?? [];
        if (!is_array($streams)) {
            return "channels[$index].streams trebuie să fie un array.";
        }
        if (count($streams) > self::MAX_STREAMS_PER_CHANNEL) {
            return "channels[$index]: prea multe streamuri (max " . self::MAX_STREAMS_PER_CHANNEL . ").";
        }

        foreach ($streams as $i => $stream) {
            $result = self::validateStream($stream, $index, $i);
            if (is_string($result)) {
                return $result;
            }
        }

        return $streams;
    }

    /**
     * Validează un stream individual.
     */
    private static function validateStream($stream, int $channelIndex, int $streamIndex): bool|string
    {
        if (!is_array($stream)) {
            return "channels[$channelIndex].streams[$streamIndex] trebuie să fie un array.";
        }

        if (!array_key_exists('url', $stream) || !is_string($stream['url']) || strlen($stream['url']) === 0) {
            return "channels[$channelIndex].streams[$streamIndex].url invalid.";
        }

        $urlError = self::validateUrl($stream['url']);
        if ($urlError !== null) {
            return "channels[$channelIndex].streams[$streamIndex].url: $urlError";
        }

        if (strlen($stream['url']) > 2000) {
            return "channels[$channelIndex].streams[$streamIndex].url prea lung.";
        }

        if (array_key_exists('referer', $stream) && $stream['referer'] !== null) {
            if (!is_string($stream['referer'])) {
                return "channels[$channelIndex].streams[$streamIndex].referer trebuie să fie string sau null.";
            }
            if ($stream['referer'] !== '' && self::validateUrl($stream['referer']) !== null) {
                return "channels[$channelIndex].streams[$streamIndex].referer URL invalid.";
            }
        }

        if (array_key_exists('status', $stream)) {
            if (!is_string($stream['status']) || !in_array($stream['status'], self::ALLOWED_STREAM_STATUSES, true)) {
                return "channels[$channelIndex].streams[$streamIndex].status invalid.";
            }
        }

        if (array_key_exists('detail', $stream) && $stream['detail'] !== null) {
            if (!is_string($stream['detail']) || strlen($stream['detail']) > self::MAX_TEXT_LENGTH) {
                return "channels[$channelIndex].streams[$streamIndex].detail invalid.";
            }
        }

        foreach (['found_at', 'last_check', 'last_ok'] as $field) {
            if (array_key_exists($field, $stream) && $stream[$field] !== null) {
                if (!is_string($stream[$field])) {
                    return "channels[$channelIndex].streams[$streamIndex].$field trebuie să fie string sau null.";
                }
                if (!self::isValidTimestamp($stream[$field])) {
                    return "channels[$channelIndex].streams[$streamIndex].$field timestamp invalid.";
                }
            }
        }

        return true;
    }

    /**
     * Validează un URL HTTP/HTTPS.
     *
     * @return string|null null dacă e valid, altfel mesajul de eroare.
     */
    private static function validateUrl(string $url): ?string
    {
        if (strlen($url) > 2000) {
            return 'URL prea lung.';
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme']) || !isset($parts['host'])) {
            return 'URL invalid.';
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return 'Protocol invalid (doar http/https).';
        }

        $host = $parts['host'];
        if ($host === '' || strlen($host) > 253) {
            return 'Host invalid.';
        }

        // Host trebuie să fie un nume valid.
        if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9\-\.]*[a-zA-Z0-9])?$/', $host)) {
            return 'Host invalid.';
        }

        // Port trebuie să fie valid (1-65535).
        if (isset($parts['port'])) {
            $port = (int)$parts['port'];
            if ($port < 1 || $port > 65535) {
                return 'Port invalid.';
            }
        }

        return null;
    }

    /**
     * Verifică dacă timestampul este valid (ISO 8601).
     */
    private static function isValidTimestamp($value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        // Regex strict pentru ISO 8601 (YYYY-MM-DDThh:mm:ssZ sau YYYY-MM-DD hh:mm:ss)
        // Acceptăm și fus orar opțional.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(Z|[\+\-]\d{2}:\d{2})?$/', $value)) {
            return false;
        }

        // Verificăm validitatea datei calendaristice (ex. nu 2024-02-30)
        $date = substr($value, 0, 10);
        $d = \DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            return false;
        }

        return true;
    }
}
