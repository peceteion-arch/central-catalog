<?php

declare(strict_types=1);

/**
 * Teste pentru identitatea persistentă a canalelor (source_channel_id, migrarea 003).
 *
 * E:\RUN\php80\php.exe tests\channel-identity.php
 */

$baseDir = dirname(__DIR__);
spl_autoload_register(function (string $class) use ($baseDir): void {
    if (strpos($class, 'CentralCatalog\\') !== 0) return;
    $file = $baseDir . '/src/' . str_replace('\\', '/', substr($class, 15)) . '.php';
    if (is_file($file)) require $file;
});

use CentralCatalog\Catalog\WantedHandler;
use CentralCatalog\Database\Connection;
use CentralCatalog\Database\Migrator;
use CentralCatalog\Http\Request;
use CentralCatalog\Security\PayloadValidator;
use CentralCatalog\Security\ScannerAuthenticator;
use CentralCatalog\Security\ScannerSyncHandler;

const TOKEN = 'test-token';
const U1 = '11111111-1111-4111-8111-111111111111';
const U2 = '22222222-2222-4222-9222-222222222222';
const U3 = '33333333-3333-4333-a333-333333333333';

$pass = 0;
$fail = 0;
function check(string $name, bool $condition): void
{
    global $pass, $fail;
    $condition ? $pass++ : $fail++;
    echo ($condition ? '  [PASS] ' : '  [FAIL] ') . $name . "\n";
}

$tmp = sys_get_temp_dir() . '/cc-identity-' . bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);
register_shutdown_function(static function () use ($tmp): void {
    foreach (glob($tmp . '/*/*') as $f) @unlink($f);
    foreach (glob($tmp . '/*') as $f) is_dir($f) ? @rmdir($f) : @unlink($f);
    @rmdir($tmp);
});

/** Director de migrări care conține doar primele $count fișiere reale. */
function migrationsUpTo(int $count): string
{
    global $baseDir, $tmp;
    $dir = "$tmp/m$count";
    if (!is_dir($dir)) {
        mkdir($dir);
        $files = glob($baseDir . '/database/migrations/*.sql');
        sort($files);
        foreach (array_slice($files, 0, $count) as $f) copy($f, $dir . '/' . basename($f));
    }
    return $dir;
}

function newDb(int $migrations = 3): Connection
{
    global $tmp;
    $conn = new Connection($tmp . '/' . bin2hex(random_bytes(6)) . '.sqlite');
    (new Migrator($conn, migrationsUpTo($migrations)))->migrate();
    return $conn;
}

