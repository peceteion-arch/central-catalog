<?php

declare(strict_types=1);

namespace CentralCatalog\Http;

/**
 * Închide accesul direct la $_SERVER / $_GET / $_POST.
 *
 * Restul aplicației (Router, handleri) interagează cu Request, nu cu
 * superglobaluri. Acest lucru centralizează normalizarea URI-ului și a
 * metodei, și permite testare fără un server Apache.
 */
class Request
{
    /** @var string Metoda HTTP maiusculă (GET, POST, ...). */
    private $method;

    /** @var string Calea normalizată (ex: /api/health). */
    private $path;

    /** @var array<string, mixed> Parametri din query string. */
    private $query;

    /** @var array<string, string> Headerele HTTP primite de la client. */
    private $headers;

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    public function __construct(string $method, string $path, array $query = [], array $headers = [])
    {
        $this->method  = strtoupper($method);
        $this->path    = self::normalizePath($path);
        $this->query   = $query;
        $this->headers = self::normalizeHeaderKeys($headers);
    }

    /**
     * Construiește un Request din superglobalurile curente.
     */
    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // REQUEST_URI include query string; se ia doar calea.
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        $headers = self::collectHeaders(
            function_exists('getallheaders') ? getallheaders() : [],
            $_SERVER
        );

        return new self($method, $path, $_GET ?? [], $headers);
    }

    /**
     * @param array<string, mixed> $allHeaders
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    public static function collectHeaders(array $allHeaders, array $server): array
    {
        $headers = [];

        foreach ($allHeaders as $name => $value) {
            $headers[strtolower((string)$name)] = is_array($value) ? implode(', ', $value) : (string)$value;
        }

        // Fallback pentru Authorization.
        if (!isset($headers['authorization']) && isset($server['HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string)$server['HTTP_AUTHORIZATION'];
        }

        // Fallback pentru Apache/CGI care poate pune header-ul aici.
        if (!isset($headers['authorization']) && isset($server['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string)$server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        return $headers;
    }

    /**
     * Construiește un Request din date explicite (folosit în teste).
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    public static function make(string $method, string $path, array $query = [], array $headers = []): self
    {
        return new self($method, $path, $query, $headers);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * @return array<string, mixed>
     */
    public function getQuery(): array
    {
        return $this->query;
    }

    /**
     * Returnează valoarea unui header (case-insensitive).
     * Dacă headerul nu este prezent, returnează null.
     */
    public function getHeader(string $name): ?string
    {
        $key = strtolower($name);
        // Numele headerelor sunt stocate cu chei lowercase.
        return $this->headers[$key] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Normalizăm calea: eliminăm query string, backslash, dublu slash,
     * păstrăm slash final, și garantăm un slash de pornire.
     */
    private static function normalizePath(string $path): string
    {
        // Scoatem query string / fragmentul.
        $path = (string) (parse_url($path, PHP_URL_PATH) ?: $path);

        // Convertește backslash (Windows) în slash.
        $path = str_replace('\\', '/', $path);

        // Eliminăm slashuri duble.
        while (strpos($path, '//') !== false) {
            $path = str_replace('//', '/', $path);
        }

        // Garantăm slash de pornire și eliminăm slash final.
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * Normalizează cheile headerelor la lowercase pentru acces case-insensitive.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaderKeys(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string)$name)] = is_array($value) ? implode(', ', $value) : (string)$value;
        }
        return $normalized;
    }
}
