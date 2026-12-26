<?php

declare(strict_types=1);

namespace CentralCatalog\Catalog;

/**
 * Formatează playlistul M3U master. Fără acces la baza de date: primește date deja alese.
 *
 * Fiecare canal produce:
 *
 *   #EXTINF:-1 tvg-id="..." tvg-name="..." group-title="...",Nume
 *   #EXTVLCOPT:http-referrer=https://canale-tv.net/       (doar dacă streamul are referer)
 *   https://<domeniu>/iptv/<public_id>.m3u8                (link stabil, nu se schimbă niciodată)
 *
 * Datele vin din sursele scannerului și nu sunt de încredere: orice caracter de control
 * (în special newline) ar putea injecta linii false în playlist, deci totul se curăță.
 */
final class PlaylistBuilder
{
    /**
     * @param array<int, array{public_id: string, name: string, tvg_id: ?string, tvg_name: ?string, group_name: ?string, referer: ?string}> $items
     * @param string $baseUrl Adresa publică fără slash final (ex. https://e-redus.app)
     */
    public static function build(array $items, string $baseUrl): string
    {
        $lines = ['#EXTM3U'];

        foreach ($items as $item) {
            $publicId = (string)($item['public_id'] ?? '');
            if (preg_match('/^[a-f0-9]{16}$/', $publicId) !== 1) {
                continue;
            }

            $name = self::text($item['name'] ?? '');
            if ($name === '') {
                $name = $publicId;
            }

            $attributes = '';
            foreach (['tvg-id' => 'tvg_id', 'tvg-name' => 'tvg_name', 'group-title' => 'group_name'] as $attr => $field) {
                $value = self::attribute($item[$field] ?? '');
                if ($value !== '') {
                    $attributes .= ' ' . $attr . '="' . $value . '"';
                }
            }

            $lines[] = '#EXTINF:-1' . $attributes . ',' . $name;

            $referer = self::referer($item['referer'] ?? null);
            if ($referer !== null) {
                $lines[] = '#EXTVLCOPT:http-referrer=' . $referer;
            }

            $lines[] = $baseUrl . '/iptv/' . $publicId . '.m3u8';
        }

        return implode("\n", $lines) . "\n";
    }

    /** Text liber (numele afișat): fără caractere de control, spații normalizate. */
    private static function text($value): string
    {
        $value = (string)$value;
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return trim($value);
    }

    /** Valoare de atribut între ghilimele: ca textul, fără ghilimele duble. */
    private static function attribute($value): string
    {
        return str_replace('"', "'", self::text($value));
    }

    /** Referer valid (http/https, fără spații sau caractere de control) sau null. */
    private static function referer($value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return preg_match('#^https?://[^\x00-\x20\x7F]+$#i', $value) === 1 ? $value : null;
    }
}