function rows(Connection $c, string $sql): array
{
    return $c->getPdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function channel(string $key, ?string $uuid, array $extra = []): array
{
    $data = $extra + [
        'source_channel_key' => $key,
        'name' => "Canal $key",
        'embed_url' => "http://ex.com/$key",
        'streams' => [['url' => "http://ex.com/$key.m3u8", 'status' => 'ok']],
    ];
    return $uuid === null ? $data : $data + ['source_channel_id' => $uuid];
}

function payload(array $channels, string $source = 'src'): string
{
    static $n = 0;
    return json_encode([
        'schema_version' => 1, 'scan_id' => 'scan-' . (++$n), 'scanner_version' => '1',
        'source' => ['key' => $source, 'name' => $source, 'type' => 'website'],
        'started_at' => '2026-12-01T10:00:00Z', 'finished_at' => '2026-12-01T10:01:00Z',
        'channels' => $channels,
    ]);
}

function sync(Connection $c, array $channels, string $source = 'src'): array
{
    $handler = new ScannerSyncHandler(new ScannerAuthenticator(TOKEN), $c);
    $response = $handler->handle(Request::make(
        'POST', '/api/scanner/sync', [], ['Authorization' => 'Bearer ' . TOKEN], payload($channels, $source)
    ));
    if ($response->getStatus() !== 200) {
        throw new RuntimeException($response->serialize());
    }
    return json_decode($response->serialize(), true);
}

/** Asocierile, cu public_id-ul canalului central, în ordinea creării. */
function assocs(Connection $c, string $source = 'src'): array
{
    return rows($c, "SELECT sc.id, sc.channel_id, sc.source_channel_key AS k, sc.source_channel_id AS uuid,
                            sc.missing_since, c.public_id, c.name
                       FROM source_channels sc JOIN channels c ON c.id = sc.channel_id
                       JOIN sources s ON s.id = sc.source_id
                      WHERE s.source_key = '$source' ORDER BY sc.id");
}

function identity(array $a): array
{
    return [$a['id'], $a['channel_id'], $a['public_id']];
}

// ---------------------------------------------------------------- migrare
echo "Migrare 003 pe o bază populată\n";
$c = newDb(2);
$pdo = $c->getPdo();
$pdo->exec("INSERT INTO sources (source_key, name, type) VALUES ('src', 'Src', 'website'), ('tvtun', 'TvTun', 'website')");
$pdo->exec("INSERT INTO channels (name, needs_refresh) VALUES ('A', 1), ('B', 0), ('C', 0), ('D', 0)");
$pdo->exec("INSERT INTO source_channels (id, source_id, channel_id, source_channel_key, embed_url, last_seen_at, missing_since, refresh_every_min)
            VALUES (5, 1, 1, 'a', 'http://ex.com/a', '2026-12-01 10:00:00', NULL, 30),
                   (9, 1, 2, 'b', NULL, '2026-11-01 10:00:00', '2026-11-02 10:00:00', NULL),
                   (12, 2, 3, 'a', 'http://ex.com/t', NULL, NULL, 10080),
                   (20, 2, 4, 'gone', NULL, NULL, NULL, NULL)");
$pdo->exec("DELETE FROM source_channels WHERE id = 20"); // id șters: nu trebuie refolosit
$pdo->exec("INSERT INTO source_streams (source_channel_id, url, status, valid_until)
            VALUES (5, 'http://ex.com/1', 'ok', '2026-12-02T00:00:00Z'), (5, 'http://ex.com/2', 'dead', NULL),
                   (9, 'http://ex.com/3', 'unknown', NULL), (12, 'http://ex.com/4', 'ok', NULL)");

$columns = 'id, source_id, channel_id, source_channel_key, embed_url, last_seen_at, missing_since, created_at, updated_at, refresh_every_min';
$snapshot = static function (Connection $c) use ($columns): array {
    return [
        rows($c, "SELECT $columns FROM source_channels ORDER BY id"),
        rows($c, 'SELECT * FROM source_streams ORDER BY id'),
        rows($c, 'SELECT * FROM channels ORDER BY id'),
    ];
};
$before = $snapshot($c);
$executed = (new Migrator($c, $baseDir . '/database/migrations'))->migrate();

check('se aplică 003 și migrațiile ulterioare', $executed === ['003-source-channel-identity', '004-invitations']);
check('asocieri, streamuri și canale identice (id-uri, public_id)', $snapshot($c) === $before);
check('UUID este NULL pe rândurile existente', rows($c, 'SELECT COUNT(*) n FROM source_channels WHERE source_channel_id IS NULL')[0]['n'] == 3);
check('foreign_key_check curat', rows($c, 'PRAGMA foreign_key_check') === []);
check('integrity_check ok', rows($c, 'PRAGMA integrity_check')[0]['integrity_check'] === 'ok');
check('foreign_keys redevine ON', (int)rows($c, 'PRAGMA foreign_keys')[0]['foreign_keys'] === 1);
$fkTarget = rows($c, 'PRAGMA foreign_key_list(source_streams)')[0]['table'];
check('source_streams referă tot source_channels', $fkTarget === 'source_channels');
$pdo->exec("INSERT INTO source_channels (source_id, channel_id, source_channel_key) VALUES (1, 4, 'nou')");
check('AUTOINCREMENT nu refolosește id-ul șters', (int)$pdo->lastInsertId() === 21);

$rejects = static function (string $sql) use ($pdo): bool {
    try {
        $pdo->exec($sql);
        return false;
    } catch (PDOException $e) {
        return true;
    }
};
$insert = 'INSERT INTO source_channels (source_id, channel_id, source_channel_key, source_channel_id) VALUES ';
check('cheie legacy duplicată este respinsă', $rejects($insert . "(1, 4, 'a', NULL)"));
check('aceeași cheie cu UUID diferit este permisă', !$rejects($insert . "(1, 4, 'a', '" . U1 . "'), (1, 4, 'a', '" . U2 . "')"));
check('(source_id, UUID) duplicat este respins', $rejects($insert . "(1, 4, 'z', '" . U1 . "')"));
check('același UUID în altă sursă este permis', !$rejects($insert . "(2, 4, 'z', '" . U1 . "')"));

echo "Migrare eșuată: rollback complet\n";
$c = newDb(2);
$bad = "$tmp/bad";
mkdir($bad);
foreach (glob(migrationsUpTo(2) . '/*.sql') as $f) copy($f, "$bad/" . basename($f));
file_put_contents("$bad/003-bad.sql", "-- migrator: foreign_keys=off\n"
    . "INSERT INTO source_streams (source_channel_id, url) VALUES (999, 'http://x/1');\n");
try {
    (new Migrator($c, $bad))->migrate();
    $refused = false;
} catch (RuntimeException $e) {
    $refused = true;
}
check('o migrare care rupe relații este refuzată', $refused);
check('nimic nu rămâne din ea', rows($c, 'SELECT * FROM source_streams') === []
    && (int)rows($c, 'PRAGMA foreign_keys')[0]['foreign_keys'] === 1);

// ---------------------------------------------------------------- validator
echo "PayloadValidator\n";
$valid = static function (array $channels): bool {
    return is_array(PayloadValidator::validate(payload($channels)));
};
check('UUID v4 acceptat (și cu majuscule)', $valid([channel('a', U1), channel('b', strtoupper(U3))]));
check('payload legacy acceptat', $valid([channel('a', null)]));
foreach (['gol' => '', 'text' => 'abc', 'v1' => '11111111-1111-1111-8111-111111111111',
          'variantă greșită' => '11111111-1111-4111-1111-111111111111',
          'fără cratime' => str_replace('-', '', U1), 'newline' => U1 . "\n", 'număr' => 7] as $label => $value) {
    check("UUID invalid respins: $label", !$valid([channel('a', null, ['source_channel_id' => $value])]));
}
check('null explicit respins', !$valid([channel('a', null) + ['source_channel_id' => null]]));
check('UUID duplicat respins', !$valid([channel('a', U1), channel('b', U1)]));
check('UUID duplicat cu altă capitalizare respins', !$valid([channel('a', U3), channel('b', strtoupper(U3))]));
check('cheie duplicată cu UUID-uri diferite acceptată', $valid([channel('a', U1), channel('a', U2)]));
check('cheie duplicată legacy + UUID respinsă', !$valid([channel('a', U1), channel('a', null)])
    && !$valid([channel('a', null), channel('a', U1)]));
check('cheie duplicată legacy respinsă', !$valid([channel('a', null), channel('a', null)]));

// ---------------------------------------------------------------- sincronizare
echo "Adoptarea asocierii legacy\n";
$c = newDb();
sync($c, [channel('a', null), channel('b', null)]);
$legacy = assocs($c);
$streamsBefore = rows($c, 'SELECT id, source_channel_id, url FROM source_streams ORDER BY id');
sync($c, [channel('a', U1), channel('b', U2)]);
$now = assocs($c);
check('UUID atașat', array_column($now, 'uuid') === [U1, U2]);
check('id, channel_id și public_id neschimbate', array_map('identity', $now) === array_map('identity', $legacy));
check('streamurile nu se dublează', rows($c, 'SELECT id, source_channel_id, url FROM source_streams ORDER BY id') === $streamsBefore);

echo "Identificare după UUID\n";
sync($c, [
    channel('a-nou', U1, ['name' => 'Redenumit', 'embed_url' => 'http://ex.com/alt',
        'streams' => [['url' => 'http://ex.com/alt.m3u8', 'status' => 'ok']]]),
    channel('b', strtoupper(U2)),
]);
$renamed = assocs($c);
check('redenumire, cheie și URL noi: niciun canal nou', count($renamed) === 2
    && identity($renamed[0]) === identity($legacy[0]) && $renamed[0]['name'] === 'Redenumit' && $renamed[0]['k'] === 'a-nou');
check('streamul nou ajunge pe asocierea corectă', (int)rows($c,
    "SELECT source_channel_id s FROM source_streams WHERE url = 'http://ex.com/alt.m3u8'")[0]['s'] === (int)$legacy[0]['id']);

echo "Canal șters și altul adăugat cu aceeași cheie\n";
$c = newDb();
sync($c, [channel('a', U1)]);
$old = assocs($c)[0];
sync($c, [channel('a', U2, ['streams' => [['url' => 'http://ex.com/a.m3u8', 'status' => 'dead']]])]);
[$first, $second] = assocs($c);
check('asociere, canal și public_id noi', $second['uuid'] === U2 && $second['id'] !== $old['id']
    && $second['channel_id'] !== $old['channel_id'] && $second['public_id'] !== $old['public_id']);
check('cea veche este marcată lipsă, cea nouă nu', $first['missing_since'] !== null && $second['missing_since'] === null);
check('același URL: fiecare asociere are streamul ei', rows($c, 'SELECT status FROM source_streams ORDER BY id')
    === [['status' => 'ok'], ['status' => 'dead']]);

echo "Coexistență cu aceeași cheie\n";
sync($c, [channel('a', U1), channel('a', U2)]);
$both = assocs($c);
check('ambele active, fără asocieri noi', count($both) === 2
    && $both[0]['missing_since'] === null && $both[1]['missing_since'] === null);
check('public_id distincte și stabile', $both[0]['public_id'] === $old['public_id'] && $both[1]['public_id'] === $second['public_id']);
sync($c, [channel('a', U2)]);
check('lipsa se marchează după UUID, nu după cheie', assocs($c)[0]['missing_since'] !== null && assocs($c)[1]['missing_since'] === null);
sync($c, []);
check('payload gol: toate lipsă', count(array_filter(array_column(assocs($c), 'missing_since'))) === 2);

echo "Doi pretendenți la același rând legacy\n";
$c = newDb();
sync($c, [channel('a', null)]);
sync($c, [channel('a', U1), channel('a', U2)]);
$all = assocs($c);
check('niciunul nu îl adoptă arbitrar', count($all) === 3 && $all[0]['uuid'] === null && $all[0]['missing_since'] !== null);

echo "Surse izolate\n";
$c = newDb();
sync($c, [channel('a', null)], 'src');
sync($c, [channel('a', null)], 'other');
$other = assocs($c, 'other');
sync($c, [channel('a', U1)], 'src');
check('adoptarea nu atinge altă sursă', assocs($c, 'other') === $other);
sync($c, [channel('a', U1)], 'other');
check('același UUID în două surse: canale separate', assocs($c, 'src')[0]['channel_id'] !== assocs($c, 'other')[0]['channel_id']);
sync($c, [], 'src');
check('lipsa într-o sursă nu afectează cealaltă', assocs($c, 'other')[0]['missing_since'] === null);

echo "Payloaduri legacy\n";
$c = newDb();
sync($c, [channel('a', null), channel('b', null)]);
$start = assocs($c);
sync($c, [channel('a', null, ['name' => 'Alt nume'])]);
check('potrivire după cheie și marcare lipsă', identity(assocs($c)[0]) === identity($start[0])
    && assocs($c)[1]['missing_since'] !== null && count(assocs($c)) === 2);
sync($c, [channel('a', U1), channel('b', U2)]);
sync($c, [channel('a', null), channel('b', null)]);
check('potrivire unică după cheie; UUID-ul nu se șterge', array_column(assocs($c), 'uuid') === [U1, U2] && count(assocs($c)) === 2);
sync($c, [channel('a', U3), channel('b', U2)]);          // cheia 'a' are acum două asocieri
$ambiguousBefore = rows($c, 'SELECT * FROM source_channels WHERE source_channel_key = \'a\' ORDER BY id');
$result = sync($c, [channel('a', null, ['name' => 'Ambiguu']), channel('b', null)]);
check('cheie ambiguă: raportată în răspuns', ($result['ambiguous_channels'] ?? 0) === 1 && $result['streams_received'] === 1);
check('cheie ambiguă: nimic modificat, nimic creat', count(assocs($c)) === 3
    && rows($c, 'SELECT * FROM source_channels WHERE source_channel_key = \'a\' ORDER BY id') === $ambiguousBefore
    && !in_array('Ambiguu', array_column(assocs($c), 'name'), true));
check('răspuns neschimbat când nu există ambiguități', !array_key_exists('ambiguous_channels', sync($c, [channel('b', null)])));

echo "Wanted\n";
$c = newDb();
sync($c, [channel('a', U1), channel('a', U2), channel('b', null)]);
$c->getPdo()->exec("UPDATE channels SET needs_refresh = 1, last_requested_at = '2026-12-01T10:00:00Z'");
$response = (new WantedHandler(new ScannerAuthenticator(TOKEN), $c))->handle(
    Request::make('GET', '/api/scanner/wanted', [], ['Authorization' => 'Bearer ' . TOKEN])
);
$wanted = json_decode($response->serialize(), true)['channels'];
check('UUID corect per canal, null pentru legacy', array_column($wanted, 'source_channel_id') === [U1, U2, null]);
check('source_channel_key păstrat', array_column($wanted, 'source_channel_key') === ['a', 'a', 'b']);

echo "\nTotal: " . ($pass + $fail) . "   PASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
