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
    /** Limite pentru dimensiunea corpului cererii (2 MB). */
    const MAX_BODY_SIZE = 2 * 1024 * 1024;

    /** @var string Metoda HTTP maiusculă (GET, POST, ...). */
    private $method;

    /** @var string Calea normalizată (ex: /api/health). */
    private $path;

    /** @var array<string, mixed> Parametri din query string. */
    private $query;

    /** @var array<string, string> Headerele HTTP primite de la client. */
    private $headers;

    /** @var string|null Corpul brut al cererii (dacă există). */
    private $body;

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param string|null $body Corpul brut al cererii.
     */
    public function __construct(string $method, string $path, array $query = [], array $headers = [], ?string $body = null)
    {
        $this->method  = strtoupper($method);
        $this->path    = self::normalizePath($path);
        $this->query   = $query;
        $this->headers = self::normalizeHeaderKeys($headers);
        $this->body    = $body;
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

        // Citim corpul cererii limitat.
        $body = null;
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH' || $method === 'DELETE') {
            $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
            if ($contentLength > self::MAX_BODY_SIZE) {
                // Dacă Content-Length indică o dimensiune mai mare, nu citim totul.
                // Simulăm un corp care depășește limita.
                $body = str_repeat(' ', self::MAX_BODY_SIZE + 1);
            } else {
                $rawBody = file_get_contents('php://input', false, null, 0, self::MAX_BODY_SIZE + 1);
                if ($rawBody !== false) {
                    $body = $rawBody;
                }
            }
        }

        return new self($method, $path, $_GET ?? [], $headers, $body);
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
     * @param string|null $body
     */
    public static function make(string $method, string $path, array $query = [], array $headers = [], ?string $body = null): self
    {
        return new self($method, $path, $query, $headers, $body);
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
     * Returnează corpul brut al cererii.
     *
     * @return string|null
     */
    public function getBody(): ?string
    {
        return $this->body;
    }

    /**
     * Verifică dacă corpul depășește limita maximă.
     *
     * @return bool
     */
    public function exceedsBodyLimit(): bool
    {
        if ($this->body === null) {
            return false;
        }
        return strlen($this->body) > self::MAX_BODY_SIZE;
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
