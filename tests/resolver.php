<?php

declare(strict_types=1);

/**
 * Teste: link stabil /iptv/<public_id>.m3u8, coada „wanted", valid_until,
 * migrația 002 și rutele cu pattern.
 *
 * Folosește schema REALĂ (migrațiile din database/migrations/ prin Migrator),
 * nu o schemă scrisă de mână.
 *
 * Rulare:
 *     E:\RUN\php80\php.exe tests\resolver.php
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

use CentralCatalog\Catalog\ResolveHandler;
use CentralCatalog\Catalog\StreamResolver;
use CentralCatalog\Catalog\WantedHandler;
use CentralCatalog\Database\Connection;
use CentralCatalog\Database\Migrator;
use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;
use CentralCatalog\Http\Router;
use CentralCatalog\Security\PayloadValidator;
use CentralCatalog\Security\ScannerAuthenticator;
use CentralCatalog\Security\SyncProcessor;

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

/** @return array{dir: string, conn: Connection} baza migrată cu migrațiile reale */
function createDb(): array
{
    global $baseDir;
    $dir = sys_get_temp_dir() . '/cc-resolver-' . bin2hex(random_bytes(6));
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

function payload(string $scanId, array $channels, string $source = 'embed'): array
{
    return [
        'schema_version'  => 1,
        'scan_id'         => $scanId,
        'scanner_version' => 't',
        'source'          => ['key' => $source, 'name' => strtoupper($source), 'type' => 'test'],
        'started_at'      => '2026-12-18T10:00:00Z',
        'finished_at'     => '2026-12-18T10:01:00Z',
        'channels'        => $channels,
    ];
}

function sync(Connection $conn, array $payload): array
{
    $validated = PayloadValidator::validate(json_encode($payload));
    if (is_string($validated)) {
        throw new RuntimeException('Payload invalid în test: ' . $validated);
    }

    return (new SyncProcessor($conn))->process($validated);
}

function ch(string $key, array $streams, array $extra = []): array
{
    return array_merge(['source_channel_key' => $key, 'name' => strtoupper($key), 'streams' => $streams], $extra);
}

function st(string $url, string $status = 'ok', array $extra = []): array
{
    return array_merge(['url' => $url, 'status' => $status, 'referer' => 'https://canale-tv.net/'], $extra);
}

function one(PDO $pdo, string $sql, array $params = [])
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchColumn();
}

function publicIdOf(PDO $pdo, string $name): string
{
    return (string)one($pdo, 'SELECT public_id FROM channels WHERE name = ?', [$name]);
}

echo "Resolver / wanted / valid_until\n";

// ───────────────────────────────────────────────────────────────────
echo "\n1. Migrația 002\n";
{
    // Pornește doar cu 001, inserează un canal „vechi", apoi aplică 002.
    $dir = sys_get_temp_dir() . '/cc-resolver-mig-' . bin2hex(random_bytes(6));
    mkdir($dir . '/m1', 0777, true);
    copy($baseDir . '/database/migrations/001-initial-schema.sql', $dir . '/m1/001-initial-schema.sql');

    $conn = new Connection($dir . '/t.sqlite');
    $pdo = $conn->getPdo();
    (new Migrator($conn, $dir . '/m1'))->migrate();
    $pdo->exec("INSERT INTO channels (name) VALUES ('Vechi1'), ('Vechi2')");

    $executed = (new Migrator($conn, $baseDir . '/database/migrations'))->migrate();
    check('1a. 002 se aplică peste o bază existentă', in_array('002-resolver-columns', $executed, true));

    $ids = $pdo->query('SELECT public_id FROM channels ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    check('1b. canalele existente primesc public_id (16 hex)',
        count($ids) === 2 && preg_match('/^[a-f0-9]{16}$/', (string)$ids[0]) === 1 && preg_match('/^[a-f0-9]{16}$/', (string)$ids[1]) === 1);
    check('1c. public_id diferă între canale', $ids[0] !== $ids[1]);

    $pdo->exec("INSERT INTO channels (name) VALUES ('Nou')");
    $newId = (string)one($pdo, "SELECT public_id FROM channels WHERE name = 'Nou'");
    check('1d. canalele noi primesc public_id prin trigger', preg_match('/^[a-f0-9]{16}$/', $newId) === 1);

    $dupOk = false;
    try {
        $pdo->exec("UPDATE channels SET public_id = '{$ids[0]}' WHERE name = 'Nou'");
    } catch (PDOException $e) {
        $dupOk = true;
    }
    check('1e. public_id e unic (index UNIQUE)', $dupOk);

    $again = (new Migrator($conn, $baseDir . '/database/migrations'))->migrate();
    check('1f. a doua rulare nu mai aplică nimic', $again === []);

    $conn->close();
    foreach (glob($dir . '/m1/*') ?: [] as $f) { @unlink($f); }
    @rmdir($dir . '/m1');
    foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($dir);
}

