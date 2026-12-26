<?php

declare(strict_types=1);

/**
 * Teste: GET /playlist.m3u (PlaylistBuilder + PlaylistHandler), pe schema reală.
 *
 * Rulare:
 *     E:\RUN\php80\php.exe tests\playlist.php
 */

$baseDir = dirname(__DIR__);
spl_autoload_register(function (string $class) use ($baseDir): void {
    if (strpos($class, 'CentralCatalog\\') !== 0) {
        return;
    }
    $file = $baseDir . '/src/' . str_replace('\\', '/', substr($class, 15)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use CentralCatalog\Catalog\PlaylistBuilder;
use CentralCatalog\Catalog\PlaylistHandler;
use CentralCatalog\Database\Connection;
use CentralCatalog\Database\Migrator;
use CentralCatalog\Http\Request;
use CentralCatalog\Security\PayloadValidator;
use CentralCatalog\Security\SyncProcessor;
use CentralCatalog\Support\Config;

$pass = 0;
$fail = 0;
function check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo "  [PASS] $name\n";
    } else {
        $fail++;
        echo "  [FAIL] $name" . ($detail !== '' ? " - $detail" : '') . "\n";
    }
}

function iso(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
}

function createDb(): array
{
    global $baseDir;
    $dir = sys_get_temp_dir() . '/cc-playlist-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    $conn = new Connection($dir . '/t.sqlite');
    (new Migrator($conn, $baseDir . '/database/migrations'))->migrate();

    return ['dir' => $dir, 'conn' => $conn];
}

function dropDb(array $ctx): void
{
    $ctx['conn']->close();
    foreach (glob($ctx['dir'] . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($ctx['dir']);
}

function sync(Connection $conn, string $scanId, string $source, array $channels): void
{
    $payload = [
        'schema_version'  => 1,
        'scan_id'         => $scanId,
        'scanner_version' => 't',
        'source'          => ['key' => $source, 'name' => strtoupper($source), 'type' => 'test'],
        'started_at'      => '2026-12-25T10:00:00Z',
        'finished_at'     => '2026-12-25T10:01:00Z',
        'channels'        => $channels,
    ];
    $validated = PayloadValidator::validate(json_encode($payload));
    if (is_string($validated)) {
        throw new RuntimeException('Payload invalid în test: ' . $validated);
    }
    (new SyncProcessor($conn))->process($validated);
}

function ch(string $key, string $name, array $streams, array $extra = []): array
{
    return array_merge(['source_channel_key' => $key, 'name' => $name, 'streams' => $streams], $extra);
}

function st(string $url, string $referer, string $status = 'ok', array $extra = []): array
{
    return array_merge(['url' => $url, 'referer' => $referer, 'status' => $status], $extra);
}

function get(PlaylistHandler $h, array $query): array
{
    $res = $h->handle(Request::make('GET', '/playlist.m3u', $query, ['Host' => 'localhost:8080']));

    return ['res' => $res, 'body' => $res->serialize(), 'status' => $res->getStatus()];
}

echo "Playlist master\n";
$KEY = 'cheie-de-test-123';
$BASE = 'https://e-redus.app';

// ───────────────────────────────────────────────────────────────────
echo "\n1. PlaylistBuilder (fără bază de date)\n";
{
    $out = PlaylistBuilder::build([
        ['public_id' => 'aaaaaaaaaaaaaaaa', 'name' => 'A1 HD', 'tvg_id' => 'Antena 1.ro', 'tvg_name' => 'A1 HD', 'group_name' => 'Generale', 'referer' => 'https://canale-tv.net/'],
        ['public_id' => 'bbbbbbbbbbbbbbbb', 'name' => 'Fără referer', 'tvg_id' => null, 'tvg_name' => '', 'group_name' => null, 'referer' => null],
    ], $BASE);
    $lines = explode("\n", rtrim($out, "\n"));

    check('1a. începe cu #EXTM3U', $lines[0] === '#EXTM3U');
    check('1b. EXTINF cu atribute și nume',
        $lines[1] === '#EXTINF:-1 tvg-id="Antena 1.ro" tvg-name="A1 HD" group-title="Generale",A1 HD', $lines[1]);
    check('1c. linia EXTVLCOPT cu refererul', $lines[2] === '#EXTVLCOPT:http-referrer=https://canale-tv.net/');
    check('1d. linkul stabil absolut', $lines[3] === 'https://e-redus.app/iptv/aaaaaaaaaaaaaaaa.m3u8');
    check('1e. atributele goale se omit', $lines[4] === '#EXTINF:-1,Fără referer', $lines[4]);
    check('1f. fără referer -> fără linie EXTVLCOPT', $lines[5] === 'https://e-redus.app/iptv/bbbbbbbbbbbbbbbb.m3u8');
    check('1g. se termină cu newline', substr($out, -1) === "\n");

    $evil = PlaylistBuilder::build([
        ['public_id' => 'cccccccccccccccc', 'name' => "Canal\nhttp://evil/x.m3u8\r\n#EXTINF:-1,Fals", 'tvg_id' => 'a"b', 'tvg_name' => "x\ny", 'group_name' => "g\"\n#X", 'referer' => "https://ok/\nhttp://evil"],
    ], $BASE);
    preg_match_all('/^#EXTINF/m', $evil, $extinfLines);
    check('1h. newline în date nu poate injecta linii noi (o singură linie #EXTINF, 3 linii în total)',
        count($extinfLines[0]) === 1 && substr_count($evil, "\n") === 3 && !preg_match('/^http:\/\/evil/m', $evil), json_encode($evil));
    check('1i. ghilimelele din atribute sunt înlocuite', strpos($evil, 'tvg-id="a\'b"') !== false, $evil);
    check('1j. referer invalid (cu newline) nu ajunge în playlist', strpos($evil, 'EXTVLCOPT') === false);

    $skip = PlaylistBuilder::build([
        ['public_id' => 'invalid', 'name' => 'X', 'tvg_id' => null, 'tvg_name' => null, 'group_name' => null, 'referer' => null],
    ], $BASE);
    check('1k. public_id invalid e ignorat', $skip === "#EXTM3U\n");
}

// ───────────────────────────────────────────────────────────────────
echo "\n2. Handler: acces și configurare\n";
{
    $ctx = createDb();
    $conn = $ctx['conn'];
    sync($conn, 'p0', 'embed', [ch('a', 'A', [st('http://h/a', 'https://r/')])]);

    $off = new PlaylistHandler($conn, null, $BASE);
    check('2a. fără playlist_key configurat -> 503', get($off, ['key' => 'orice'])['status'] === 503);

    $h = new PlaylistHandler($conn, $KEY, $BASE);
    check('2b. fără cheie în cerere -> 401', get($h, [])['status'] === 401);
    check('2c. cheie greșită -> 401', get($h, ['key' => 'gresita'])['status'] === 401);
    check('2d. cheie goală -> 401', get($h, ['key' => ''])['status'] === 401);
    check('2e. cheie ca array -> 401', get($h, ['key' => ['x']])['status'] === 401);

    $r = get($h, ['key' => $KEY]);
    $headers = $r['res']->getHeaders();
    check('2f. cheie corectă -> 200', $r['status'] === 200);
    check('2g. Content-Type M3U', strpos($headers['Content-Type'] ?? '', 'audio/x-mpegurl') === 0);
    check('2h. nu se pune în cache', strpos($headers['Cache-Control'] ?? '', 'no-store') !== false);
    check('2i. corpul e text, nu JSON', strpos($r['body'], "#EXTM3U\n") === 0);

    $noBase = new PlaylistHandler($conn, $KEY, null);
    $r = get($noBase, ['key' => $KEY]);
    check('2j. fără public_base_url, adresa se deduce din Host', $r['status'] === 200 && strpos($r['body'], 'http://localhost:8080/iptv/') !== false);

    $evilHost = $noBase->handle(Request::make('GET', '/playlist.m3u', ['key' => $KEY], ['Host' => "evil.com\nX: y"]));
    check('2k. Host invalid nu ajunge în linkuri (503)', $evilHost->getStatus() === 503);
    $evilHost = $noBase->handle(Request::make('GET', '/playlist.m3u', ['key' => $KEY], ['Host' => 'a.com/../x']));
    check('2l. Host cu cale respins', $evilHost->getStatus() === 503);

    check('2m. source invalid -> 400', get($h, ['key' => $KEY, 'source' => ''])['status'] === 400);

    dropDb($ctx);
}

// ───────────────────────────────────────────────────────────────────
echo "\n3. Handler: ce canale intră și cu ce referer\n";
{
    $ctx = createDb();
    $conn = $ctx['conn'];
    $pdo = $conn->getPdo();
    $now = time();

    sync($conn, 'p1', 'embed', [
        ch('a1', 'A1 HD', [st('http://cdn/a1', 'https://canale-tv.net/')], ['tvg_id' => 'Antena 1.ro', 'group' => 'Generale']),
        ch('moarta', 'Moartă', [st('http://cdn/dead', 'https://canale-tv.net/', 'dead')]),
        ch('goala', 'Fără stream', []),
        ch('dubla', 'Dublă', [
            st('http://cdn/old', 'https://vechi/', 'ok', ['last_ok' => iso($now - 5000), 'valid_until' => iso($now - 60)]),
            st('http://cdn/new', 'https://nou/', 'ok', ['last_ok' => iso($now - 10), 'valid_until' => iso($now + 3000)]),
        ]),
    ]);
    sync($conn, 'p2', 'tvtun', [
        ch('sky', 'Sky Showtime 1', [st('http://tv/sky', 'https://tvtun.com/')], ['group' => 'Filme']),
    ]);

    $h = new PlaylistHandler($conn, $KEY, $BASE);
    $r = get($h, ['key' => $KEY]);
    $body = $r['body'];

    $idOf = function (string $name) use ($pdo): string {
        $stmt = $pdo->prepare('SELECT public_id FROM channels WHERE name = ?');
        $stmt->execute([$name]);
        return (string)$stmt->fetchColumn();
    };

    check('3a. canal cu stream ok e inclus', strpos($body, ',A1 HD') !== false);
    check('3b. canal cu stream mort NU e inclus (implicit)', strpos($body, ',Moartă') === false);
    check('3c. canal fără stream NU e inclus (implicit)', strpos($body, ',Fără stream') === false);
    check('3d. link stabil corect pentru A1 HD', strpos($body, "https://e-redus.app/iptv/" . $idOf('A1 HD') . ".m3u8") !== false);
    check('3e. tvg-id și group-title din catalog', strpos($body, 'tvg-id="Antena 1.ro"') !== false && strpos($body, 'group-title="Generale"') !== false);
    check('3f. referer diferit per sursă (TvTun)', preg_match('/,Sky Showtime 1\n#EXTVLCOPT:http-referrer=https:\/\/tvtun\.com\//', $body) === 1);
    check('3g. referer canale-tv.net pentru A1 HD', preg_match('/,A1 HD\n#EXTVLCOPT:http-referrer=https:\/\/canale-tv\.net\//', $body) === 1);
    check('3h. refererul e al streamului ALES (cel valabil), nu al celui vechi',
        preg_match('/,Dublă\n#EXTVLCOPT:http-referrer=https:\/\/nou\//', $body) === 1);

    $r = get($h, ['key' => $KEY, 'all' => '1']);
    check('3i. all=1 include și canalele fără stream utilizabil',
        strpos($r['body'], ',Moartă') !== false && strpos($r['body'], ',Fără stream') !== false);
    check('3j. canalul fără stream nu primește linie EXTVLCOPT',
        preg_match('/,Fără stream\nhttps:/', $r['body']) === 1);

    $r = get($h, ['key' => $KEY, 'source' => 'tvtun']);
    check('3k. source=tvtun conține doar canalele TvTun',
        strpos($r['body'], ',Sky Showtime 1') !== false && strpos($r['body'], ',A1 HD') === false);
    check('3l. source necunoscut -> playlist gol valid', get($h, ['key' => $KEY, 'source' => 'inexistent'])['body'] === "#EXTM3U\n");

    // Sortare: grupuri alfabetic, apoi nume.
    $names = [];
    preg_match_all('/^#EXTINF:-1[^,]*,(.*)$/m', get($h, ['key' => $KEY])['body'], $m);
    $names = $m[1];
    check('3m. ordine: fără grup primul, apoi Filme, apoi Generale', $names === ['Dublă', 'Sky Showtime 1', 'A1 HD'], json_encode($names));

    // Canal dispărut din scanare -> iese din playlist.
    $pdo->exec("UPDATE source_channels SET missing_since = datetime('now') WHERE source_channel_key = 'a1'");
    check('3n. canal marcat missing nu mai apare nici cu all=1',
        strpos(get($h, ['key' => $KEY, 'all' => '1'])['body'], ',A1 HD') === false);
    $pdo->exec("UPDATE source_channels SET missing_since = NULL WHERE source_channel_key = 'a1'");

    // Sursă inactivă.
    $pdo->exec("UPDATE sources SET active = 0 WHERE source_key = 'tvtun'");
    check('3o. sursă inactivă -> canalele ei ies din playlist',
        strpos(get($h, ['key' => $KEY, 'all' => '1'])['body'], ',Sky Showtime 1') === false);

    dropDb($ctx);
}

// ───────────────────────────────────────────────────────────────────
echo "\n4. Config: playlist_key și public_base_url\n";
{
    $tmp = sys_get_temp_dir() . '/cc-secrets-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($tmp, "<?php return ['scanner_token' => 'tok123', 'playlist_key' => 'pk456', 'public_base_url' => 'https://e-redus.app/'];");

    check('4a. loadScannerToken neschimbat', Config::loadScannerToken($tmp) === 'tok123');
    check('4b. loadSecret citește playlist_key', Config::loadSecret($tmp, 'playlist_key') === 'pk456');
    check('4c. cheie lipsă -> null', Config::loadSecret($tmp, 'nu_exista') === null);
    check('4d. fișier lipsă -> null', Config::loadSecret($tmp . '.nu', 'playlist_key') === null);

    file_put_contents($tmp, "<?php return ['playlist_key' => 'are spatiu'];");
    check('4e. valoare cu spații e respinsă', Config::loadSecret($tmp, 'playlist_key') === null);
    file_put_contents($tmp, "<?php return ['playlist_key' => ''];");
    check('4f. valoare goală e respinsă', Config::loadSecret($tmp, 'playlist_key') === null);
    @unlink($tmp);

    // config/app.php: normalizarea public_base_url (slash final, validare)
    $run = function (string $secretsBody) use ($baseDir): array {
        $f = sys_get_temp_dir() . '/cc-app-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($f, $secretsBody);
        putenv('SECRETS_FILE=' . $f);
        putenv('PUBLIC_BASE_URL');
        $cfg = require $baseDir . '/config/app.php';
        putenv('SECRETS_FILE');
        @unlink($f);

        return $cfg;
    };
    $cfg = $run("<?php return ['playlist_key' => 'k', 'public_base_url' => 'https://e-redus.app/'];");
    check('4g. app.php expune playlist_key', $cfg['playlist_key'] === 'k');
    check('4h. public_base_url fără slash final', $cfg['public_base_url'] === 'https://e-redus.app');
    $cfg = $run("<?php return ['public_base_url' => 'javascript:alert(1)'];");
    check('4i. public_base_url invalid -> null', $cfg['public_base_url'] === null && $cfg['playlist_key'] === null);
}

echo "\n──────────────────────────────\n";
echo "Total: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
