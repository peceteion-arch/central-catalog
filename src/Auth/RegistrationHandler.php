<?php

declare(strict_types=1);

namespace CentralCatalog\Auth;

use CentralCatalog\Database\Connection;
use CentralCatalog\Http\Request;
use CentralCatalog\Http\Response;

/**
 * GET /register (formular) și POST /register (creare cont cu invitație).
 */
final class RegistrationHandler
{
    const REFUSED = 'Contul nu a putut fi creat. Verifică datele sau contactează administratorul.';

    private Connection $connection;
    private string $clientIp;
    private bool $secure;
    private bool $requireHttps;

    public function __construct(Connection $connection, string $clientIp, bool $secure, bool $requireHttps)
    {
        $this->connection = $connection;
        $this->clientIp = $clientIp;
        $this->secure = $secure;
        $this->requireHttps = $requireHttps;
    }

    public function handle(Request $request): Response
    {
        if ($this->requireHttps && !$this->secure) {
            return $this->page($request, 403, ['Folosește adresa HTTPS.'], false);
        }
        if ($request->getMethod() !== 'POST') {
            return $this->page($request, 200);
        }
        if (strlen((string)$request->getBody()) > 4096) {
            return $this->page($request, 413, [self::REFUSED]);
        }

        parse_str((string)$request->getBody(), $input);
        if (!Csrf::isValid($request, $input['csrf'] ?? null, $this->secure)) {
            return $this->page($request, 403, ['Formularul a expirat. Trimite-l din nou.']);
        }

        $field = function (string $name) use ($input): string {
            return isset($input[$name]) && is_string($input[$name]) ? $input[$name] : '';
        };
        $email = $field('email');
        $errors = RegistrationService::validate($email, $field('password'), $field('password_confirm'));
        if ($errors !== []) {
            return $this->page($request, 422, $errors, true, $email);
        }

        try {
            $limiter = new RateLimiter($this->connection);
            $attempt = $limiter->reserve($this->clientIp);
            if ($attempt === null) {
                return $this->page($request, 429, ['Prea multe încercări. Revino peste 15 minute.'], true, $email,
                    ['Retry-After' => (string)RateLimiter::WINDOW]);
            }
            $userId = (new RegistrationService($this->connection))
                ->register($field('code'), $email, $field('password'));
        } catch (\PDOException $e) {
            error_log('Înregistrare: ' . $e->getMessage());

            return $this->page($request, 503, ['Server ocupat, reîncearcă.'], true, $email);
        }

        if ($userId === null) {
            return $this->page($request, 422, [self::REFUSED], true, $email);
        }

        try {
            $limiter->release($attempt);
        } catch (\PDOException $e) {
            error_log('Înregistrare: ' . $e->getMessage()); // contul există deja
        }

        return $this->page($request, 201, [], false, '', [], 'Contul a fost creat.');
    }

    /**
     * @param string[] $errors
     * @param array<string, string> $extraHeaders
     */
    private function page(Request $request, int $status, array $errors = [], bool $form = true,
        string $email = '', array $extraHeaders = [], string $success = ''): Response
    {
        $h = function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $headers = $extraHeaders + [
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self';"
                . " frame-ancestors 'none'; base-uri 'none'",
        ];

        $body = '';
        foreach ($errors as $error) {
            $body .= '<p role="alert">' . $h($error) . '</p>';
        }
        if ($success !== '') {
            $body .= '<p>' . $h($success) . '</p>';
        }
        if ($form) {
            $token = Csrf::fromCookie($request, $this->secure) ?? Csrf::newToken();
            $headers['Set-Cookie'] = Csrf::cookieHeader($token, $this->secure);
            $body .= '<form method="post" action="/register">'
                . '<input type="hidden" name="csrf" value="' . $token . '">'
                . '<label>Cod de invitație<input name="code" required autocomplete="off" maxlength="64"></label>'
                . '<label>E-mail<input type="email" name="email" required maxlength="254" value="' . $h($email) . '"></label>'
                . '<label>Parolă<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>'
                . '<label>Confirmă parola<input type="password" name="password_confirm" required autocomplete="new-password"></label>'
                . '<button>Creează contul</button></form>';
        }

        $html = '<!doctype html><html lang="ro"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Creare cont</title>'
            . '<style>body{font-family:sans-serif;max-width:22rem;margin:2rem auto;padding:0 1rem}'
            . 'label,input,button{display:block;width:100%;box-sizing:border-box;margin:.3rem 0}</style>'
            . '</head><body><h1>Creare cont</h1>' . $body . '</body></html>';

        return Response::text($html, 'text/html; charset=utf-8', $status, $headers);
    }
}