// ───────────────────────────────────────────────────────────────────
echo "\n2. Validator: câmpuri noi\n";
{
    $bad = function (array $channelExtra, array $streamExtra = []): bool {
        $p = payload('v', [ch('a', [st('http://h/1', 'ok', $streamExtra)], $channelExtra)]);
        return is_string(PayloadValidator::validate(json_encode($p)));
    };
    check('2a. refresh_every_min = 45 e valid', !$bad(['refresh_every_min' => 45]));
    check('2b. refresh_every_min = null e valid', !$bad(['refresh_every_min' => null]));
    check('2c. refresh_every_min = 0 respins', $bad(['refresh_every_min' => 0]));
    check('2d. refresh_every_min = 10081 respins', $bad(['refresh_every_min' => 10081]));
    check('2e. refresh_every_min = "45" (string) respins', $bad(['refresh_every_min' => '45']));
    check('2f. refresh_every_min = 45.5 respins', $bad(['refresh_every_min' => 45.5]));
    check('2g. valid_until ISO valid', !$bad([], ['valid_until' => '2030-01-01T12:00:00Z']));
    check('2h. valid_until invalid respins', $bad([], ['valid_until' => 'mâine']));
    check('2i. payload vechi (fără câmpurile noi) rămâne valid', !$bad([]));
}

// ───────────────────────────────────────────────────────────────────
echo "\n3. valid_until calculat la sync\n";
{
    $ctx = createDb();
    $conn = $ctx['conn'];
    $pdo = $conn->getPdo();
    $now = time();

    sync($conn, payload('s1', [
        ch('calc', [st('http://h/calc', 'ok', ['last_check' => iso($now)])], ['refresh_every_min' => 45]),
        ch('explicit', [st('http://h/exp', 'ok', ['valid_until' => '2030-01-01T12:00:00+02:00'])], ['refresh_every_min' => 45]),
        ch('mort', [st('http://h/dead', 'dead', ['last_check' => iso($now)])], ['refresh_every_min' => 45]),
        ch('fara', [st('http://h/none', 'ok', ['last_check' => iso($now)])]),
    ]));

    $vu = function (string $url) use ($pdo) {
        return one($pdo, 'SELECT valid_until FROM source_streams WHERE url = ?', [$url]);
    };

    $calc = strtotime((string)$vu('http://h/calc'));
    // 45 min + marjă 25% (11m15s) = 56m15s = 3375s
    check('3a. interval 45 min -> valid_until = last_check + 45m + marjă',
        $calc >= $now + 3370 && $calc <= $now + 3380, 'got ' . var_export($vu('http://h/calc'), true));
    check('3b. valid_until explicit e normalizat în UTC', $vu('http://h/exp') === '2030-01-01T10:00:00Z');
    check('3c. stream mort -> valid_until NULL', $vu('http://h/dead') === null);
    check('3d. fără interval și fără valid_until -> NULL', $vu('http://h/none') === null);
    check('3e. refresh_every_min salvat pe source_channels',
        (int)one($pdo, "SELECT refresh_every_min FROM source_channels WHERE source_channel_key = 'calc'") === 45);

    // Marja minimă de 2 minute: interval 1 min -> 60s + 120s
    sync($conn, payload('s2', [ch('scurt', [st('http://h/short', 'ok', ['last_check' => iso($now)])], ['refresh_every_min' => 1])]));
    $short = strtotime((string)$vu('http://h/short'));
    check('3f. marja minimă de 2 minute', $short >= $now + 175 && $short <= $now + 185);

    dropDb($ctx);
}

