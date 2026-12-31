<?php

declare(strict_types=1);

namespace CentralCatalog\Auth;

use CentralCatalog\Http\Request;

/**
 * CSRF fără sesiune (double-submit): același jeton aleatoriu în cookie și în formular.
 * Pe HTTPS cookie-ul are prefixul __Host-, deci nu poate fi scris de un subdomeniu.
 * Nu se verifică Origin: cu Referrer-Policy: no-referrer browserele trimit „null”.
 */
final class Csrf
{
    public static function cookieName(bool $secure): string
    {
        return $secure ? '__Host-cc_csrf' : 'cc_csrf';
    }

    public static function fromCookie(Request $request, bool $secure): ?string
    {
        $name = preg_quote(self::cookieName($secure), '/');
        $header = (string)$request->getHeader('Cookie');

        return preg_match('/(?:^|;)\s*' . $name . '=([a-f0-9]{64})(?=;|$)/D', $header, $m) === 1 ? $m[1] : null;
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function cookieHeader(string $token, bool $secure): string
    {
        return self::cookieName($secure) . '=' . $token . '; Path=/; HttpOnly; SameSite=Strict'
            . ($secure ? '; Secure' : '');
    }

    /** @param mixed $submitted */
    public static function isValid(Request $request, $submitted, bool $secure): bool
    {
        $site = $request->getHeader('Sec-Fetch-Site');
        if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) {
            return false;
        }
        $cookie = self::fromCookie($request, $secure);

        return $cookie !== null && is_string($submitted) && hash_equals($cookie, $submitted);
    }
}
