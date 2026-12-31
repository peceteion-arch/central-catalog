<?php

declare(strict_types=1);

/**
 * Teste: invitații, creare cont, limitare, CSRF, concurență.
 *
 *     E:\RUN\php80\php.exe tests\invitations.php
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

use CentralCatalog\Auth\Csrf;
use CentralCatalog\Auth\InviteService;
use CentralCatalog\Auth\RateLimiter;
use CentralCatalog\Auth\RegistrationHandler;
use CentralCatalog\Auth\RegistrationService;
use CentralCatalog\Database\Connection;
use CentralCatalog\Database\Migrator;
use CentralCatalog\Http\Request;

const PASSWORD = 'parola-de-test-123';

// Proces copil pentru testul de concurență: db cod email ready go
if (($argv[1] ?? '') === 'worker') {
    [, , $db, $code, $email, $ready, $go] = $argv;
    $service = new RegistrationService(new Connection($db), function () use ($ready, $go): void {
        touch($ready);
        for ($i = 0; $i < 2000 && !file_exists($go); $i++) {
            usleep(5000);
            clearstatcache();
        }
    });
    echo $service->register($code, $email, PASSWORD) === null ? 'refused' : 'created';
    exit(0);
}

$pass = 0;
$fail = 0;
function check(string $name, bool $condition): void
{
    global $pass, $fail;
    $condition ? $pass++ : $fail++;
    echo ($condition ? '  [PASS] ' : '  [FAIL] ') . $name . "\n";
}

$dir = sys_get_temp_dir() . '/cc-invites-' . bin2hex(random_bytes(6));
mkdir($dir, 0777, true);
$dbPath = $dir . '/t.sqlite';
$conn = new Connection($dbPath);
(new Migrator($conn, $baseDir . '/database/migrations'))->migrate();
$pdo = $conn->getPdo();
$invites = new InviteService($conn);
$registration = new RegistrationService($conn);

$count = function (string $sql) use ($pdo): int {
    return (int)$pdo->query($sql)->fetchColumn();
};
$status = function (int $id) use ($invites): string {
    foreach ($invites->all() as $row) {
        if ((int)$row['id'] === $id) {
            return $row['status'];
        }
    }
    return '';
};

echo "Coduri\n";
$valid = $invites->generate(3600);
$stored = (string)$pdo->query('SELECT code_hash FROM invite_codes')->fetchColumn();
check('format: 128 de biți hex', preg_match('/^([a-f0-9]{8}-){3}[a-f0-9]{8}$/D', $valid['code']) === 1);
check('în bază e doar hash-ul', $stored === hash('sha256', str_replace('-', '', $valid['code'])));
check('cod nou: disponibil', $status($valid['id']) === 'disponibil');
$userId = $registration->register(' ' . strtoupper($valid['code']) . ' ', 'Ana@Example.com', PASSWORD);
check('cod valid: cont creat (spații / majuscule acceptate)', $userId !== null);
check('cod folosit: utilizat și legat de cont', $status($valid['id']) === 'utilizat'
    && $count('SELECT used_by_user_id FROM invite_codes WHERE id = ' . $valid['id']) === $userId);
check('reutilizare refuzată', $registration->register($valid['code'], 'alt@example.com', PASSWORD) === null
    && $count('SELECT COUNT(*) FROM users') === 1);
check('codul utilizat nu se revocă', !$invites->revoke($valid['id']));
check('cod invalid refuzat', $registration->register(str_repeat('0', 32), 'x@example.com', PASSWORD) === null);
check('cod cu format greșit refuzat', $registration->register("' OR 1=1 --", 'x@example.com', PASSWORD) === null);
$expired = $invites->generate(60, time() - 3600);
check('cod expirat refuzat', $registration->register($expired['code'], 'x@example.com', PASSWORD) === null
    && $status($expired['id']) === 'expirat');
$edge = $invites->generate(60, 1000000);
check('la momentul exact al expirării e refuzat',
    $registration->register($edge['code'], 'x@example.com', PASSWORD, 1000060) === null);
$revoked = $invites->generate(3600);
check('revocare cod neutilizat', $invites->revoke($revoked['id']) && !$invites->revoke($revoked['id']));
check('cod revocat refuzat', $registration->register($revoked['code'], 'x@example.com', PASSWORD) === null
    && $status($revoked['id']) === 'revocat');
$thrown = false;
try {
    $invites->generate(0);
} catch (\InvalidArgumentException $e) {
    $thrown = true;
}
check('expirare invalidă respinsă', $thrown);

echo "Cont și parole\n";
$second = $invites->generate(3600);
check('e-mail duplicat (altă capitalizare) refuzat', $registration->register($second['code'], 'ANA@example.COM', PASSWORD) === null);
check('e-mail duplicat nu consumă codul', $status($second['id']) === 'disponibil');
$hash = (string)$pdo->query('SELECT password_hash FROM users')->fetchColumn();
check('parola nu e stocată în clar, password_verify reușește', $hash !== PASSWORD && password_verify(PASSWORD, $hash));
check('verifyCredentials: corect / greșit', $registration->verifyCredentials('ana@example.com', PASSWORD) === $userId
    && $registration->verifyCredentials('ana@example.com', 'altceva-gresit') === null);
check('validare: date corecte', RegistrationService::validate('a@b.ro', PASSWORD, PASSWORD) === []);
check('validare: e-mail greșit', RegistrationService::validate('nu-e-email', PASSWORD, PASSWORD) !== []);
check('validare: parolă scurtă', RegistrationService::validate('a@b.ro', 'scurta', 'scurta') !== []);
check('validare: peste 72 de octeți', RegistrationService::validate('a@b.ro', str_repeat('a', 73), str_repeat('a', 73)) !== []);
check('validare: confirmare diferită', RegistrationService::validate('a@b.ro', PASSWORD, PASSWORD . 'x') !== []);

echo "Rollback\n";
foreach (['inserarea contului' => 'BEFORE INSERT ON users', 'legarea codului' => 'BEFORE UPDATE OF used_by_user_id ON invite_codes'] as $label => $event) {
    $pdo->exec("CREATE TRIGGER t_fail $event BEGIN SELECT RAISE(ABORT, 'test'); END");
    $thrown = false;
    try {
        $registration->register($second['code'], 'nou@example.com', PASSWORD);
    } catch (\PDOException $e) {
        $thrown = true;
    }
    $pdo->exec('DROP TRIGGER t_fail');
    check("eșec la $label: nimic salvat, codul rămâne disponibil",
        $thrown && $count('SELECT COUNT(*) FROM users') === 1 && $status($second['id']) === 'disponibil');
}
check('după rollback codul funcționează', $registration->register($second['code'], 'nou@example.com', PASSWORD) !== null);

echo "Concurență (procese separate)\n";
$results = [];
for ($round = 0; $round < 5; $round++) {
    $invite = $invites->generate(3600);
    $go = "$dir/go$round";
    $workers = [];
    for ($i = 0; $i < 2; $i++) {
        $ready = "$dir/ready$round-$i";
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'worker', $dbPath, $invite['code'], "c$round-$i@example.com", $ready, $go],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $workers[] = [$process, $pipes, $ready];
    }
    foreach ($workers as $worker) {
        for ($i = 0; $i < 2000 && !file_exists($worker[2]); $i++) {
            usleep(5000);
            clearstatcache();
        }
    }
    $bothReady = file_exists($workers[0][2]) && file_exists($workers[1][2]);
    touch($go);
    $output = [];
    foreach ($workers as [$process, $pipes]) {
        $output[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);
    }
    sort($output);
    $results[] = $bothReady && $output === ['created', 'refused']
        && $count("SELECT COUNT(*) FROM users WHERE email LIKE 'c$round-%'") === 1;
}
check('5 runde: ambele trec de pre-verificare, exact un cont per cod', !in_array(false, $results, true));

echo "Limitare\n";
$limiter = new RateLimiter($conn);
$ids = [];
for ($i = 0; $i < RateLimiter::MAX_ATTEMPTS; $i++) {
    $ids[] = $limiter->reserve('192.0.2.1', 5000);
}
check('primele 5 încercări permise', !in_array(null, $ids, true));
check('a 6-a blocată', $limiter->reserve('192.0.2.1', 5001) === null);
check('alt client nu e afectat', $limiter->reserve('192.0.2.2', 5001) !== null);
check('după fereastră e permis din nou', $limiter->reserve('192.0.2.1', 5000 + RateLimiter::WINDOW) !== null);
check('IPv6 grupat pe /64', RateLimiter::clientHash('2001:db8::1') === RateLimiter::clientHash('2001:db8::ffff'));
$pdo->exec('DELETE FROM registration_attempts');

echo "HTTP + CSRF\n";
$handler = new RegistrationHandler($conn, '198.51.100.7', true, true);
$get = $handler->handle(Request::make('GET', '/register'));
$cookie = $get->getHeaders()['Set-Cookie'] ?? '';
preg_match('/__Host-cc_csrf=([a-f0-9]{64})/', $cookie, $m);
$token = $m[1] ?? '';
check('GET: formular, jeton în pagină și cookie', $get->getStatus() === 200 && $token !== ''
    && strpos($get->serialize(), 'value="' . $token . '"') !== false);
check('cookie HttpOnly, Secure, SameSite=Strict', strpos($cookie, 'HttpOnly') !== false
    && strpos($cookie, 'Secure') !== false && strpos($cookie, 'SameSite=Strict') !== false);
$third = $invites->generate(3600);
$form = ['csrf' => $token, 'code' => $third['code'], 'email' => 'web@example.com',
    'password' => PASSWORD, 'password_confirm' => PASSWORD];
$post = function (array $data, array $headers) use ($handler) {
    return $handler->handle(Request::make('POST', '/register', [], $headers, http_build_query($data)));
};
$good = ['Cookie' => "__Host-cc_csrf=$token", 'Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'];
check('CSRF: fără cookie = 403', $post($form, [])->getStatus() === 403);
check('CSRF: fără jeton = 403', $post(['csrf' => ''] + $form, $good)->getStatus() === 403);
check('CSRF: jeton diferit = 403', $post(['csrf' => Csrf::newToken()] + $form, $good)->getStatus() === 403);
check('CSRF: cerere cross-site = 403', $post($form, ['Sec-Fetch-Site' => 'cross-site'] + $good)->getStatus() === 403);
check('cererile respinse nu au consumat codul', $status($third['id']) === 'disponibil');
$response = $post(['email' => ['x']] + $form, $good);
check('câmp trimis ca tablou = 422', $response->getStatus() === 422);
$bad = $post(['code' => str_repeat('f', 32)] + $form, $good);
$dup = $post(['email' => 'ana@example.com'] + $form, $good);
check('cod greșit și e-mail existent: același mesaj', $bad->getStatus() === 422 && $dup->getStatus() === 422
    && strpos($bad->serialize(), RegistrationHandler::REFUSED) !== false
    && strpos($dup->serialize(), RegistrationHandler::REFUSED) !== false);
check('parola nu apare în răspuns', strpos($bad->serialize(), PASSWORD) === false);
check('POST valid = 201', $post($form, $good)->getStatus() === 201);
check('succesul nu consumă din limită', $count('SELECT COUNT(*) FROM registration_attempts') === 2);
for ($i = 0; $i < 3; $i++) {
    $post($form, $good);
}
check('după 5 eșecuri = 429', $post($form, $good)->getStatus() === 429);
check('producție fără HTTPS = 403',
    (new RegistrationHandler($conn, '198.51.100.8', false, true))->handle(Request::make('GET', '/register'))->getStatus() === 403);

$conn->close();
$pdo = $invites = $registration = $limiter = $handler = $count = $status = null;
foreach (glob($dir . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($dir);

echo "\nPASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