// ───────────────────────────────────────────────────────────────────
echo "\n4. pickBest (fără bază de date)\n";
{
    $now = 1_800_000_000;
    $past = iso($now - 100);
    $future = iso($now + 1000);

    $r = StreamResolver::pickBest([
        ['url' => 'http://h/stale', 'referer' => null, 'status' => 'ok', 'last_ok' => iso($now - 50), 'valid_until' => $past],
        ['url' => 'http://h/fresh', 'referer' => 'https://r/', 'status' => 'ok', 'last_ok' => iso($now - 500), 'valid_until' => $future],
    ], $now);
    check('4a. valabil bate expirat, chiar dacă last_ok e mai vechi', $r !== null && $r['url'] === 'http://h/fresh' && $r['tier'] === 0);
    check('4b. referer-ul streamului ales e returnat', $r !== null && $r['referer'] === 'https://r/');

    $r = StreamResolver::pickBest([
        ['url' => 'http://h/unknown', 'referer' => null, 'status' => 'unknown', 'last_ok' => null, 'valid_until' => null],
        ['url' => 'http://h/stale', 'referer' => null, 'status' => 'ok', 'last_ok' => null, 'valid_until' => $past],
    ], $now);
    check('4c. ok expirat bate unknown', $r !== null && $r['url'] === 'http://h/stale' && $r['tier'] === 1);

    $r = StreamResolver::pickBest([
        ['url' => 'http://h/a', 'referer' => null, 'status' => 'ok', 'last_ok' => iso($now - 900), 'valid_until' => null],
        ['url' => 'http://h/b', 'referer' => null, 'status' => 'ok', 'last_ok' => iso($now - 10), 'valid_until' => null],
    ], $now);
    check('4d. la același nivel câștigă last_ok mai recent', $r !== null && $r['url'] === 'http://h/b');

    $r = StreamResolver::pickBest([
        ['url' => 'http://h/ok', 'referer' => null, 'status' => 'ok', 'last_ok' => null, 'valid_until' => null],
    ], $now);
    check('4e. valid_until NULL = proaspăt', $r !== null && $r['tier'] === 0);

    $r = StreamResolver::pickBest([
        ['url' => "http://h/x\r\nSet-Cookie: a=b", 'referer' => null, 'status' => 'ok', 'last_ok' => null, 'valid_until' => null],
        ['url' => 'ftp://h/x', 'referer' => null, 'status' => 'ok', 'last_ok' => null, 'valid_until' => null],
        ['url' => 'http://h/spatiu aici', 'referer' => null, 'status' => 'ok', 'last_ok' => null, 'valid_until' => null],
    ], $now);
    check('4f. URL-uri nesigure (CRLF, ftp, spații) nu se servesc', $r === null);
    check('4g. fără candidați -> null', StreamResolver::pickBest([], $now) === null);
}

