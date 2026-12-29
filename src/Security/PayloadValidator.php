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

    /** Interval maxim de reverificare acceptat (minute): o săptămână. */
    const MAX_REFRESH_EVERY_MIN = 10080;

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

        // Identitatea unui canal este source_channel_id (UUID). Aceeași source_channel_key poate
        // apărea de mai multe ori doar dacă toate acele canale au UUID; altfel ar fi ambiguu.
        $seenKeys = [];   // cheie => true dacă vreun canal cu ea nu are UUID
        $seenIds = [];
        $streamCount = 0;
        foreach ($channels as $index => $channel) {
            $result = self::validateChannel($channel, $index);
            if (is_string($result)) {
                return $result;
            }

            $key = $channel['source_channel_key'];
            $legacy = !array_key_exists('source_channel_id', $channel);
            if (isset($seenKeys[$key]) && ($legacy || $seenKeys[$key])) {
                return "channels[$index].source_channel_key duplicat în acest payload.";
            }
            $seenKeys[$key] = $legacy;

            if (!$legacy) {
                $id = strtolower($channel['source_channel_id']);
                if (isset($seenIds[$id])) {
                    return "channels[$index].source_channel_id duplicat în acest payload.";
                }
                $seenIds[$id] = true;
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
        // Opțional în perioada de tranziție; dacă există, trebuie să fie UUID v4.
        if (array_key_exists('source_channel_id', $channel)
            && (!is_string($channel['source_channel_id'])
                || preg_match(
                    '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD',
                    $channel['source_channel_id']
                ) !== 1)) {
            return "channels[$index].source_channel_id invalid (UUID v4).";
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
                // Limita embed_url este aceeași cu limita URL-urilor (2000 caractere).
                // Verificăm explicit lungimea, deoarece validateUrl verifică și ea, dar doar pentru URL-uri.
                if (strlen($channel[$field]) > 2000) {
                    return "channels[$index].$field prea lung.";
                }
            }
        }

        // Intervalul de reverificare setat în scanner (opțional, întreg 1..MAX).
        if (array_key_exists('refresh_every_min', $channel) && $channel['refresh_every_min'] !== null) {
            $refresh = $channel['refresh_every_min'];
            if (!is_int($refresh) || $refresh < 1 || $refresh > self::MAX_REFRESH_EVERY_MIN) {
                return "channels[$index].refresh_every_min invalid (întreg 1-" . self::MAX_REFRESH_EVERY_MIN . ").";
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

        foreach (['found_at', 'last_check', 'last_ok', 'valid_until'] as $field) {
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

        // Host valid: etichete separate prin punct, fără etichete goale, fără cratimă la început/sfârșit.
        // Acceptă IPv4, IPv6 (între paranteze) și hostname-uri DNS.
        if (preg_match('/^\[([0-9a-fA-F:]+)\]$/', $host)) {
            // IPv6 între paranteze - validăm cu filter_var pentru a ne asigura că este o adresă IPv6 reală.
            $inner = substr($host, 1, -1); // eliminăm [ si ]
            if ($inner === '' || filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return 'Host IPv6 invalid.';
            }
        } elseif (preg_match('/^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$/', $host)) {
            // IPv4: verificăm octeții
            $octets = explode('.', $host);
            foreach ($octets as $octet) {
                if ((int)$octet < 0 || (int)$octet > 255) {
                    return 'Host IPv4 invalid.';
                }
                // Verificăm dacă octetul este număr valid (fără zero padding în mod strict, dar acceptăm pentru compatibilitate)
                if ($octet !== (string)(int)$octet) {
                    return 'Host IPv4 invalid.';
                }
            }
        } else {
            // Host DNS: verificăm etichetele
            $labels = explode('.', $host);
            foreach ($labels as $label) {
                if ($label === '' || strlen($label) > 63) {
                    return 'Host invalid (etichetă goală sau prea lungă).';
                }
                if ($label[0] === '-' || $label[strlen($label) - 1] === '-') {
                    return 'Host invalid (etichetă începe/termină cu cratimă).';
                }
                if (!preg_match('/^[a-zA-Z0-9-]+$/', $label)) {
                    return 'Host invalid (caractere nepermise).';
                }
            }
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
     * Verifică dacă timestampul este valid (ISO 8601 strict, formatul scannerului).
     * Acceptă doar: YYYY-MM-DDTHH:MM:SSZ (UTC) sau YYYY-MM-DDTHH:MM:SS+HH:MM / YYYY-MM-DDTHH:MM:SS-HH:MM.
     * Respinge: separator spațiu, lipsa fusului orar, ore/minute/secunde invalide, date calendaristice imposibile, offseturi invalide.
     */
    private static function isValidTimestamp($value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }

        // Regex strict pentru ISO 8601 cu separator T și fus orar obligatoriu.
        // Fus orar: Z, +HH:MM sau -HH:MM.
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|([\+\-])(\d{2}):(\d{2}))$/u', $value, $m)) {
            return false;
        }

        $year = (int)$m[1];
        $month = (int)$m[2];
        $day = (int)$m[3];
        $hour = (int)$m[4];
        $minute = (int)$m[5];
        $second = (int)$m[6];

        // Validăm ore, minute, secunde
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return false;
        }

        // Validăm data calendaristică folosind checkdate
        if (!checkdate($month, $day, $year)) {
            return false;
        }

        // Validăm offset-ul dacă există (Z înseamnă UTC, fără offset numeric).
        if (isset($m[9]) && $m[9] !== '') {
            $offsetHours = (int)$m[9];
            $offsetMinutes = (int)$m[10];
            // Limite ISO 8601: orele de offset sunt între -14:00 și +14:00, minutele 0-59.
            // Un offset de +14:00 este permis, dar nu +14:59 (minutele trebuie să fie mai mici decât 59 la limita superioară a orei).
            if ($offsetHours > 14 || $offsetMinutes > 59 || ($offsetHours === 14 && $offsetMinutes > 0)) {
                return false;
            }
        }

        return true;
    }
}