// ───────────────────────────────────────────────────────────────────
echo "\n5. StreamResolver::find pe baza reală\n";
{
    $ctx = createDb();
    $conn = $ctx['conn'];
    $pdo = $conn->getPdo();
    $now = time();

    sync($conn, payload('r1', [
        ch('dublu', [
            st('http://h/stale', 'ok', ['last_ok' => iso($now - 10), 'valid_until' => iso($now - 60)]),
            st('http://h/fresh', 'ok', ['last_ok' => iso($now - 20), 'valid_until' => iso($now + 600)]),
        ]),
        ch('mort', [st('http://h/dead', 'dead'), st('http://h/decoy', 'decoy'), st('http://h/blk', 'blocked'), st('http://h/err', 'error')]),
    ]));

    $resolver = new StreamResolver($conn);
    $id = publicIdOf($pdo, 'DUBLU');

    $found = $resolver->find($id, $now);
    check('5a. alege streamul valabil', $found !== null && $found['stream']['url'] === 'http://h/fresh' && $found['stale'] === false);
    check('5b. referer-ul vine din stream', $found !== null && $found['stream']['referer'] === 'https://canale-tv.net/');
    check('5c. public_id necunoscut -> null', $resolver->find('ffffffffffffffff', $now) === null);

    $found = $resolver->find(publicIdOf($pdo, 'MORT'), $now);
    check('5d. dead/decoy/blocked/error nu se servesc', $found !== null && $found['stream'] === null && $found['stale'] === true);

    $pdo->exec("UPDATE source_streams SET status = 'dead' WHERE url = 'http://h/fresh'");
    $found = $resolver->find($id, $now);
    check('5e. cade pe streamul expirat, marcat stale', $found !== null && $found['stream']['url'] === 'http://h/stale' && $found['stale'] === true);

    $pdo->exec("UPDATE source_channels SET missing_since = datetime('now') WHERE source_channel_key = 'dublu'");
    $found = $resolver->find($id, $now);
    check('5f. canal dispărut din scanare (missing_since) nu se servește', $found !== null && $found['stream'] === null);

    $pdo->exec("UPDATE source_channels SET missing_since = NULL WHERE source_channel_key = 'dublu'");
    $pdo->exec("UPDATE sources SET active = 0 WHERE source_key = 'embed'");
    $found = $resolver->find($id, $now);
    check('5g. sursă inactivă nu se servește', $found !== null && $found['stream'] === null);

    dropDb($ctx);
}

// ───────────────────────────────────────────────────────────────────
echo "\n6. ResolveHandler (redirect + marcare)\n";
{
    $ctx = createDb();
    $conn = $ctx['conn'];
    $pdo = $conn->getPdo();
    $now = time();

    sync($conn, payload('h1', [
        ch('viu', [st('http://h/live.m3u8', 'ok', ['valid_until' => iso($now + 600)])]),
        ch('expirat', [st('http://h/old.m3u8', 'ok', ['valid_until' => iso($now - 600)])]),
        ch('mort', [st('http://h/dead.m3u8', 'dead')]),
    ]));

    $handler = new ResolveHandler(new StreamResolver($conn));
    $req = Request::make('GET', '/iptv/x.m3u8');

    $res = $handler->handle($req, ['', 'ffffffffffffffff']);
    check('6a. public_id necunoscut -> 404', $res->getStatus() === 404);

    $id = publicIdOf($pdo, 'VIU');
    $res = $handler->handle($req, ['', $id]);
    $h = $res->getHeaders();
    check('6b. stream valabil -> 302 spre el', $res->getStatus() === 302 && ($h['Location'] ?? '') === 'http://h/live.m3u8');
    check('6c. redirectul nu se pune în cache', strpos($h['Cache-Control'] ?? '', 'no-store') !== false);
    check('6d. redirectul nu are corp și nici Content-Type JSON', $res->serialize() === '' && !isset($h['Content-Type']));
    check('6e. canal valabil NU e marcat pentru reîmprospătare', (int)one($pdo, 'SELECT needs_refresh FROM channels WHERE public_id = ?', [$id]) === 0);
    check('6f. last_requested_at se completează la prima cerere', one($pdo, 'SELECT last_requested_at FROM channels WHERE public_id = ?', [$id]) !== null);

    // A doua cerere imediată nu rescrie last_requested_at (throttling).
    $pdo->prepare('UPDATE channels SET last_requested_at = ? WHERE public_id = ?')->execute(['2000-01-01T00:00:00Z', $id]);
    $handler->handle($req, ['', $id]);
    check('6g. last_requested_at vechi (>5 min) se actualizează',
        one($pdo, 'SELECT last_requested_at FROM channels WHERE public_id = ?', [$id]) !== '2000-01-01T00:00:00Z');
    $stamp = (string)one($pdo, 'SELECT last_requested_at FROM channels WHERE public_id = ?', [$id]);
    $handler->handle($req, ['', $id]);
    check('6h. cereri repetate în <5 min nu mai scriu',
        (string)one($pdo, 'SELECT last_requested_at FROM channels WHERE public_id = ?', [$id]) === $stamp);

    $id = publicIdOf($pdo, 'EXPIRAT');
    $res = $handler->handle($req, ['', $id]);
    check('6i. stream expirat -> tot 302 (poate încă merge)', $res->getStatus() === 302 && ($res->getHeaders()['Location'] ?? '') === 'http://h/old.m3u8');
    check('6j. ...dar canalul e marcat needs_refresh', (int)one($pdo, 'SELECT needs_refresh FROM channels WHERE public_id = ?', [$id]) === 1);

    $id = publicIdOf($pdo, 'MORT');
    $res = $handler->handle($req, ['', $id]);
    check('6k. niciun stream utilizabil -> 503 + Retry-After', $res->getStatus() === 503 && ($res->getHeaders()['Retry-After'] ?? '') === '30');
    check('6l. ...și canalul e marcat needs_refresh', (int)one($pdo, 'SELECT needs_refresh FROM channels WHERE public_id = ?', [$id]) === 1);

    dropDb($ctx);
}

// ───────────────────────────────────────────────────────────────────
echo "\n7. WantedHandler + curățarea marcajului la sync\n";
{
    $ctx = createDb();
    $conn = $ctx['conn'];
    $pdo = $conn->getPdo();
    $now = time();

    sync($conn, payload('w1', [ch('tv1', [st('http://h/tv1', 'ok', ['valid_until' => iso($now - 60)])])], 'tvtun'));
    sync($conn, payload('w2', [ch('emb1', [st('http://h/emb1', 'dead')])], 'embed'));

    $resolveHandler = new ResolveHandler(new StreamResolver($conn));
    $req = Request::make('GET', '/iptv/x.m3u8');
    $resolveHandler->handle($req, ['', publicIdOf($pdo, 'TV1')]);
    $resolveHandler->handle($req, ['', publicIdOf($pdo, 'EMB1')]);

    $auth = new ScannerAuthenticator('tok-test');
    $wanted = new WantedHandler($auth, $conn);
    $bearer = ['Authorization' => 'Bearer tok-test'];

    $res = $wanted->handle(Request::make('GET', '/api/scanner/wanted'));
    check('7a. fără token -> 401', $res->getStatus() === 401);

    $res = $wanted->handle(Request::make('GET', '/api/scanner/wanted', [], ['Authorization' => 'Bearer gresit']));
    check('7b. token greșit -> 401', $res->getStatus() === 401);

    $res = $wanted->handle(Request::make('GET', '/api/scanner/wanted', [], $bearer));
    $body = $res->getPayload();
    check('7c. cu token -> 200 și ambele canale marcate', $res->getStatus() === 200 && $body['count'] === 2);
    check('7d. răspunsul identifică canalul în termenii scannerului',
        isset($body['channels'][0]['source'], $body['channels'][0]['source_channel_key'], $body['channels'][0]['public_id']));

    $res = $wanted->handle(Request::make('GET', '/api/scanner/wanted', ['source' => 'tvtun'], $bearer));
    $body = $res->getPayload();
    check('7e. filtrul source=tvtun', $body['count'] === 1 && $body['channels'][0]['source_channel_key'] === 'tv1');

    $res = $wanted->handle(Request::make('GET', '/api/scanner/wanted', ['source' => 'inexistent'], $bearer));
    check('7f. source necunoscut -> listă goală', $res->getStatus() === 200 && $res->getPayload()['count'] === 0);

    check('7g. limit=0 respins', $wanted->handle(Request::make('GET', '/api/scanner/wanted', ['limit' => '0'], $bearer))->getStatus() === 400);
    check('7h. limit=201 respins', $wanted->handle(Request::make('GET', '/api/scanner/wanted', ['limit' => '201'], $bearer))->getStatus() === 400);
    check('7i. limit=1 limitează rezultatul', $wanted->handle(Request::make('GET', '/api/scanner/wanted', ['limit' => '1'], $bearer))->getPayload()['count'] === 1);

    // Scannerul reîmprospătează tv1 și trimite rezultatul.
    sync($conn, payload('w3', [ch('tv1', [st('http://h/tv1-nou', 'ok', ['last_check' => iso($now)])], ['refresh_every_min' => 45])], 'tvtun'));
    check('7j. sync care include canalul îi curăță needs_refresh',
        (int)one($pdo, 'SELECT needs_refresh FROM channels WHERE public_id = ?', [publicIdOf($pdo, 'TV1')]) === 0);

    $res = $wanted->handle(Request::make('GET', '/api/scanner/wanted', [], $bearer));
    $body = $res->getPayload();
    check('7k. canalul reîmprospătat dispare din wanted', $body['count'] === 1 && $body['channels'][0]['source_channel_key'] === 'emb1');

    $res = $resolveHandler->handle($req, ['', publicIdOf($pdo, 'TV1')]);
    check('7l. după reîmprospătare linkul stabil trimite la streamul NOU',
        $res->getStatus() === 302 && ($res->getHeaders()['Location'] ?? '') === 'http://h/tv1-nou');

    $unconfigured = new WantedHandler(new ScannerAuthenticator(null), $conn);
    check('7m. fără token configurat pe server -> 503', $unconfigured->handle(Request::make('GET', '/api/scanner/wanted', [], $bearer))->getStatus() === 503);

    dropDb($ctx);
}

// ───────────────────────────────────────────────────────────────────
echo "\n8. Router: rute cu pattern\n";
{
    $router = new Router();
    $router->register('GET', '/api/health', function (Request $r): Response {
        return Response::json(['exact' => true]);
    });
    $router->registerPattern('GET', '#^/iptv/([a-f0-9]{16})\.m3u8$#', function (Request $r, array $m): Response {
        return Response::json(['id' => $m[1]]);
    });

    $res = $router->dispatch(Request::make('GET', '/iptv/0123456789abcdef.m3u8'));
    check('8a. pattern potrivit -> handler cu grupurile capturate', $res->getStatus() === 200 && $res->getPayload()['id'] === '0123456789abcdef');
    check('8b. metodă greșită pe pattern -> 405', $router->dispatch(Request::make('POST', '/iptv/0123456789abcdef.m3u8'))->getStatus() === 405);
    check('8c. id prea scurt -> 404', $router->dispatch(Request::make('GET', '/iptv/abc.m3u8'))->getStatus() === 404);
    check('8d. id cu majuscule -> 404', $router->dispatch(Request::make('GET', '/iptv/0123456789ABCDEF.m3u8'))->getStatus() === 404);
    check('8e. fără extensie -> 404', $router->dispatch(Request::make('GET', '/iptv/0123456789abcdef'))->getStatus() === 404);
    check('8f. rută exactă neschimbată', $router->dispatch(Request::make('GET', '/api/health'))->getPayload() === ['exact' => true]);
    check('8g. 405 pe rută exactă neschimbat', $router->dispatch(Request::make('POST', '/api/health'))->getStatus() === 405);
    check('8h. cale necunoscută -> 404', $router->dispatch(Request::make('GET', '/nimic'))->getStatus() === 404);
}

// ───────────────────────────────────────────────────────────────────
echo "\n9. Response::redirect\n";
{
    $throws = function (callable $fn): bool {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            return true;
        }
        return false;
    };
    check('9a. 302 implicit', Response::redirect('http://h/x')->getStatus() === 302);
    check('9b. cod non-3xx respins', $throws(function () { Response::redirect('http://h/x', 200); }));
    check('9c. CRLF în Location respins (injectare de headere)', $throws(function () { Response::redirect("http://h/x\r\nX-Evil: 1"); }));
    check('9d. spațiu în Location respins', $throws(function () { Response::redirect('http://h/a b'); }));
    check('9e. Location gol respins', $throws(function () { Response::redirect(''); }));
}

echo "\n──────────────────────────────\n";
echo "Total: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
